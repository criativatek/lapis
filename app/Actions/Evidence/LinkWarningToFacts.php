<?php

namespace App\Actions\Evidence;

use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * «ASSOCIAR A REGISTOS ANTERIORES» (desenho técnico da advertência, §1.3 e §2): liga uma
 * advertência (incident g2) aos factos que a motivaram. É uma decisão do professor, nunca uma
 * dedução por proximidade de datas, e nunca obra de um alerta (RecordFollowupAlerts não conhece
 * esta classe).
 *
 * Para cada ligação, no servidor:
 * - a advertência é `incident` com `g2`, viva, de um aluno (inscrição não nula);
 * - cada facto é elegível (EvidenceRecord::isWarningEligibleFact) — o equipamento indisponível
 *   NUNCA, porque não é imputável ao aluno;
 * - os dois têm a MESMA inscrição, a mesma turma e a mesma organização; nenhum está eliminado;
 * - cada facto liga-se a uma advertência no máximo (a esta, de novo, é um não-acontecimento);
 * - quem liga pode `writeRecords` nessa turma, e a turma é uma turma ESCOLAR.
 *
 * Tudo ou nada: uma recusa não escreve nenhuma ligação.
 */
final class LinkWarningToFacts
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  iterable<EvidenceRecord>  $facts
     * @return int the links created now (an existing one to this warning is not counted again)
     */
    public function __invoke(EvidenceRecord $warning, iterable $facts, User $actor, bool $audited = true): int
    {
        $class = $this->schoolClassOf($warning);
        Gate::forUser($actor)->authorize('writeRecords', $class);

        $facts = collect($facts)->unique(fn (EvidenceRecord $fact): int => (int) $fact->getKey())->values();

        if ($facts->isEmpty()) {
            throw ValidationException::withMessages(['facts' => __('Escolha pelo menos um registo para associar.')]);
        }

        $created = DB::transaction(function () use ($warning, $facts, $actor, $class): array {
            // The same lock every logbook write takes, so a link never lands between a delete's
            // read and its write.
            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->firstOrFail();

            $warning = EvidenceRecord::withTrashed()->whereKey($warning->getKey())->firstOrFail();
            $this->guardWarning($warning);

            $created = [];

            foreach ($facts as $fact) {
                $fact = EvidenceRecord::withTrashed()->whereKey($fact->getKey())->first() ?? throw new NotFoundHttpException;
                $this->guardFact($warning, $fact);

                $existing = EvidenceRecordConsequence::query()->where('fact_record_id', $fact->getKey())->first();

                // A link left behind by a mass delete that fired no event points at a dead warning:
                // it was never a live link, and it must not keep the fact from a new one.
                if ($existing !== null && ! EvidenceRecord::query()->whereKey($existing->consequence_record_id)->exists()) {
                    $existing->delete();
                    $existing = null;
                }

                if ($existing !== null && (int) $existing->consequence_record_id === (int) $warning->getKey()) {
                    continue;
                }

                if ($existing !== null) {
                    throw ValidationException::withMessages(['facts' => __('Um destes registos já está associado a outra advertência.')]);
                }

                EvidenceRecordConsequence::create([
                    'consequence_record_id' => $warning->getKey(),
                    'fact_record_id' => $fact->getKey(),
                    'created_by' => $actor->getKey(),
                ]);
                $created[] = (int) $fact->getKey();
            }

            return $created;
        });

        if ($audited && $created !== []) {
            // Só ids — nunca nomes, nunca texto.
            $this->audit->record(
                'record.warning_linked',
                $warning,
                $actor,
                count($created) === 1 ? 'Advertência associada a um registo.' : 'Advertência associada a '.count($created).' registos.',
                ['class_id' => $class->getKey(), 'evidence_record_id' => $warning->getKey(), 'fact_record_ids' => $created],
            );
        }

        return count($created);
    }

    /**
     * The class of the warning, only if it is a SCHOOL class: the warning is a disciplinary step of
     * basic and secondary education, never of a higher-education unit. 404 otherwise — it does not
     * exist for this flow.
     */
    public function schoolClassOf(EvidenceRecord $warning): SchoolClass
    {
        $class = self::schoolClasses()->whereKey($warning->class_id)->first();

        if ($class === null) {
            throw new NotFoundHttpException;
        }

        return $class;
    }

    /**
     * THE ONE PLACE THAT SAYS WHICH CLASSES THE WARNING LINK WORKS ON.
     *
     * @return Builder<SchoolClass>
     */
    public static function schoolClasses(): Builder
    {
        // Só turmas da escola (condição 3 da validação): uma unidade curricular do Ensino Superior
        // não tem advertências disciplinares.
        return SchoolClass::query()->inSchool();
    }

    private function guardWarning(EvidenceRecord $warning): void
    {
        if ($warning->trashed()) {
            throw ValidationException::withMessages(['facts' => __('Esta advertência foi eliminada.')]);
        }

        if (! $warning->isWarning()) {
            throw ValidationException::withMessages(['facts' => __('Só uma advertência (G2) pode ser associada a registos.')]);
        }

        if (! $warning->isLinkableWarning()) {
            throw ValidationException::withMessages(['facts' => __('Esta ocorrência foi registada antes das advertências associadas a registos e não pode ser associada.')]);
        }

        if ($warning->enrollment_id === null) {
            throw ValidationException::withMessages(['facts' => __('Esta advertência não é de um aluno: só uma advertência de um aluno se associa aos seus registos.')]);
        }
    }

    private function guardFact(EvidenceRecord $warning, EvidenceRecord $fact): void
    {
        if ((int) $fact->organization_id !== (int) $warning->organization_id) {
            throw new NotFoundHttpException;
        }

        if ($fact->trashed()) {
            throw ValidationException::withMessages(['facts' => __('Um dos registos escolhidos foi eliminado.')]);
        }

        if ($fact->is($warning)) {
            throw ValidationException::withMessages(['facts' => __('Uma advertência não se associa a si própria.')]);
        }

        if ((int) $fact->class_id !== (int) $warning->class_id || $fact->enrollment_id === null || (int) $fact->enrollment_id !== (int) $warning->enrollment_id) {
            throw ValidationException::withMessages(['facts' => __('Só registos do mesmo aluno e da mesma turma podem ser associados a esta advertência.')]);
        }

        if ($fact->kind === EvidenceKind::EquipmentUnavailable) {
            throw ValidationException::withMessages(['facts' => __('O equipamento indisponível não é imputável ao aluno e não pode motivar uma advertência.')]);
        }

        // Uma advertência é motivada pelo que já aconteceu: nunca por um facto de um dia posterior.
        if ($fact->occurred_at->toDateString() > $warning->occurred_at->toDateString()) {
            throw ValidationException::withMessages(['facts' => __('Só registos até à data da advertência podem ser associados a ela.')]);
        }

        if (! $fact->isWarningEligibleFact()) {
            throw ValidationException::withMessages(['facts' => __('Só atrasos, faltas de material, TPC não realizados ou parcialmente realizados e observações comportamentais podem motivar uma advertência.')]);
        }
    }
}

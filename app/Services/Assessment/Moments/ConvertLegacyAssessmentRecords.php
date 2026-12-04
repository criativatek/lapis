<?php

namespace App\Services\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * INTEGRA NO HISTÓRICO CONSOLIDADO o que foi guardado ANTES da consolidação: as
 * Pautas guardadas e as avaliações intercalares sem momento (E08, conclusão;
 * decisão 9 da issue #199).
 *
 * UM MOMENTO CONVERTIDO É SÓ UM CABEÇALHO. Aponta para o conteúdo congelado que já
 * existe — não toca num byte do payload, da fotografia nem do hash — e nada se
 * captura de novo. Uma pauta guardada fica com UMA só leitura, a do seu âmbito: a
 * outra nunca foi capturada, e capturá-la agora seria reconstruir o passado com o
 * estado de hoje. Nenhuma pauta é emparelhada com outra por heurística.
 *
 * SÓ O QUE O REGISTO DIZ. O título, a data de referência, a autoria e o instante
 * são os do próprio registo (nunca de quem corre a conversão). O que o registo
 * não diz fica dito na fundamentação (`legacy`, `unrecorded`, `derivation`), e o
 * perfil e as regras da altura NÃO se copiam do estado de hoje.
 *
 * O TIPO. Uma intercalar é `interim`. Uma pauta é `interim` se o payload o diz;
 * `period_final` se o payload diz `final` E o título guardado é o estrutural do
 * final construído com o rótulo do período CONGELADO no payload (a mesma função
 * que gera os títulos); `custom` em todos os outros casos, incluindo um payload
 * que não diz o momento. Nunca `year_final`.
 *
 * UM MOMENTO FORMAL POR UNIDADE. Se a turma já tem um momento válido do mesmo tipo
 * formal e unidade, ou vários registos antigos concorrem, só o mais recente (pelo
 * instante original, depois pelo id) fica com o tipo formal: os outros convertem-se
 * como `custom`. As leituras que fazem `keyBy(tipo:período)` continuam coerentes.
 *
 * SÓ O QUE PASSA A INTEGRIDADE. Um registo cujo conteúdo já não bate com o seu hash
 * não se converte: fica como está e é contado. Nunca se converte um registo que já
 * pertença a um momento, em qualquer estado e leitura, e a leitura de um intervalo
 * personalizado nunca é convertida.
 *
 * IDEMPOTENTE. O que já tem momento já não é candidato: repetir não cria nada.
 * Transação por turma, no âmbito da organização.
 */
class ConvertLegacyAssessmentRecords
{
    public function __construct(
        protected AssessmentMomentBasis $basis,
        protected CaptureEvaluationSheet $sheets,
        protected AuditLog $audit,
        protected CurrentOrganization $tenancy,
    ) {}

    /**
     * Converte (ou, com `$dryRun`, só conta) o que há por converter numa organização.
     * Só contagens: nunca nomes nem dados de alunos.
     *
     * @return array{classes: int, converted: array<string, int>, converted_total: int, already_converted: int, without_integrity: int, ignored: int}
     */
    public function convertOrganization(Organization $organization, ?string $classUlid = null, bool $dryRun = false): array
    {
        return $this->tenancy->runFor($organization, function () use ($organization, $classUlid, $dryRun): array {
            $totals = $this->emptyCounts();

            $classes = SchoolClass::query()
                ->when($classUlid !== null, fn ($query) => $query->where('ulid', $classUlid))
                ->orderBy('id')
                ->get();

            foreach ($classes as $class) {
                $totals['classes']++;

                $counts = $dryRun
                    ? $this->convertClass($class, true)
                    : DB::transaction(function () use ($class): array {
                        // Duas conversões ao mesmo tempo não se atropelam: a segunda espera e já encontra os cabeçalhos.
                        SchoolClass::query()->whereKey($class->id)->lockForUpdate()->first();

                        return $this->convertClass($class, false);
                    });

                foreach (['already_converted', 'without_integrity', 'ignored'] as $key) {
                    $totals[$key] += $counts[$key];
                }

                foreach ($counts['converted'] as $kind => $number) {
                    $totals['converted'][$kind] += $number;
                }
            }

            $totals['converted_total'] = array_sum($totals['converted']);

            // UM evento por organização e execução, sem causador e só com contagens.
            if (! $dryRun && $totals['converted_total'] > 0) {
                $this->audit->recordWithoutCauser(
                    'assessment_moments.legacy_converted',
                    $organization,
                    'Registos anteriores à consolidação histórica integrados no histórico.',
                    [
                        'converted' => $totals['converted'],
                        'converted_total' => $totals['converted_total'],
                        'without_integrity' => $totals['without_integrity'],
                        'ignored' => $totals['ignored'],
                    ],
                );
            }

            return $totals;
        });
    }

    /**
     * @return array{classes: int, converted: array<string, int>, converted_total: int, already_converted: int, without_integrity: int, ignored: int}
     */
    protected function emptyCounts(): array
    {
        return [
            'classes' => 0,
            'converted' => [
                AssessmentMomentKind::Interim->value => 0,
                AssessmentMomentKind::PeriodFinal->value => 0,
                AssessmentMomentKind::Custom->value => 0,
            ],
            'converted_total' => 0,
            'already_converted' => 0,
            'without_integrity' => 0,
            'ignored' => 0,
        ];
    }

    /**
     * @return array{converted: array<string, int>, already_converted: int, without_integrity: int, ignored: int}
     */
    protected function convertClass(SchoolClass $class, bool $dryRun): array
    {
        $result = ['converted' => $this->emptyCounts()['converted'], 'already_converted' => 0, 'without_integrity' => 0, 'ignored' => 0];

        $moments = AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->get(['id', 'kind', 'status', 'origin', 'academic_period_id', 'period_sheet_id', 'accumulated_sheet_id', 'interim_assessment_id']);

        $result['already_converted'] = $moments->filter(fn (AssessmentMoment $moment): bool => $moment->isLegacy())->count();

        // O que JÁ pertence a um momento, em qualquer estado e leitura, nunca é candidato.
        $ownedSheets = $moments->flatMap(fn (AssessmentMoment $moment): array => [$moment->period_sheet_id, $moment->accumulated_sheet_id])->filter()->values()->all();
        $ownedInterims = $moments->pluck('interim_assessment_id')->filter()->values()->all();

        // Os momentos formais já válidos (nativos ou convertidos): só um por unidade e tipo.
        $taken = $moments
            ->filter(fn (AssessmentMoment $moment): bool => $moment->status === AssessmentMomentStatus::Valid
                && in_array($moment->kind, [AssessmentMomentKind::Interim, AssessmentMomentKind::PeriodFinal], true))
            ->mapWithKeys(fn (AssessmentMoment $moment): array => [$moment->kind->value.':'.$moment->academic_period_id => true])
            ->all();

        $candidates = [];

        foreach (EvaluationSheetExport::query()->where('class_id', $class->id)->whereNotIn('id', $ownedSheets)->orderBy('exported_at')->orderBy('id')->get() as $sheet) {
            // A leitura de um intervalo personalizado nunca é a «pauta da unidade»; uma pauta
            // ligada a uma intercalar não é um registo autónomo.
            if ($sheet->hasCustomInterval() || $sheet->interim_assessment_id !== null) {
                $result['ignored']++;

                continue;
            }

            if (! $sheet->isIntact()) {
                $result['without_integrity']++;

                continue;
            }

            [$kind, $source] = $this->kindOfSheet($sheet);

            $candidates[] = ['sheet' => $sheet, 'interim' => null, 'kind' => $kind, 'kind_source' => $source, 'at' => $sheet->exported_at, 'id' => (int) $sheet->id, 'type' => 0];
        }

        foreach (InterimAssessment::query()->where('class_id', $class->id)->whereNotIn('id', $ownedInterims)->orderBy('created_at')->orderBy('id')->get() as $interim) {
            if (! $interim->isIntact()) {
                $result['without_integrity']++;

                continue;
            }

            $candidates[] = ['sheet' => null, 'interim' => $interim, 'kind' => AssessmentMomentKind::Interim, 'kind_source' => 'interim_assessment', 'at' => $interim->created_at, 'id' => (int) $interim->id, 'type' => 1];
        }

        usort($candidates, fn (array $a, array $b): int => [$a['at']->getTimestamp(), $a['type'], $a['id']] <=> [$b['at']->getTimestamp(), $b['type'], $b['id']]);

        $candidates = $this->withOneFormalMomentPerUnit($candidates, $taken);

        foreach ($candidates as $candidate) {
            $result['converted'][$candidate['kind']->value]++;

            if (! $dryRun) {
                $this->header($candidate);
            }
        }

        return $result;
    }

    /**
     * O tipo de uma pauta, e de onde veio — só do que o payload e o título guardado dizem.
     *
     * @return array{0: AssessmentMomentKind, 1: string}
     */
    protected function kindOfSheet(EvaluationSheetExport $sheet): array
    {
        /** @var array<string, mixed> $payload */
        $payload = $sheet->payload;
        $moment = is_array($payload['moment'] ?? null) ? SheetMomentKind::tryFrom((string) ($payload['moment']['kind'] ?? '')) : null;

        if ($moment === null) {
            // Payload v1: não diz qual dos dois momentos estruturais era, e não lhe é atribuído nenhum.
            return [AssessmentMomentKind::Custom, 'payload_without_moment_kind'];
        }

        if ($moment === SheetMomentKind::Interim) {
            return [AssessmentMomentKind::Interim, 'payload_interim'];
        }

        // O título estrutural do final, com a MESMA função que o gera, aplicada ao rótulo do
        // período congelado no payload e nunca ao período como está hoje.
        $frozenLabel = $payload['period']['label'] ?? null;

        if (is_string($frozenLabel) && $frozenLabel !== '') {
            $frozen = new AcademicPeriod;
            $frozen->setAttribute('label', $frozenLabel);

            if ($sheet->moment_label === $this->sheets->suggestedLabel($frozen, SheetMomentKind::Final)) {
                return [AssessmentMomentKind::PeriodFinal, 'payload_final_structural_title'];
            }
        }

        return [AssessmentMomentKind::Custom, 'payload_final_other_title'];
    }

    /**
     * Só um registo por unidade e tipo formal fica formal: o mais recente. Se a turma já tem um
     * momento formal válido nessa unidade, nenhum registo antigo o disputa.
     *
     * @param  list<array<string, mixed>>  $candidates  por ordem cronológica
     * @param  array<string, true>  $taken  `tipo:período` dos momentos formais válidos
     * @return list<array<string, mixed>>
     */
    protected function withOneFormalMomentPerUnit(array $candidates, array $taken): array
    {
        $latest = [];

        foreach ($candidates as $index => $candidate) {
            if (in_array($candidate['kind'], [AssessmentMomentKind::Interim, AssessmentMomentKind::PeriodFinal], true)) {
                $latest[$this->formalKey($candidate)] = $index;
            }
        }

        foreach ($candidates as $index => $candidate) {
            if (! in_array($candidate['kind'], [AssessmentMomentKind::Interim, AssessmentMomentKind::PeriodFinal], true)) {
                continue;
            }

            $key = $this->formalKey($candidate);

            if (isset($taken[$key])) {
                $candidates[$index]['demoted'] = 'unit_already_consolidated';
            } elseif ($latest[$key] !== $index) {
                $candidates[$index]['demoted'] = 'more_recent_record_for_the_unit';
            } else {
                continue;
            }

            $candidates[$index]['kind'] = AssessmentMomentKind::Custom;
        }

        return $candidates;
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    protected function formalKey(array $candidate): string
    {
        $record = $candidate['sheet'] ?? $candidate['interim'];

        return $candidate['kind']->value.':'.$record->academic_period_id;
    }

    /**
     * O cabeçalho. Nenhum byte do conteúdo é tocado.
     *
     * @param  array<string, mixed>  $candidate
     */
    protected function header(array $candidate): AssessmentMoment
    {
        /** @var EvaluationSheetExport|null $sheet */
        $sheet = $candidate['sheet'];
        /** @var InterimAssessment|null $interim */
        $interim = $candidate['interim'];
        /** @var AssessmentMomentKind $kind */
        $kind = $candidate['kind'];

        $record = $sheet ?? $interim;
        /** @var AcademicPeriod $period */
        $period = $record->academicPeriod;

        $derivation = ['kind' => (string) $candidate['kind_source']];

        if (isset($candidate['demoted'])) {
            $derivation['formal_kind_not_assigned'] = (string) $candidate['demoted'];
        }

        if ($sheet !== null) {
            $label = $sheet->moment_label;
            $referenceDate = $sheet->effective_at ?? $sheet->exported_at;
            $derivation['reference_date'] = $sheet->effective_at !== null ? 'effective_at' : 'saved_at';
            $author = $sheet->exported_by;
            $unrecorded = ['profile_and_rules', $sheet->scope === ClassificationScope::Period ? 'accumulated_reading' : 'period_reading', 'interval'];
        } else {
            $label = $interim->name;
            $referenceDate = $interim->reference_date;
            $derivation['reference_date'] = 'reference_date';
            $author = $interim->created_by;
            $unrecorded = ['profile_and_rules', 'interval'];
        }

        // As datas do período como estão HOJE: nem a pauta nem a fotografia guardam o intervalo.
        $derivation['interval'] = 'current_period_dates';

        $built = $this->basis->buildLegacy($sheet, $interim, $unrecorded, $derivation);

        return AssessmentMoment::create([
            'class_id' => $record->class_id,
            'academic_period_id' => $record->academic_period_id,
            'kind' => $kind,
            'label' => $label,
            'reference_date' => Carbon::parse($referenceDate)->toDateString(),
            'interval_starts_on' => $period->starts_on->toDateString(),
            'interval_ends_on' => $period->ends_on->toDateString(),
            'origin' => AssessmentMomentOrigin::LegacyConversion,
            'period_sheet_id' => $sheet !== null && $sheet->scope === ClassificationScope::Period ? $sheet->id : null,
            'accumulated_sheet_id' => $sheet !== null && $sheet->scope === ClassificationScope::Accumulated ? $sheet->id : null,
            'interim_assessment_id' => $interim?->id,
            'assessment_profile_version_id' => null,
            'basis' => $built['basis'],
            'basis_hash' => $built['hash'],
            'version' => 1,
            'status' => AssessmentMomentStatus::Valid,
            // A autoria e o instante ORIGINAIS do registo, nunca de quem corre a conversão.
            'confirmed_by' => $author,
            'confirmed_at' => $candidate['at'],
        ]);
    }
}

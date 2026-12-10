<?php

namespace App\Services\Import\Backup;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Schema v38 (E13, contributo 1, decisão 1) — o plano das `accompaniment_syntheses`: as
 * sínteses de avaliação finalizadas do exportador, ancoradas nos seus acompanhamentos.
 *
 * As mesmas regras dos objetivos individuais (BuildStudentGoalsPlan): numa INSTITUIÇÃO não
 * se restauram (são do acompanhamento, que o responsável atribui) — `unsupported`, com o
 * motivo; numa organização PESSOAL voltam só para a mesma conta, com a âncora que este
 * restauro escreve ou encontra. NUNCA DUPLICA: o mesmo ulid, ou o mesmo acompanhamento com
 * o mesmo documento (o hash), é `existing`. As linhas do plano não levam o documento — o
 * escritor lê-o do instantâneo canónico pelo ulid.
 *
 * Schema v40 — os RASCUNHOS do exportador seguem as mesmas regras (o autor, depois a
 * âncora). Um rascunho não tem hash (muda enquanto se escreve): o mesmo rascunho sob outro
 * ulid reconhece-se pela âncora, pelo intervalo e pelo instante em que foi criado (que o
 * restauro preserva) — restaurar duas vezes não duplica, e editá-lo entretanto também não.
 */
class BuildAccompanimentSynthesesPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  array<int, array<string, mixed>>  $accompanimentRows  as linhas do plano dos acompanhamentos
     * @return array{rows: array{accompaniment_syntheses: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor, array $accompanimentRows): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['accompaniment_syntheses' => []]];
        }

        if ($destination->type !== OrganizationType::Personal) {
            return ['rows' => ['accompaniment_syntheses' => collect($rowsIn)->map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'classification' => 'unsupported',
                'reason' => $this->t('Numa instituição as sínteses de avaliação não se restauram: pertencem aos acompanhamentos, que o responsável da organização atribui.'),
            ])->values()->all()]];
        }

        $ulids = collect($rowsIn)->pluck('ulid');
        $existingByUlid = Report::query()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->get(['id', 'ulid', 'type', 'created_by'])->keyBy('ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(Report::class, $ulids, $destination->getKey());
        $accompanimentPlan = collect($accompanimentRows)->keyBy('ulid');
        $ownAccompaniments = Accompaniment::query()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->whereIn('ulid', collect($rowsIn)->pluck('accompaniment_ulid'))
            ->pluck('id', 'ulid');
        $byHash = Report::query()
            ->where('organization_id', $destination->getKey())
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->whereIn('document_hash', collect($rowsIn)->pluck('document_hash')->filter()->values())
            ->get(['id', 'document_hash', 'created_by'])
            ->keyBy('document_hash');
        $draftsByNaturalKey = $this->draftNaturalKeys($destination, $actor, $ownAccompaniments, $accompanimentPlan);

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $existingByUlid, $elsewhere, $accompanimentPlan, $ownAccompaniments, $byHash, $draftsByNaturalKey): array {
            $ulid = $row['ulid'];
            $isDraft = ($row['status'] ?? ReportStatus::Finalized->value) === ReportStatus::Draft->value;

            // 1. O autor primeiro — antes de qualquer coisa do destino.
            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Esta síntese foi escrita por outra conta e não é restaurada: cada profissional tem as suas.')];
            }

            // 2. O mesmo ulid já nesta organização.
            $existing = $existingByUlid->get($ulid);

            if ($existing !== null) {
                return $existing->isAccompanimentSynthesis() && (int) $existing->created_by === (int) $actor->getKey()
                    ? ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $existing->getKey()]
                    : ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Esta síntese não pode ser restaurada nesta conta.')];
            }

            // 3. A âncora: o acompanhamento deste ficheiro (novo ou já existente) ou um da própria conta.
            $anchorUlid = (string) $row['accompaniment_ulid'];
            $anchorPlan = $accompanimentPlan->get($anchorUlid);
            $anchorReady = ($anchorPlan !== null && in_array($anchorPlan['classification'], ['new', 'existing'], true))
                || $ownAccompaniments->has($anchorUlid);

            if (! $anchorReady) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O acompanhamento desta síntese não pôde ser restaurado: a síntese também não.')];
            }

            // 4. O mesmo documento (ou o mesmo rascunho) sob outro ulid (restaurar duas vezes).
            if ($isDraft) {
                $draftMatch = $draftsByNaturalKey->get($this->draftNaturalKey($anchorUlid, $row));

                if ($draftMatch !== null) {
                    return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $draftMatch, 'status' => ReportStatus::Draft->value];
                }
            } else {
                $match = $byHash->get((string) $row['document_hash']);

                if ($match !== null && (int) $match->created_by === (int) $actor->getKey()) {
                    return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($ulid),
                'accompaniment_ulid' => $anchorUlid,
                'status' => $isDraft ? ReportStatus::Draft->value : ReportStatus::Finalized->value,
            ];
        })->values()->all();

        return ['rows' => ['accompaniment_syntheses' => $rows]];
    }

    /**
     * Os rascunhos de síntese do próprio que já existem nos acompanhamentos que este restauro
     * reconhece, pela chave natural (âncora + intervalo + instante de criação).
     *
     * @param  Collection<string, int>  $ownAccompaniments
     * @param  Collection<string, array<string, mixed>>  $accompanimentPlan
     * @return Collection<string, int>
     */
    private function draftNaturalKeys(Organization $destination, User $actor, Collection $ownAccompaniments, Collection $accompanimentPlan): Collection
    {
        $anchorIds = $ownAccompaniments->map(fn ($id): int => (int) $id)->all();

        foreach ($accompanimentPlan as $ulid => $planRow) {
            if ($planRow['classification'] === 'existing' && isset($planRow['existing_id'])) {
                $anchorIds[(string) $ulid] = (int) $planRow['existing_id'];
            }
        }

        if ($anchorIds === []) {
            return collect();
        }

        $ulidById = array_flip($anchorIds);

        return Report::query()
            ->where('organization_id', $destination->getKey())
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->where('status', ReportStatus::Draft->value)
            ->where('created_by', $actor->getKey())
            ->whereIn('accompaniment_id', array_values($anchorIds))
            ->get(['id', 'accompaniment_id', 'starts_on', 'ends_on', 'created_at'])
            ->mapWithKeys(fn (Report $report): array => [$this->draftNaturalKey((string) ($ulidById[(int) $report->accompaniment_id] ?? ''), [
                'starts_on' => $report->starts_on?->toDateString(),
                'ends_on' => $report->ends_on?->toDateString(),
                'created_at' => $report->created_at->toIso8601String(),
            ]) => (int) $report->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function draftNaturalKey(string $anchorUlid, array $row): string
    {
        $createdAt = is_string($row['created_at'] ?? null) ? Carbon::parse($row['created_at'])->utc()->format('Y-m-d H:i:s') : 'sem-data';

        return $anchorUlid.'|'.substr((string) ($row['starts_on'] ?? ''), 0, 10).'|'.substr((string) ($row['ends_on'] ?? ''), 0, 10).'|'.$createdAt;
    }
}

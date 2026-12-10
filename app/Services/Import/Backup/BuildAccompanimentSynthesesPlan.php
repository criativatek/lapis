<?php

namespace App\Services\Import\Backup;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;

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
            ->whereIn('document_hash', collect($rowsIn)->pluck('document_hash'))
            ->get(['id', 'document_hash', 'created_by'])
            ->keyBy('document_hash');

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $existingByUlid, $elsewhere, $accompanimentPlan, $ownAccompaniments, $byHash): array {
            $ulid = $row['ulid'];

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

            // 4. O mesmo documento sob outro ulid (restaurar duas vezes).
            $match = $byHash->get((string) $row['document_hash']);

            if ($match !== null && (int) $match->created_by === (int) $actor->getKey()) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $match->getKey()];
            }

            return [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($ulid),
                'accompaniment_ulid' => $anchorUlid,
            ];
        })->values()->all();

        return ['rows' => ['accompaniment_syntheses' => $rows]];
    }
}

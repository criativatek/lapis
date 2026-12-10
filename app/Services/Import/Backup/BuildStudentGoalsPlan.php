<?php

namespace App\Services\Import\Backup;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\StudentGoal;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * Schema v36 (E13, EE10) — o plano dos `student_goals`: os objetivos individuais do
 * exportador, ancorados nos seus acompanhamentos.
 *
 * NUMA INSTITUIÇÃO NÃO SE RESTAURAM: pertencem aos acompanhamentos, que o responsável
 * atribui (BuildAccompanimentsPlan também não os restaura) — cada linha é `unsupported`,
 * com o motivo.
 *
 * NUMA ORGANIZAÇÃO PESSOAL voltam só para a mesma conta (o autor primeiro, antes de olhar
 * para o destino). O aluno resolve-se pelo acompanhamento: o do mesmo ficheiro que este
 * restauro escreve ou já encontra, ou um acompanhamento da própria conta com esse ulid.
 * Uma referência a uma sessão do diário que o destino não tem (nem este ficheiro traz)
 * restaura-se SEM ligação, e a pré-visualização diz quantas.
 *
 * NUNCA SOBRESCREVE NEM DUPLICA: o mesmo ulid, ou o mesmo acompanhamento + início +
 * descrição, é `existing`. As linhas do plano nunca levam texto — o escritor lê-o do
 * instantâneo canónico pelo ulid.
 */
class BuildStudentGoalsPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  array<int, array<string, mixed>>  $accompanimentRows  as linhas do plano dos acompanhamentos
     * @param  array<int, array<string, mixed>>  $sessionRows  as linhas do plano das sessões das outras atividades
     * @return array{rows: array{student_goals: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor, array $accompanimentRows, array $sessionRows): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['student_goals' => []]];
        }

        if ($destination->type !== OrganizationType::Personal) {
            return ['rows' => ['student_goals' => collect($rowsIn)->map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'classification' => 'unsupported',
                'reason' => $this->t('Numa instituição os objetivos individuais não se restauram: pertencem aos acompanhamentos, que o responsável da organização atribui.'),
            ])->values()->all()]];
        }

        $ulids = collect($rowsIn)->pluck('ulid');
        $existingByUlid = StudentGoal::query()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->get()->keyBy('ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(StudentGoal::class, $ulids, $destination->getKey());
        $accompanimentPlan = collect($accompanimentRows)->keyBy('ulid');
        $ownAccompaniments = Accompaniment::query()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->whereIn('ulid', collect($rowsIn)->pluck('accompaniment_ulid'))
            ->pluck('id', 'ulid');

        // As sessões que existirão depois do restauro: as do destino com esse ulid, e as do
        // próprio ficheiro que este restauro escreve ou reconhece (o escritor sabe-as pelo ulid do
        // ficheiro, mesmo quando as escreve sob um ulid novo).
        $sessionUlids = collect($rowsIn)->flatMap(fn (array $row): array => array_values(array_filter(array_column($row['observations'] ?? [], 'occurrence_ulid'))))->unique()->values();
        $sessionsHere = $sessionUlids->isEmpty() ? collect() : TimetableActivitySession::query()
            ->where('organization_id', $destination->getKey())
            ->whereIn('ulid', $sessionUlids)
            ->pluck('id', 'ulid');
        $sessionsFromFile = collect($sessionRows)
            ->filter(fn (array $row): bool => $row['classification'] === 'new' || ($row['classification'] === 'existing' && isset($row['existing_id'])))
            ->keyBy('ulid');

        $existingByNaturalKey = $this->naturalKeys($destination, $ownAccompaniments, $accompanimentPlan);

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $existingByUlid, $elsewhere, $accompanimentPlan, $ownAccompaniments, $sessionsHere, $sessionsFromFile, $existingByNaturalKey): array {
            $ulid = $row['ulid'];

            // 1. O autor primeiro — antes de qualquer coisa do destino.
            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este objetivo foi registado por outra conta e não é restaurado: cada profissional tem os seus.')];
            }

            // 2. O mesmo ulid já nesta organização.
            $existing = $existingByUlid->get($ulid);

            if ($existing !== null) {
                return (int) $existing->created_by === (int) $actor->getKey()
                    ? ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $existing->getKey()]
                    : ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este objetivo não pode ser restaurado nesta conta.')];
            }

            // 3. A âncora: o acompanhamento deste ficheiro (novo ou já existente) ou um da própria conta.
            $anchorUlid = (string) $row['accompaniment_ulid'];
            $anchorPlan = $accompanimentPlan->get($anchorUlid);
            $anchorReady = ($anchorPlan !== null && in_array($anchorPlan['classification'], ['new', 'existing'], true))
                || $ownAccompaniments->has($anchorUlid);

            if (! $anchorReady) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O acompanhamento deste objetivo não pôde ser restaurado: o objetivo também não.')];
            }

            // 4. O mesmo objetivo sob outro ulid (restaurar duas vezes).
            $match = $existingByNaturalKey->get($this->naturalKey($anchorUlid, (string) $row['starts_on'], (string) $row['description']));

            if ($match !== null) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $match];
            }

            $lost = 0;

            foreach ((array) ($row['observations'] ?? []) as $observation) {
                $occurrence = is_array($observation) ? ($observation['occurrence_ulid'] ?? null) : null;

                if (is_string($occurrence) && ! $sessionsHere->has($occurrence) && ! $sessionsFromFile->has($occurrence)) {
                    $lost++;
                }
            }

            return [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => $lost > 0
                    ? $this->t(':count observação(ões) apontava(m) para uma sessão do diário que este destino não tem: restaura(m)-se sem essa ligação.', ['count' => (string) $lost])
                    : null,
                'preserve_ulid' => ! $elsewhere->has($ulid),
                'accompaniment_ulid' => $anchorUlid,
                'observations' => count($row['observations'] ?? []),
                'reviews' => count($row['reviews'] ?? []),
                'occurrences_unlinked' => $lost,
            ];
        })->values()->all();

        return ['rows' => ['student_goals' => $rows]];
    }

    /**
     * Os objetivos que já existem nos acompanhamentos que este restauro reconhece, pela
     * chave natural (âncora + início + descrição, decifrada em memória).
     *
     * @param  Collection<string, int>  $ownAccompaniments
     * @param  Collection<string, array<string, mixed>>  $accompanimentPlan
     * @return Collection<string, int>
     */
    private function naturalKeys(Organization $destination, Collection $ownAccompaniments, Collection $accompanimentPlan): Collection
    {
        $anchorIds = $ownAccompaniments->all();

        foreach ($accompanimentPlan as $ulid => $planRow) {
            if ($planRow['classification'] === 'existing' && isset($planRow['existing_id'])) {
                $anchorIds[(string) $ulid] = (int) $planRow['existing_id'];
            }
        }

        if ($anchorIds === []) {
            return collect();
        }

        $ulidById = array_flip(array_map('intval', $anchorIds));

        return StudentGoal::query()
            ->where('organization_id', $destination->getKey())
            ->whereIn('accompaniment_id', array_values($anchorIds))
            ->get()
            ->mapWithKeys(fn (StudentGoal $goal): array => [$this->naturalKey(
                (string) ($ulidById[(int) $goal->accompaniment_id] ?? ''),
                $goal->starts_on->toDateString(),
                (string) $goal->description,
            ) => (int) $goal->getKey()]);
    }

    private function naturalKey(string $anchorUlid, string $startsOn, string $description): string
    {
        return $anchorUlid.'|'.substr($startsOn, 0, 10).'|'.hash('sha256', trim($description));
    }
}

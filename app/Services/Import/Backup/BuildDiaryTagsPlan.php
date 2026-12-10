<?php

namespace App\Services\Import\Backup;

use App\Models\DiaryTag;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;

/**
 * Schema v37 (E13, contributo 1, decisão 4) — o plano das `diary_tags`: as etiquetas pessoais
 * do exportador.
 *
 * NUMA INSTITUIÇÃO NÃO SE RESTAURAM: como as sessões com alunos e os objetivos, pertencem ao
 * diário do Acompanhamento de uma conta pessoal — cada linha é `unsupported`, com o motivo
 * (uma sessão restaurada numa instituição fica só com as etiquetas do sistema).
 *
 * NUMA ORGANIZAÇÃO PESSOAL voltam só para a mesma conta (o autor primeiro, antes de olhar para
 * o destino). NUNCA SOBRESCREVE NEM DUPLICA: o mesmo ulid desta conta, ou uma etiqueta desta
 * conta com o mesmo nome (sem diferença de maiúsculas; a ativa primeiro), é `existing` — as sessões do
 * ficheiro passam a apontar para ela. As linhas do plano nunca levam o texto.
 */
class BuildDiaryTagsPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @return array{rows: array{diary_tags: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['diary_tags' => []]];
        }

        if ($destination->type !== OrganizationType::Personal) {
            return ['rows' => ['diary_tags' => collect($rowsIn)->map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'classification' => 'unsupported',
                'reason' => $this->t('Numa instituição as etiquetas pessoais do diário não se restauram: as sessões restauradas ficam só com as etiquetas do sistema.'),
            ])->values()->all()]];
        }

        $ulids = collect($rowsIn)->pluck('ulid');
        // Todas as linhas com estes ulids, em qualquer organização (as do sistema incluídas).
        $taken = DiaryTag::query()->withoutGlobalScopes()->whereIn('ulid', $ulids)->get()->keyBy('ulid');
        $mine = DiaryTag::query()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->whereNotNull('label')
            ->orderBy('archived_at')
            ->get();
        // A ativa ganha a uma arquivada com o mesmo nome (a primeira de cada nome fica).
        $byLabel = $mine->reverse()->mapWithKeys(fn (DiaryTag $tag): array => [mb_strtolower((string) $tag->label) => (int) $tag->getKey()]);
        $planned = [];

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $destination, $taken, $byLabel, &$planned): array {
            $ulid = $row['ulid'];

            // 1. O autor primeiro — antes de qualquer coisa do destino.
            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Esta etiqueta foi criada por outra conta e não é restaurada: cada profissional tem as suas.')];
            }

            // 2. O mesmo ulid já existe.
            $existing = $taken->get($ulid);

            if ($existing instanceof DiaryTag && (int) $existing->organization_id === (int) $destination->getKey() && (int) $existing->user_id === (int) $actor->getKey()) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existing->getKey()];
            }

            // 3. A mesma etiqueta com outro ulid (o mesmo nome desta conta) — ou repetida neste ficheiro.
            $key = mb_strtolower((string) $row['label']);
            $match = $byLabel->get($key);

            if ($match !== null) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $match];
            }

            if (isset($planned[$key])) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Etiqueta repetida neste ficheiro.')];
            }

            $planned[$key] = true;

            return [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $existing instanceof DiaryTag,
            ];
        })->values()->all();

        return ['rows' => ['diary_tags' => $rows]];
    }
}

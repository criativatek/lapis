<?php

namespace App\Services\Import\Backup;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\PedagogicalResource;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;

/**
 * Schema v43 (E13, EE17) — o plano dos `pedagogical_resources`: os recursos e estratégias do
 * exportador.
 *
 * NUMA INSTITUIÇÃO NÃO SE RESTAURAM: como as etiquetas do diário, o banco pessoal volta só a uma
 * conta pessoal — cada linha é `unsupported`, com o motivo (as referências caem com eles).
 *
 * NUMA ORGANIZAÇÃO PESSOAL voltam só para a mesma conta (o autor primeiro, antes de olhar para o
 * destino). NUNCA SOBRESCREVE NEM DUPLICA: o mesmo ulid desta conta, ou um recurso desta conta com o
 * mesmo tipo, título e ligação (sem diferença de maiúsculas), é `existing` — as referências do
 * ficheiro passam a apontar para ele. Um recurso repetido no ficheiro é `invalid`. As linhas do plano
 * nunca levam o texto.
 */
class BuildPedagogicalResourcesPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @return array{rows: array{pedagogical_resources: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['pedagogical_resources' => []]];
        }

        if ($destination->type !== OrganizationType::Personal) {
            return ['rows' => ['pedagogical_resources' => collect($rowsIn)->map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'classification' => 'unsupported',
                'reason' => $this->t('Numa instituição os recursos pessoais da biblioteca não se restauram.'),
            ])->values()->all()]];
        }

        // Todas as linhas com estes ulids, em qualquer organização.
        $taken = PedagogicalResource::query()->withoutGlobalScopes()->whereIn('ulid', collect($rowsIn)->pluck('ulid'))->get()->keyBy('ulid');
        $mine = PedagogicalResource::query()->withoutGlobalScopes()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->whereNotNull('title')
            ->orderBy('archived_at')
            ->orderBy('id')
            ->get();
        // O ativo ganha a um arquivado com a mesma identidade (o primeiro de cada chave fica).
        $byIdentity = $mine->reverse()->mapWithKeys(fn (PedagogicalResource $resource): array => [
            $this->identity($resource->kind->value, (string) $resource->title, $resource->url) => (int) $resource->getKey(),
        ]);
        $planned = [];

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $destination, $taken, $byIdentity, &$planned): array {
            $ulid = $row['ulid'];

            // 1. O autor primeiro — antes de qualquer coisa do destino.
            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este recurso foi criado por outra conta e não é restaurado: cada profissional tem a sua biblioteca.')];
            }

            // 2. O mesmo ulid já existe nesta conta.
            $existing = $taken->get($ulid);

            if ($existing instanceof PedagogicalResource && (int) $existing->organization_id === (int) $destination->getKey() && (int) $existing->user_id === (int) $actor->getKey()) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existing->getKey()];
            }

            // 3. O mesmo recurso com outro ulid — ou repetido neste ficheiro.
            $key = $this->identity((string) $row['kind'], (string) $row['title'], $row['url'] ?? null);
            $match = $byIdentity->get($key);

            if ($match !== null) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $match];
            }

            if (isset($planned[$key])) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Recurso repetido neste ficheiro.')];
            }

            $planned[$key] = true;

            return [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $existing instanceof PedagogicalResource,
            ];
        })->values()->all();

        return ['rows' => ['pedagogical_resources' => $rows]];
    }

    private function identity(string $kind, string $title, ?string $url): string
    {
        return $kind.'|'.mb_strtolower(trim($title)).'|'.mb_strtolower(trim((string) $url));
    }
}

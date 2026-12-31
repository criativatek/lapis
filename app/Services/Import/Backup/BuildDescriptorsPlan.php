<?php

namespace App\Services\Import\Backup;

use App\Models\DescriptorDimension;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\User;
use App\Services\Assessment\Descriptors\DescriptorTextGuard;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * Schema v61 (P8.2, D2) — o plano dos `descriptors`: a biblioteca pessoal de descritores do
 * exportador.
 *
 * VOLTAM SÓ PARA A MESMA CONTA (o autor primeiro, antes de olhar para o destino), na organização de
 * destino — pessoal ou instituição: a biblioteca é transversal e não depende de turmas. Voltam
 * PRIVADOS (um descritor que vinha partilhado não se partilha sozinho noutro sítio).
 *
 * NUNCA SOBRESCREVE NEM DUPLICA, E ISTO PRIMEIRO: o mesmo ulid desta conta, ou um descritor desta
 * conta com o mesmo tipo e o mesmo texto normalizado, é `existing` — antes da guarda, porque o que
 * a conta já tem não se recusa.
 *
 * DEPOIS, A MESMA GUARDA DE NOMES da biblioteca: um descritor com uma coincidência forte (ver
 * DescriptorTextGuard) fica `invalid`, com um motivo que identifica o descritor com o nome tapado e
 * o tipo, sem nomear o aluno. Uma coincidência fraca entra: na origem já tinha sido aceite, com
 * confirmação expressa.
 *
 * O máximo de descritores ativos aplica-se aqui (o excedente fica `invalid`, com o motivo) e volta a
 * verificar-se na escrita, debaixo do bloqueio por utilizador (WriteDescriptors).
 */
class BuildDescriptorsPlan
{
    use ResolvesBackupReferences;

    public function __construct(private readonly DescriptorTextGuard $guard) {}

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @return array{rows: array{descriptors: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['descriptors' => []]];
        }

        $ulids = collect($rowsIn)->pluck('ulid');
        // Todas as linhas da biblioteca com estes ulids, em qualquer organização.
        $taken = ReportLibraryEntry::query()->withoutGlobalScopes()->whereIn('ulid', $ulids)->get()->keyBy('ulid');
        $mine = ReportLibraryEntry::query()->withoutGlobalScopes()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->whereIn('kind', DescriptorDimension::kinds())
            ->orderBy('archived_at')
            ->get();
        // O ativo ganha a um arquivado com o mesmo texto: `archived_at` NULL vem primeiro, a ordem
        // inverte-se e, em `mapWithKeys`, o último de cada chave (o ativo) fica.
        $byText = $mine->reverse()->mapWithKeys(fn (ReportLibraryEntry $entry): array => [
            $entry->kind.'|'.ReportLibraryEntry::descriptorKey((string) $entry->label) => (int) $entry->getKey(),
        ]);
        $seen = [];
        // Os ativos do ficheiro primeiro: entre um ativo e um arquivado com o mesmo texto, fica o ativo.
        $ordered = collect($rowsIn)->sortBy(fn (array $row): int => ($row['archived'] ?? false) === true ? 1 : 0);
        // O máximo de descritores ativos por pessoa: o que passa dele fica por restaurar, com o motivo.
        $room = ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX - $mine->whereNull('archived_at')->count();

        $byUlid = [];
        // Os nomes dos alunos da conta, lidos uma só vez para todas as linhas.
        $guard = $this->guard->remembering($actor);

        foreach ($ordered as $row) {
            $byUlid[$row['ulid']] = $this->classify($row, $actor, $destination, $taken, $byText, $seen, $room, $guard);
        }

        // As linhas do plano ficam pela ordem do ficheiro.
        $rows = collect($rowsIn)->map(fn (array $row): array => $byUlid[$row['ulid']])->values()->all();

        return ['rows' => ['descriptors' => $rows]];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<string, ReportLibraryEntry>  $taken
     * @param  Collection<non-falsy-string, int>  $byText
     * @param  array<string, true>  $seen  the type+text keys already planned as new
     * @return array<string, mixed>
     */
    private function classify(array $row, User $actor, Organization $destination, Collection $taken, Collection $byText, array &$seen, int &$room, DescriptorTextGuard $guard): array
    {
        $ulid = $row['ulid'];

        // 1. O autor primeiro — antes de qualquer coisa do destino.
        if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
            return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este descritor foi criado por outra conta e não é restaurado: cada professor tem a sua biblioteca.')];
        }

        // 2. O mesmo ulid já existe nesta conta e neste destino (antes da guarda: o que já cá está não se recusa).
        $existing = $taken->get($ulid);

        if ($existing instanceof ReportLibraryEntry && (int) $existing->organization_id === (int) $destination->getKey() && (int) $existing->user_id === (int) $actor->getKey()) {
            return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existing->getKey()];
        }

        // 3. O mesmo descritor com outro ulid (o mesmo tipo e texto desta conta) — ou repetido no ficheiro.
        $key = $row['dimension'].'|'.ReportLibraryEntry::descriptorKey((string) $row['text']);
        $match = $byText->get($key);

        if ($match !== null) {
            return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $match];
        }

        if (isset($seen[$key])) {
            return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Descritor repetido neste ficheiro.')];
        }

        // 4. Nunca com o nome de um aluno. O motivo identifica o descritor com o nome tapado.
        $name = $guard->inspect((string) $row['text'], $actor);

        if ($name?->strong === true) {
            return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O descritor «:text» (:dimension) tem o nome de um aluno e não é restaurado: um descritor serve para vários alunos.', [
                'text' => $name->masked((string) $row['text']),
                'dimension' => (string) DescriptorDimension::tryFrom((string) $row['dimension'])?->label(),
            ])];
        }

        if (($row['archived'] ?? false) !== true) {
            if ($room <= 0) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('A biblioteca já tem :max descritores ativos: este fica por restaurar.', ['max' => (string) ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX])];
            }

            $room--;
        }

        $seen[$key] = true;

        return [
            'ulid' => $ulid,
            'classification' => 'new',
            'reason' => null,
            'preserve_ulid' => ! $existing instanceof ReportLibraryEntry,
        ];
    }
}

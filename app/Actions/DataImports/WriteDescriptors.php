<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\DescriptorDimension;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\User;

/**
 * Escreve os `descriptors` que o plano classificou como `new` (schema v61, P8.2), sempre em nome da
 * conta que confirma (o plano já provou que o ficheiro é dela), na organização de destino, PRIVADOS.
 * Os textos leem-se do instantâneo canónico pelo ulid. O plano já aplicou o máximo e os repetidos;
 * depois do bloqueio por utilizador, a escrita volta a verificar os dois (o estado pode ter mudado
 * noutro separador) e deixa de fora só a linha em conflito, em `$skipped`.
 */
class WriteDescriptors
{
    use ResolvesWrittenReferences;

    /**
     * As linhas `new` que não se escreveram, com o motivo (frases fixas, nunca o texto): entre o
     * plano e a escrita, outro separador criou o mesmo descritor ou encheu a biblioteca. Só essa
     * linha fica de fora; o restauro segue.
     *
     * @var list<array{ulid: string, reason: string}>
     */
    public array $skipped = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's descriptors
     */
    public function write(array $rows, array $canonical, Organization $organization, User $actor): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;

        // O mesmo bloqueio por utilizador das escritas da biblioteca (dentro da transação do restauro):
        // um descritor criado noutro separador ao mesmo tempo não passa o máximo nem duplica em silêncio.
        if ($rows !== []) {
            User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        }

        // Depois do bloqueio, o estado verdadeiro: os ativos e as chaves que a conta já tem. Também
        // com bloqueio: em REPEATABLE READ (MySQL) uma leitura simples veria o instantâneo do início
        // da transação, sem o que outro separador acabou de gravar.
        $mine = ReportLibraryEntry::query()->withoutGlobalScopes()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $actor->getKey())
            ->whereIn('kind', DescriptorDimension::kinds())
            ->lockForUpdate()
            ->get(['kind', 'descriptor_key', 'archived_at']);
        $active = $mine->whereNull('archived_at')->count();
        $taken = $mine->mapWithKeys(fn (ReportLibraryEntry $entry): array => [$entry->kind.'|'.$entry->descriptor_key => true])->all();

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);

            if ($detail === null) {
                continue;
            }

            $key = $detail['dimension'].'|'.ReportLibraryEntry::descriptorKey((string) $detail['text']);

            if (isset($taken[$key])) {
                $this->skipped[] = ['ulid' => (string) $row['ulid'], 'reason' => (string) __('Este descritor já está na biblioteca: não foi restaurado outra vez.')];

                continue;
            }

            if (! $detail['archived'] && $active >= ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX) {
                $this->skipped[] = ['ulid' => (string) $row['ulid'], 'reason' => (string) __('A biblioteca já tem :max descritores ativos: este fica por restaurar.', ['max' => (string) ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX])];

                continue;
            }

            $entry = new ReportLibraryEntry;
            $entry->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organization->getKey(),
                'user_id' => $actor->getKey(),
                'created_by' => $actor->getKey(),
                'kind' => $detail['dimension'],
                'label' => $detail['text'],
                'active' => true,
                'shared_at' => null,
                'archived_at' => $detail['archived'] ? now() : null,
            ])->save();

            $created++;
            $taken[$key] = true;
            $active += $detail['archived'] ? 0 : 1;
        }

        return $created;
    }
}

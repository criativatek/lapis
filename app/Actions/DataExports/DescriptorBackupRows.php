<?php

namespace App\Actions\DataExports;

use App\Models\DescriptorDimension;
use App\Models\ReportLibraryEntry;
use App\Models\User;

/**
 * Schema v61 (P8.2, D2) — os DESCRITORES DO EXPORTADOR na organização exportada: a biblioteca
 * pessoal (consolidadas, dificuldades, orientações), também os arquivados, com a marca de
 * partilhado. Os descritores de colegas nunca viajam, nem as outras entradas da biblioteca
 * pedagógica (as do sistema já existem em qualquer destino).
 *
 * Nunca leva `id`, `organization_id` nem `user_id`: o dono é o exportador (`author_email`). Não há
 * dados de alunos: o texto é pedagógico e a aplicação recusa-o com o nome de um aluno.
 */
class DescriptorBackupRows
{
    /**
     * @return list<array{ulid: string, author_email: string, dimension: string, text: string, shared: bool, archived: bool}>
     */
    public function for(User $user): array
    {
        return array_values(ReportLibraryEntry::query()
            ->whereIn('kind', DescriptorDimension::kinds())
            ->where('user_id', $user->getKey())
            ->whereNotNull('organization_id')
            ->orderBy('id')
            ->get()
            ->map(fn (ReportLibraryEntry $entry): array => [
                'ulid' => (string) $entry->ulid,
                'author_email' => (string) $user->email,
                'dimension' => $entry->kind,
                'text' => $entry->label,
                'shared' => $entry->isShared(),
                'archived' => $entry->isArchived(),
            ])
            ->all());
    }
}

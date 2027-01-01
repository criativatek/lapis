<?php

namespace App\Services\Import\Backup;

use Illuminate\Support\Collection;

/**
 * Como uma turma, um perfil ou um domínio de uma cópia aponta para a sua disciplina.
 *
 * Esquema 62 (desde esta correção): pela referência estável (`subject_ulid`), porque o nome de uma
 * disciplina não é único na conta — o formulário não o exige e o Ensino Superior cria de propósito uma
 * segunda disciplina com o nome de uma que já existe. Um ulid que o ficheiro não tem é uma linha sem
 * disciplina (inválida), nunca «a disciplina com o mesmo nome».
 *
 * Ficheiros sem a referência (até à v61, e os da v62 escritos antes desta correção): pelo nome, como
 * sempre. Com dois nomes iguais no ficheiro, ganha a disciplina que alguma linha do ficheiro usa; entre
 * duas igualmente usadas, fica o comportamento de antes (a última). Esses ficheiros nunca levavam
 * disciplinas sem uso, por isso nada muda para eles.
 *
 * A coleção que o plano das disciplinas devolve (`byName`) tem uma entrada por nome e outra por
 * `ulid:<ulid>`; esta classe escolhe a certa.
 */
final class SubjectReference
{
    /**
     * @param  Collection<string, array<string, mixed>>  $subjects
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    public static function find(Collection $subjects, array $row): ?array
    {
        $ulid = $row['subject_ulid'] ?? null;

        if (is_string($ulid) && $ulid !== '') {
            return $subjects->get('ulid:'.$ulid);
        }

        return is_string($row['subject'] ?? null) ? $subjects->get($row['subject']) : null;
    }

    /** @param  array<string, mixed>  $row */
    public static function names(array $row): bool
    {
        return ($row['subject'] ?? null) !== null || ($row['subject_ulid'] ?? null) !== null;
    }
}

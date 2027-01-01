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
 * Linhas sem a referência (até à v61, e as turmas, perfis e domínios das cópias v62 escritas antes desta
 * correção): pelo nome, como sempre — com dois nomes iguais no ficheiro, a última. Essas cópias só levavam
 * disciplinas usadas; a única regra nova é que uma disciplina que a cópia leva sem uso nunca tira o nome a
 * outra. LIMITAÇÃO conhecida, anterior: nesses ficheiros, duas disciplinas homónimas ambas em uso continuam
 * ambíguas e as linhas vão para a última.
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

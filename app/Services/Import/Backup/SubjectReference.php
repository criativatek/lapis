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
 * correção): pelo nome. Um nome que o ficheiro dá a mais do que uma disciplina nunca chega aqui por
 * resolver: SubjectAmbiguity dá-lhe a referência estável (a regra segura ou a escolha do professor) ou
 * marca-o (`subject_ambiguous`), e então não se resolve.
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
        // Um nome ambíguo por decidir (ou que o professor decidiu não restaurar) nunca se resolve.
        if (isset($row['subject_ambiguous'])) {
            return null;
        }

        $ulid = $row['subject_ulid'] ?? null;

        if (is_string($ulid) && $ulid !== '') {
            return $subjects->get('ulid:'.$ulid);
        }

        return is_string($row['subject'] ?? null) ? $subjects->get($row['subject']) : null;
    }

    /**
     * Why a row of an ambiguous subject name is not restored, or null.
     *
     * @param  array<string, mixed>  $row
     */
    public static function refusal(array $row): ?string
    {
        return match ($row['subject_ambiguous'] ?? null) {
            'pending' => (string) __('Há mais do que uma disciplina «:name» nesta cópia: indique a correspondência em «Disciplinas com o mesmo nome».', ['name' => (string) ($row['subject'] ?? '')]),
            'skipped' => (string) __('Não restaurado: escolheu não associar estes elementos a nenhuma disciplina «:name».', ['name' => (string) ($row['subject'] ?? '')]),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $row */
    public static function names(array $row): bool
    {
        return ($row['subject'] ?? null) !== null || ($row['subject_ulid'] ?? null) !== null;
    }
}

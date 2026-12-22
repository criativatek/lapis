<?php

namespace App\Services\Import\Backup;

use Illuminate\Support\Collection;

/**
 * Como uma linha de uma cópia aponta para um ano letivo.
 *
 * Esquema ≥56: pela referência estável (`academic_year_ulid`), porque a designação já não é única
 * na conta (a escola e o superior, ou duas instituições, podem ter «2026/2027»).
 * Esquema ≤55: só pela designação, que nesses ficheiros era única — e resolve-se SEMPRE dentro do
 * ficheiro (o ano do ficheiro é que traz o nível e a instituição), nunca por «a primeira designação
 * igual» que a conta tenha.
 *
 * A coleção que o plano dos anos devolve (`byLabel`) tem uma entrada por designação e outra por
 * `ulid:<ulid>`; esta classe escolhe a certa. Com duas designações iguais no ficheiro, a entrada
 * por designação é ambígua e nunca é usada por uma linha que traga a referência estável.
 */
final class YearReference
{
    /** @param  array<string, mixed>  $row */
    public static function key(array $row): ?string
    {
        $ulid = $row['academic_year_ulid'] ?? null;

        if (is_string($ulid) && $ulid !== '') {
            return 'ulid:'.$ulid;
        }

        return is_string($row['academic_year'] ?? null) ? $row['academic_year'] : null;
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $years
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    public static function find(Collection $years, array $row): ?array
    {
        $key = self::key($row);

        if ($key === null) {
            return null;
        }

        // Com referência estável a designação NUNCA é procurada: um ulid que o ficheiro não tem é uma linha
        // sem ano (inválida), e não a linha de «um ano com a mesma designação» — que podia ser de outro nível.
        return $years->get($key);
    }

    /**
     * Whether two rows point at the same year of the file.
     *
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    public static function same(array $left, array $right): bool
    {
        return self::key($left) === self::key($right);
    }
}

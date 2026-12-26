<?php

namespace App\Services\HigherEducation;

use App\Models\SchoolClass;
use Illuminate\Support\Str;

/**
 * Quando duas unidades curriculares são «a mesma» — uma só regra para criar e para corrigir.
 *
 * Compara-se sem distinguir maiúsculas, acentos nem espaços nas pontas: a collation da base de
 * dados (utf8mb4_unicode_ci) também não distingue, e «ÚF01» bateria na restrição de «UF01» (erro 500).
 */
final class UnitIdentity
{
    public static function fold(?string $value): string
    {
        return Str::lower(Str::ascii(Str::trim((string) $value)));
    }

    /** A mesma edição / turma e o mesmo código; sem código, o mesmo nome. */
    public static function repeats(SchoolClass $unit, ?string $code, string $name, string $label): bool
    {
        if (self::fold($unit->label) !== self::fold($label)) {
            return false;
        }

        return filled($code)
            ? self::fold($unit->subject?->code) === self::fold($code)
            : self::fold($unit->subject?->name) === self::fold($name);
    }
}

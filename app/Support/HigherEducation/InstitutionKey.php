<?php

namespace App\Support\HigherEducation;

use App\Models\EducationLevel;
use Illuminate\Support\Str;

/**
 * A chave de identificação da instituição de um ano letivo do Ensino Superior.
 *
 * Um ano identifica-se por (nível de ensino, chave da instituição, designação). A chave é o
 * nome da instituição normalizado, de forma determinística:
 *  1. aparar espaços nas pontas;
 *  2. colapsar qualquer sequência de espaços em branco (incluindo tabulações e espaços
 *     não separáveis) num único espaço;
 *  3. passar a minúsculas;
 *  4. remover acentos (translitera para ASCII: «Évora» → «evora»);
 *  5. cortar aos 160 caracteres, o tamanho da coluna.
 *
 * Sem nome (ou só espaços) a chave é a cadeia vazia. Nunca é `null`: o índice único não
 * aceita duplicados com NULL, e a cadeia vazia é um valor como outro qualquer.
 * Os anos da escola têm sempre a chave vazia. O nome tal como foi escrito vive à parte,
 * em `institution_name`, e é esse que se mostra.
 */
final class InstitutionKey
{
    public const MAX_LENGTH = 160;

    public static function from(?string $institutionName): string
    {
        if ($institutionName === null) {
            return '';
        }

        $collapsed = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $institutionName));
        $key = Str::ascii(mb_strtolower($collapsed, 'UTF-8'));
        $key = trim((string) preg_replace('/\s+/', ' ', $key));

        return mb_substr($key, 0, self::MAX_LENGTH);
    }

    public static function forYear(EducationLevel $level, ?string $institutionName): string
    {
        return $level === EducationLevel::Higher ? self::from($institutionName) : '';
    }
}

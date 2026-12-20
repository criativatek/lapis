<?php

namespace App\Support\Students;

use App\Models\StudentIdentity;
use Illuminate\Support\Str;

/**
 * «ESTES DOIS REGISTOS PODEM SER O MESMO ALUNO?» — a única regra de semelhança
 * da aplicação. Serve a prevenção (antes de criar) e a unificação (depois).
 *
 * SUGERE, NUNCA DECIDE. Dois homónimos são duas pessoas, e quem o sabe é o
 * professor: o resultado serve para lhe perguntar, nunca para juntar, escolher
 * ou recusar sozinho.
 *
 * Não lê a base de dados nem conhece organizações: quem chama entrega-lhe apenas
 * alunos da mesma organização a que o utilizador já chega.
 *
 * O QUE SEPARA: dois n.os de processo diferentes, ou duas datas de nascimento
 * diferentes, são duas pessoas — seja qual for o nome.
 */
final class StudentLikeness
{
    /** O mesmo nome completo, ou o mesmo n.º de processo. */
    public const SAME = 'same';

    /** Um nome abreviado, umas iniciais ou uma gralha do outro. */
    public const SIMILAR = 'similar';

    private const PARTICLES = ['de', 'da', 'do', 'das', 'dos', 'e'];

    /** Uma gralha só se admite em palavras com este comprimento: «Ana» e «Ava» são dois nomes. */
    private const TYPO_MINIMUM_LENGTH = 5;

    private function __construct() {}

    public static function ofIdentities(?StudentIdentity $a, ?StudentIdentity $b): ?string
    {
        if ($a === null || $b === null) {
            return null;
        }

        return self::compare(
            $a->display_name, $b->display_name,
            $a->processNumber(), $b->processNumber(),
            $a->birth_date?->toDateString(), $b->birth_date?->toDateString(),
        );
    }

    public static function compare(
        string $nameA,
        string $nameB,
        ?string $processNumberA = null,
        ?string $processNumberB = null,
        ?string $birthDateA = null,
        ?string $birthDateB = null,
    ): ?string {
        $numberA = self::blankToNull($processNumberA);
        $numberB = self::blankToNull($processNumberB);

        if ($numberA !== null && $numberB !== null) {
            return $numberA === $numberB ? self::SAME : null;
        }

        if ($birthDateA !== null && $birthDateB !== null && $birthDateA !== $birthDateB) {
            return null;
        }

        $a = self::words($nameA);
        $b = self::words($nameB);

        if ($a === [] || $b === []) {
            return null;
        }

        if ($a === $b) {
            return self::SAME;
        }

        $initialsA = self::initials($nameA, $a);
        $initialsB = self::initials($nameB, $b);

        if ($initialsA !== null || $initialsB !== null) {
            return self::initialsAgree($initialsA ?? self::initialsOf($a), $initialsB ?? self::initialsOf($b))
                ? self::SIMILAR
                : null;
        }

        return self::isShortFormOf(...(count($a) <= count($b) ? [$a, $b] : [$b, $a])) ? self::SIMILAR : null;
    }

    /**
     * O nome normalizado pela regra de comparação (sem acentos, maiúsculas, pontuação nem
     * partículas), ou '' se não tem nenhum. Dois nomes com a mesma chave são «o mesmo nome».
     */
    public static function nameKey(string $name): string
    {
        return implode(' ', self::words($name));
    }

    /**
     * As palavras do nome: sem acentos, minúsculas, sem pontuação nem partículas.
     *
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $plain = Str::of($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->toString();

        return $plain === ''
            ? []
            : array_values(array_filter(explode(' ', $plain), fn (string $word): bool => ! in_array($word, self::PARTICLES, true) || $word === $plain));
    }

    /**
     * As iniciais, se o nome foi escrito só com elas: «M. J. S.», «M J S» ou «MJS».
     * Uma só letra não identifica ninguém.
     *
     * @param  list<string>  $words
     */
    private static function initials(string $name, array $words): ?string
    {
        $letters = implode('', $words);

        if (strlen($letters) < 2) {
            return null;
        }

        $onlyLetters = array_filter($words, fn (string $word): bool => strlen($word) > 1) === [];
        $acronym = count($words) === 1 && strlen($letters) <= 5 && preg_match('/^\p{Lu}+$/u', trim($name)) === 1;

        return $onlyLetters || $acronym ? $letters : null;
    }

    /** @param  list<string>  $words */
    private static function initialsOf(array $words): string
    {
        return implode('', array_map(fn (string $word): string => $word[0], $words));
    }

    /** A primeira letra é a mesma e as do mais curto aparecem, por ordem, no mais longo. */
    private static function initialsAgree(string $a, string $b): bool
    {
        [$short, $long] = strlen($a) <= strlen($b) ? [$a, $b] : [$b, $a];

        return strlen($short) >= 2
            && $short[0] === $long[0]
            && self::inOrder(str_split($short), str_split($long), fn (string $x, string $y): bool => $x === $y);
    }

    /**
     * «Maria Silva» e «Maria João Santos Silva»: o mesmo primeiro nome, e o resto
     * do mais curto aparece, por ordem, no mais longo («Maria S.» incluído).
     *
     * @param  list<string>  $short
     * @param  list<string>  $long
     */
    private static function isShortFormOf(array $short, array $long): bool
    {
        return self::sameWord($short[0], $long[0])
            && self::inOrder(array_slice($short, 1), array_slice($long, 1), self::sameWord(...));
    }

    /**
     * @param  list<string>  $needles
     * @param  list<string>  $haystack
     * @param  callable(string, string): bool  $matches
     */
    private static function inOrder(array $needles, array $haystack, callable $matches): bool
    {
        $position = 0;

        foreach ($needles as $needle) {
            while ($position < count($haystack) && ! $matches($needle, $haystack[$position])) {
                $position++;
            }

            if ($position === count($haystack)) {
                return false;
            }

            $position++;
        }

        return true;
    }

    private static function sameWord(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        if (strlen($a) === 1 || strlen($b) === 1) {
            return $a[0] === $b[0];
        }

        return min(strlen($a), strlen($b)) >= self::TYPO_MINIMUM_LENGTH && levenshtein($a, $b) === 1;
    }

    private static function blankToNull(?string $value): ?string
    {
        $value = Str::of((string) $value)->squish()->lower()->toString();

        return $value === '' ? null : $value;
    }
}

<?php

namespace App\Support\ExperimentalAreas;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * O registo das áreas experimentais. Uma área entra aqui com a chave do módulo que abre e o motivo
 * fixo das suas concessões; o resto (modo de ativação, data de fim) vem da configuração.
 *
 * O Ensino Superior NÃO está registado: tem a sua própria ativação (`App\Support\HigherEducation`),
 * em produção, e não se refatora para aqui sem uma decisão à parte.
 */
final class ExperimentalAreas
{
    public const ACCOMPANIMENT = 'accompaniment';

    /**
     * Motivo gravado nas concessões de cada área. É o que as distingue: não se muda depois de haver
     * concessões, senão as antigas deixam de ser reconhecidas.
     *
     * @var array<string, string>
     */
    private const GRANT_REASONS = [
        self::ACCOMPANIMENT => 'Experimentação da área — Educação Especial e Inclusão',
    ];

    public static function for(string $key): ExperimentalArea
    {
        return self::find($key) ?? throw new InvalidArgumentException("Área experimental desconhecida: {$key}");
    }

    public static function find(string $key): ?ExperimentalArea
    {
        $reason = self::GRANT_REASONS[$key] ?? null;

        return $reason === null ? null : new ExperimentalArea($key, $reason);
    }

    /**
     * A área a que pertence uma concessão com este motivo, se pertencer a alguma. A comparação segue
     * a colação da base de dados (`utf8mb4_unicode_ci`): sem distinguir maiúsculas, acentos nem
     * espaços nas pontas — o que o MySQL dá como igual, aqui também é.
     */
    public static function forGrantReason(?string $reason): ?ExperimentalArea
    {
        if ($reason === null) {
            return null;
        }

        $normalized = self::normalize($reason);

        foreach (self::GRANT_REASONS as $key => $grantReason) {
            if (self::normalize($grantReason) === $normalized) {
                return new ExperimentalArea($key, $grantReason);
            }
        }

        return null;
    }

    /** Se este motivo está reservado às concessões de uma área (não se usa numa atribuição manual). */
    public static function isReservedReason(?string $reason): bool
    {
        return self::forGrantReason($reason) !== null;
    }

    private static function normalize(string $value): string
    {
        return mb_strtolower(Str::ascii(trim($value)));
    }

    /**
     * @return list<ExperimentalArea>
     */
    public static function all(): array
    {
        return array_map(
            fn (string $key): ExperimentalArea => new ExperimentalArea($key, self::GRANT_REASONS[$key]),
            array_keys(self::GRANT_REASONS),
        );
    }
}

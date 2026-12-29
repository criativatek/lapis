<?php

namespace App\Support\ExperimentalAreas;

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

    /** A área a que pertence uma concessão com este motivo, se pertencer a alguma. */
    public static function forGrantReason(?string $reason): ?ExperimentalArea
    {
        $key = $reason === null ? false : array_search($reason, self::GRANT_REASONS, true);

        return $key === false ? null : new ExperimentalArea($key, self::GRANT_REASONS[$key]);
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

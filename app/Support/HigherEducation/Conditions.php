<?php

namespace App\Support\HigherEducation;

use App\Models\HigherEducationConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Support\Legal\PrivacyVersion;
use App\Support\Tenancy\CurrentOrganization;

/**
 * Que condições do Ensino Superior se aplicam a uma conta, e se quem escreve já aceitou a versão
 * em vigor. Sem essa aceitação a área fica para consulta e exportação.
 */
final class Conditions
{
    public const SYNTHETIC = 'synthetic';

    public const REAL_DATA = 'real_data';

    /**
     * «Dados reais» exige, cumulativamente: a chave ligada, os textos legais do ensino superior em
     * vigor, e um acesso que não venha da ativação autónoma. Tudo o resto é «fictícios».
     */
    public static function mode(Organization $organization): string
    {
        return config('lapis.higher_education.real_data_enabled') === true
            && PrivacyVersion::describesHigherEducation()
            && ! Activation::accessIsSelfService((int) $organization->getKey())
                ? self::REAL_DATA
                : self::SYNTHETIC;
    }

    public static function version(string $mode): string
    {
        return (string) config("higher_education_conditions.{$mode}.version");
    }

    /**
     * O texto de uma modalidade, com o fim previsto no lugar de `:until` (sem data, sem o parêntese).
     *
     * @return array{mode: string, version: string, items: list<array{title: string, body: string}>, acceptance: string, declaration: string|null}
     */
    public static function text(string $mode, ?string $until): array
    {
        /** @var list<array{title: string, body: string}> $items */
        $items = config("higher_education_conditions.{$mode}.items");

        return [
            'mode' => $mode,
            'version' => self::version($mode),
            'items' => array_map(fn (array $item): array => [
                'title' => $item['title'],
                'body' => $until === null
                    ? str_replace('(prevista até :until). ', '', $item['body'])
                    : str_replace(':until', $until, $item['body']),
            ], $items),
            'acceptance' => (string) config("higher_education_conditions.{$mode}.acceptance"),
            'declaration' => config("higher_education_conditions.{$mode}.declaration"),
        ];
    }

    /** Se esta pessoa, nesta organização, já aceitou a versão em vigor da modalidade aplicável. */
    public static function accepted(Organization $organization, User $user): bool
    {
        $mode = self::mode($organization);

        return app(CurrentOrganization::class)->runFor($organization, fn (): bool => HigherEducationConditionAcceptance::query()
            ->where('user_id', $user->getKey())
            ->where('mode', $mode)
            ->where('version', self::version($mode))
            ->exists());
    }
}

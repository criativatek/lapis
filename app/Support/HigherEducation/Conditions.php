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
     * «Dados reais» exige, cumulativamente: a conta autorizada (`realDataAuthorised`) e quem escreve
     * com a autenticação em dois passos ativa. Tudo o resto é «fictícios».
     */
    public static function mode(Organization $organization, ?User $user): string
    {
        return $user !== null && $user->hasEnabledTwoFactorAuthentication() && self::realDataAuthorised($organization)
            ? self::REAL_DATA
            : self::SYNTHETIC;
    }

    /**
     * A autorização da organização: a chave global ou a lista de organizações, os textos legais do
     * ensino superior em vigor, e um acesso que não venha da ativação autónoma.
     */
    public static function realDataAuthorised(Organization $organization): bool
    {
        $listed = in_array((int) $organization->getKey(), (array) config('lapis.higher_education.real_data_organizations'), true);

        return ($listed || config('lapis.higher_education.real_data_enabled') === true)
            && PrivacyVersion::describesHigherEducation()
            && ! Activation::accessIsSelfService((int) $organization->getKey());
    }

    /** Autorizada para dados reais, mas falta a autenticação em dois passos a esta pessoa. */
    public static function needsTwoFactor(Organization $organization, User $user): bool
    {
        return ! $user->hasEnabledTwoFactorAuthentication() && self::realDataAuthorised($organization);
    }

    public static function version(string $mode): string
    {
        return (string) config("higher_education_conditions.{$mode}.version");
    }

    /**
     * O texto de uma modalidade, com o fim previsto no lugar de `:until` (sem data, sem o parêntese).
     *
     * @return array{mode: string, version: string, items: list<array{title: string, body: string}>, acceptance: string}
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
        ];
    }

    /**
     * Se esta pessoa, nesta organização, já aceitou a versão em vigor da modalidade aplicável.
     *
     * Quem já aceitou «dados reais» e deixou de ter a autenticação em dois passos NÃO passa para os
     * fictícios por isso: o que lá está é real, e a escrita espera que a volte a ativar.
     */
    public static function accepted(Organization $organization, User $user): bool
    {
        $mode = self::mode($organization, $user);
        $lapsed = self::needsTwoFactor($organization, $user);

        return app(CurrentOrganization::class)->runFor($organization, function () use ($user, $mode, $lapsed): bool {
            $own = HigherEducationConditionAcceptance::query()->where('user_id', $user->getKey());

            if ($lapsed && (clone $own)->where('mode', self::REAL_DATA)->exists()) {
                return false;
            }

            return $own->where('mode', $mode)->where('version', self::version($mode))->exists();
        });
    }
}

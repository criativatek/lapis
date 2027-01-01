<?php

namespace App\Support\HigherEducation;

use App\Models\HigherEducationConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use App\Support\Legal\TransversalAcceptance;
use App\Support\Tenancy\CurrentOrganization;

/**
 * Que condições do Ensino Superior se aplicam a uma conta, e se quem escreve já aceitou a versão
 * em vigor. Sem essa aceitação a área fica para consulta e exportação.
 */
final class Conditions
{
    public const SYNTHETIC = 'synthetic';

    public const REAL_DATA = 'real_data';

    /** A modalidade das condições que se aplica à conta: «dados reais» só numa organização autorizada. */
    public static function mode(Organization $organization): string
    {
        return self::realDataAuthorised($organization) ? self::REAL_DATA : self::SYNTHETIC;
    }

    /**
     * A autorização da organização: a chave global ou a lista de organizações, as condições específicas
     * do ensino superior publicadas, e um acesso que não venha da ativação autónoma.
     */
    public static function realDataAuthorised(Organization $organization): bool
    {
        $listed = in_array((int) $organization->getKey(), (array) config('lapis.higher_education.real_data_organizations'), true);

        return ($listed || config('lapis.higher_education.real_data_enabled') === true)
            && PrivacyVersion::higherEducationConditionsDate() !== null
            && ! Activation::accessIsSelfService((int) $organization->getKey());
    }

    /**
     * Numa organização autorizada a dados reais, escrever exige a autenticação em dois passos ativa,
     * seja qual for a modalidade já aceite (as chaves de acesso não contam).
     */
    public static function needsTwoFactor(Organization $organization, User $user): bool
    {
        return ! $user->hasEnabledTwoFactorAuthentication() && self::realDataAuthorised($organization);
    }

    /** Se esta pessoa pode alterar dados do ensino superior nesta organização. */
    public static function canWrite(Organization $organization, User $user): bool
    {
        return ! self::needsTwoFactor($organization, $user) && self::accepted($organization, $user);
    }

    /** O motivo do bloqueio, para quem não pode escrever. */
    public static function refusal(Organization $organization, User $user): string
    {
        return self::needsTwoFactor($organization, $user)
            ? __('Para alterar dados do ensino superior é preciso ter a autenticação em dois passos ativa (Configurações › Segurança). Nada foi gravado.')
            : __('Antes de alterar dados do ensino superior, é preciso aceitar as condições em vigor. Nada foi gravado.');
    }

    /**
     * Para onde leva o aviso da recusa: sem a autenticação de dois fatores, a Configurações › Segurança
     * (onde se ativa); senão, às condições (onde se aceitam). Numa sessão de suporte técnico a Segurança
     * é recusada: sem ligação (`null`), em vez de uma que acaba num 403.
     *
     * @return array{label: string, href: string}|null
     */
    public static function refusalAction(Organization $organization, User $user, bool $supportSession = false): ?array
    {
        if (self::needsTwoFactor($organization, $user)) {
            return $supportSession ? null : ['label' => __('Ativar a autenticação de dois fatores'), 'href' => route('security.edit')];
        }

        return ['label' => __('Ver condições'), 'href' => route('higher-education.conditions')];
    }

    /**
     * A versão em vigor da modalidade. Com a Declaração de Responsabilidade do Utilizador nos Termos em vigor, é a
     * DERIVADA (`config/legal_acceptance.php`): as mesmas condições, mas a frase da caixa deixa de voltar a aceitar os
     * Termos, o Acordo e a Política, que se aceitam na caixa única. As aceitações da versão de base continuam a valer.
     */
    public static function version(string $mode): string
    {
        $base = self::baseVersion($mode);

        return $base !== '' && TransversalAcceptance::required() ? $base.config('legal_acceptance.version_suffix') : $base;
    }

    /** A versão escrita na configuração, antes da remissão para a caixa única. */
    public static function baseVersion(string $mode): string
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
            'items' => array_map(function (array $item) use ($until): array {
                if ($until !== null) {
                    return ['title' => $item['title'], 'body' => str_replace(':until', $until, $item['body'])];
                }

                // Sem data, sai o parêntese e o ponto passa para o título.
                $body = str_replace('(prevista até :until). ', '', $item['body']);

                return ['title' => $body === $item['body'] ? $item['title'] : $item['title'].'.', 'body' => $body];
            }, $items),
            'acceptance' => TransversalAcceptance::required()
                ? (string) config("legal_acceptance.higher_education.acceptance.{$mode}", config("higher_education_conditions.{$mode}.acceptance"))
                : (string) config("higher_education_conditions.{$mode}.acceptance"),
        ];
    }

    /**
     * Se esta pessoa, nesta organização, já aceitou a versão em vigor da modalidade aplicável COM os
     * documentos em vigor: mudar os Termos, o Acordo ou a Política volta a pedir a adesão.
     *
     * EXCEÇÃO, DE PROPÓSITO: a versão dos Termos com a Declaração de Responsabilidade do Utilizador não volta a pedir
     * a adesão. Muda as datas dos Termos e da Política, mas o que traz aceita-se uma vez, na caixa única, e uma
     * condição específica não o repete (`LegalDocuments::acceptableDocumentVersions`). Pela mesma razão, a versão de
     * base das condições continua a valer ao lado da derivada; e uma aceitação da derivada, que já não aceita os
     * documentos gerais, não depende das versões deles.
     */
    public static function accepted(Organization $organization, User $user): bool
    {
        return self::currentAcceptance($organization, $user) !== null;
    }

    public static function currentAcceptance(Organization $organization, User $user): ?HigherEducationConditionAcceptance
    {
        $mode = self::mode($organization);

        $current = self::version($mode);
        $base = self::baseVersion($mode);
        $documents = LegalDocuments::acceptableDocumentVersions();

        return app(CurrentOrganization::class)->runFor($organization, fn (): ?HigherEducationConditionAcceptance => HigherEducationConditionAcceptance::query()
            ->where('user_id', $user->getKey())
            ->where('mode', $mode)
            ->where(function ($query) use ($current, $base, $documents): void {
                // A versão de base aceitava também os Termos, o Acordo e a Política: vale com as versões destes.
                $query->where(function ($baseQuery) use ($base, $documents): void {
                    $baseQuery->where('version', $base)->where(function ($match) use ($documents): void {
                        foreach ($documents as $set) {
                            $match->orWhere(fn ($versions) => $versions->where($set));
                        }
                    });
                });

                // A derivada só aceita as condições do superior: os documentos gerais aceitam-se na caixa única
                // (TransversalAcceptance), e uma mudança deles não volta a pedir esta adesão.
                if ($current !== $base) {
                    $query->orWhere('version', $current);
                }
            })
            ->latest('id')
            ->first());
    }
}

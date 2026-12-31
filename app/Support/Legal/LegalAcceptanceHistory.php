<?php

namespace App\Support\Legal;

use App\Models\LegalAcceptance;
use App\Models\User;

/**
 * O histórico das aceitações de uma pessoa, como se mostra em Configurações › Perfil › «Condições aceites» e no
 * backoffice: as versões EFETIVAMENTE aceites, quando e em que contexto. A aceitação do registo anterior a este
 * modelo (`users.terms_version`, só a versão dos Termos e a data) aparece à parte e como era: nunca se lhe atribui
 * uma versão que não foi aceite.
 */
final class LegalAcceptanceHistory
{
    /**
     * @return array{required: bool, current: bool, declaration_version: string|null, registration: array{terms_version: string, accepted_at: string|null}|null, acceptances: list<array<string, mixed>>}
     */
    public static function for(User $user, bool $withDocumentLinks = true): array
    {
        $timezone = (string) config('app.timezone');

        $acceptances = array_values(LegalAcceptance::query()
            ->where('user_id', $user->getKey())
            ->orderByDesc('accepted_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (LegalAcceptance $acceptance): array => [
                'ulid' => $acceptance->ulid,
                'context' => $acceptance->context,
                'context_label' => $acceptance->context === LegalAcceptance::CONTEXT_REGISTRATION ? __('Ao criar a conta') : __('Atualização das condições'),
                'accepted_at' => $acceptance->accepted_at->setTimezone($timezone)->format('d/m/Y H:i'),
                'terms_version' => $acceptance->terms_version,
                'processing_version' => $acceptance->processing_version,
                'privacy_version' => $acceptance->privacy_version,
                'declaration_version' => $acceptance->declaration_version,
                'text_hash' => $acceptance->text_hash,
                'organization' => match ($acceptance->organization_type) {
                    'personal' => __('Conta pessoal'),
                    'institutional' => $acceptance->organization_role === 'owner' ? __('Instituição (titular)') : __('Instituição (membro)'),
                    default => null,
                },
                'documents' => $withDocumentLinks ? [
                    ['key' => 'terms', 'label' => __('Termos de Utilização e Declaração de Responsabilidade'), 'href' => route('settings.legal-acceptances.show', [$acceptance, 'terms'])],
                    ['key' => 'processing', 'label' => __('Acordo de Tratamento de Dados'), 'href' => route('settings.legal-acceptances.show', [$acceptance, 'processing'])],
                    ['key' => 'privacy', 'label' => __('Política de Privacidade'), 'href' => route('settings.legal-acceptances.show', [$acceptance, 'privacy'])],
                    ['key' => 'subprocessors', 'label' => __('Lista de subcontratantes'), 'href' => route('settings.legal-acceptances.show', [$acceptance, 'subprocessors'])],
                ] : [],
            ])
            ->all());

        return [
            'required' => TransversalAcceptance::required(),
            'current' => TransversalAcceptance::isCurrent($user),
            'declaration_version' => LegalDocuments::declarationVersion(),
            // A do registo anterior a este modelo; com uma aceitação do registo na lista, já lá está.
            'registration' => $user->terms_version === null || in_array(LegalAcceptance::CONTEXT_REGISTRATION, array_column($acceptances, 'context'), true) ? null : [
                'terms_version' => $user->terms_version,
                'accepted_at' => $user->terms_accepted_at?->setTimezone($timezone)->format('d/m/Y H:i'),
            ],
            'acceptances' => $acceptances,
        ];
    }

    /**
     * O resumo para o cartão do Perfil: só existe com a declaração em vigor ou com aceitações registadas (sem isso, as
     * props do Perfil ficam como eram).
     *
     * @return array{current: bool, last_accepted_at: string|null, href: string}|null
     */
    public static function summary(User $user): ?array
    {
        $last = LegalAcceptance::query()->where('user_id', $user->getKey())->latest('accepted_at')->latest('id')->first();

        if (! TransversalAcceptance::required() && $last === null) {
            return null;
        }

        return [
            'current' => TransversalAcceptance::isCurrent($user),
            'last_accepted_at' => $last?->accepted_at->setTimezone((string) config('app.timezone'))->format('d/m/Y'),
            'href' => route('settings.legal-acceptances.index'),
        ];
    }
}

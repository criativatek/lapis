<?php

namespace App\Support\ExperimentalAreas;

use App\Models\ExperimentalAreaConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;

/**
 * As condições específicas de uma área experimental (`config/experimental_area_conditions.php`):
 * o texto, a versão e se alguém já aceitou a versão em vigor.
 *
 * Diferente do Ensino Superior, de propósito: a validade de uma aceitação depende SÓ da versão
 * destas condições. Uma mudança dos Termos, da Política ou do Acordo não volta a pedir a adesão — as
 * versões dos documentos gerais gravam-se como prova, não como condição.
 *
 * As condições só existem com a área ligada (`request` ou `self_service`): com `off` não há página
 * pública nem aceitação.
 */
final class ExperimentalAreaConditions
{
    /**
     * Se as condições desta área estão publicadas agora: só com a área aberta (modo ligado E uma data
     * de fim no futuro) e com texto configurado. Sem data, ou depois do fim, não há página: não se
     * convida a aderir a uma experimentação que não aceita adesões.
     */
    public static function published(ExperimentalArea $area): bool
    {
        return $area->isOpen((string) config('app.timezone')) && self::version($area) !== '';
    }

    public static function version(ExperimentalArea $area): string
    {
        return (string) config("experimental_area_conditions.{$area->key()}.version");
    }

    /**
     * O fim da experimentação para mostrar, «31/12/2027», no fuso dado; sem data configurada, nada.
     */
    public static function until(ExperimentalArea $area, string $timezone): ?string
    {
        return $area->endsAt($timezone)?->setTimezone($timezone)->format('d/m/Y');
    }

    /**
     * O resumo para o ecrã do pedido, com o fim da experimentação no lugar de `:until` (sem data,
     * sai o parêntese e o ponto passa para o título).
     *
     * @return array{version: string, items: list<array{title: string, body: string}>, acceptance: string}
     */
    public static function summary(ExperimentalArea $area, ?string $until): array
    {
        /** @var list<array{title: string, body: string}> $items */
        $items = (array) config("experimental_area_conditions.{$area->key()}.items");

        return [
            'version' => self::version($area),
            'items' => array_map(function (array $item) use ($until): array {
                $body = self::fill($item['body'], $until);

                return ['title' => $body === $item['body'] || $until !== null ? $item['title'] : $item['title'].'.', 'body' => $body];
            }, $items),
            'acceptance' => (string) config("experimental_area_conditions.{$area->key()}.acceptance"),
        ];
    }

    /**
     * O documento público, no formato das páginas legais (`legal/Document`). Só com a área ligada.
     *
     * @return array{title: string, effective_from: string|null, intro: string, related: list<array{label: string, href: string}>, sections: list<array{heading: string, body: list<string>}>, upcoming: null, preview: false, version: string}|null
     */
    public static function document(ExperimentalArea $area): ?array
    {
        if (! self::published($area)) {
            return null;
        }

        $timezone = (string) config('app.timezone');
        $until = self::until($area, $timezone);
        $key = $area->key();

        /** @var list<array{heading: string, body: list<string>}> $sections */
        $sections = (array) config("experimental_area_conditions.{$key}.sections");

        return [
            'title' => (string) config("experimental_area_conditions.{$key}.title"),
            'effective_from' => self::conditionsFrom($area),
            'intro' => (string) config("experimental_area_conditions.{$key}.intro"),
            'related' => [
                ['label' => 'Termos de Utilização', 'href' => '/termos'],
                ['label' => 'Política de Privacidade', 'href' => '/privacidade'],
                ['label' => 'Acordo de Tratamento de Dados', 'href' => '/tratamento-de-dados'],
            ],
            'sections' => array_map(fn (array $section): array => [
                'heading' => $section['heading'],
                'body' => array_map(fn (string $paragraph): string => self::fill($paragraph, $until), $section['body']),
            ], $sections),
            'upcoming' => null,
            'preview' => false,
            'version' => self::version($area),
        ];
    }

    /** A data configurada de vigência das condições (AAAA-MM-DD), se for uma data válida. */
    private static function conditionsFrom(ExperimentalArea $area): ?string
    {
        $value = config("lapis.experimental_areas.{$area->key()}.conditions_from");

        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value)?->toDateString();
    }

    private static function fill(string $text, ?string $until): string
    {
        return $until === null
            ? str_replace([' (até :until)', '(até :until). '], ['', ''], $text)
            : str_replace(':until', $until, $text);
    }

    /**
     * Se uma aceitação (pelo id) é da versão em vigor E da data de fim em vigor: o que foi aceite é o
     * que agora se aplicaria.
     */
    public static function isCurrent(?int $acceptanceId, ExperimentalArea $area, string $timezone): bool
    {
        if ($acceptanceId === null) {
            return false;
        }

        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->find($acceptanceId);

        return $acceptance !== null
            && $acceptance->module_key === $area->key()
            && $acceptance->version === self::version($area)
            && $acceptance->conditions_until === $area->endsAt($timezone)?->setTimezone($timezone)->toDateString();
    }

    /** A aceitação da versão em vigor, desta pessoa, nesta organização, para esta área. */
    public static function currentAcceptance(Organization $organization, User $user, ExperimentalArea $area): ?ExperimentalAreaConditionAcceptance
    {
        return app(CurrentOrganization::class)->runFor($organization, fn (): ?ExperimentalAreaConditionAcceptance => ExperimentalAreaConditionAcceptance::query()
            ->where('user_id', $user->getKey())
            ->where('module_key', $area->key())
            ->where('version', self::version($area))
            ->latest('id')
            ->first());
    }
}

<?php

namespace App\Support\ExperimentalAreas;

use App\Models\ExperimentalAreaConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;

/**
 * As condições específicas de uma área experimental (`config/experimental_area_conditions.php`):
 * o texto, a versão e se alguém já aceitou o texto em vigor.
 *
 * Diferente do Ensino Superior, de propósito: a validade de uma aceitação depende SÓ do texto destas
 * condições (a versão e a data de fim que nele se escreve). Uma mudança dos Termos, da Política ou do
 * Acordo não volta a pedir a adesão — as versões dos documentos gerais gravam-se como prova, não como
 * condição.
 *
 * A página pública só existe com a área aberta. Quem aceitou continua a poder ler o texto que aceitou
 * depois do fim (ou com a área desligada): é a cópia guardada com a aceitação.
 */
final class ExperimentalAreaConditions
{
    /**
     * Se as condições desta área estão publicadas agora: só com a área aberta (modo ligado E uma data
     * de fim no futuro) e com texto configurado. Sem data, ou depois do fim, não se convida a aderir.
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
     * O texto completo tal como se mostra agora, no fuso dado: o fim da experimentação no lugar de
     * `:until` (sem data, sai o parêntese e o ponto passa para o título). É isto que se guarda com
     * cada aceitação, e o seu sha256 é a prova do que se aceitou.
     *
     * A declaração de responsabilidade (`responsibility_declaration`), quando a área a tem, vai à
     * parte (`declaration`): o ecrã mostra-a num bloco próprio junto à caixa, e entra no hash.
     *
     * @return array{version: string, title: string, intro: string, items: list<array{title: string, body: string}>, declaration?: array{title: string, body: string}, acceptance: string, sections: list<array{heading: string, body: list<string>}>}
     */
    public static function text(ExperimentalArea $area, string $timezone): array
    {
        $key = $area->key();
        $until = self::until($area, $timezone);

        /** @var list<array{title: string, body: string}> $items */
        $items = (array) config("experimental_area_conditions.{$key}.items");

        /** @var list<array{heading: string, body: list<string>}> $sections */
        $sections = (array) config("experimental_area_conditions.{$key}.sections");

        $head = [
            'version' => self::version($area),
            'title' => (string) config("experimental_area_conditions.{$key}.title"),
            'intro' => (string) config("experimental_area_conditions.{$key}.intro"),
            'items' => array_map(function (array $item) use ($until): array {
                $body = self::fill($item['body'], $until);

                return ['title' => $body === $item['body'] || $until !== null ? $item['title'] : $item['title'].'.', 'body' => $body];
            }, $items),
        ];
        $tail = [
            'acceptance' => (string) config("experimental_area_conditions.{$key}.acceptance"),
            'sections' => array_map(fn (array $section): array => [
                'heading' => $section['heading'],
                'body' => array_map(fn (string $paragraph): string => self::fill($paragraph, $until), $section['body']),
            ], $sections),
        ];
        $declaration = (string) config("experimental_area_conditions.{$key}.responsibility_declaration");

        // A declaração, quando existe, entre o resumo e a caixa — a mesma ordem do ecrã.
        return $declaration === ''
            ? $head + $tail
            : $head + ['declaration' => ['title' => 'Declaração de responsabilidade', 'body' => $declaration]] + $tail;
    }

    /**
     * @param  array<string, mixed>  $text
     */
    public static function hash(array $text): string
    {
        return hash('sha256', self::encode($text));
    }

    /**
     * A forma guardada do texto: o JSON exato cujo sha256 é o hash.
     *
     * @param  array<string, mixed>  $text
     */
    public static function encode(array $text): string
    {
        return json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * O resumo para o ecrã do pedido.
     *
     * @return array{version: string, items: list<array{title: string, body: string}>, declaration: array{title: string, body: string}|null, acceptance: string}
     */
    public static function summary(ExperimentalArea $area, string $timezone): array
    {
        $text = self::text($area, $timezone);

        return ['version' => $text['version'], 'items' => $text['items'], 'declaration' => $text['declaration'] ?? null, 'acceptance' => $text['acceptance']];
    }

    /**
     * O documento público, no formato das páginas legais (`legal/Document`).
     *
     * - Com a área aberta: o texto em vigor.
     * - Fechada (desligada, sem data ou depois do fim): só para quem aceitou, o texto que aceitou (a
     *   última aceitação), sem convite a pedir. Para os outros, nada.
     *
     * @return array{title: string, effective_from: string|null, intro: string, related: list<array{label: string, href: string}>, sections: list<array{heading: string, body: list<string>}>, upcoming: null, preview: false, version: string, accepted_copy: bool, experimental_area: true}|null
     */
    public static function document(ExperimentalArea $area, ?User $reader = null): ?array
    {
        if (self::published($area)) {
            return self::asDocument(self::text($area, (string) config('app.timezone')), self::conditionsFrom($area), false);
        }

        $accepted = $reader === null ? null : ExperimentalAreaConditionAcceptance::query()
            ->withoutGlobalScope('organization')
            ->where('user_id', $reader->getKey())
            ->where('module_key', $area->key())
            ->latest('id')
            ->first();

        if ($accepted === null) {
            return null;
        }

        $text = $accepted->acceptedText();
        $state = $area->hasEnded((string) config('app.timezone'))
            ? 'A experimentação terminou'
            : 'Os pedidos de acesso estão fechados';

        // Na cópia aceite, a data é a da aceitação («Aceite em…»), não a de uma vigência.
        return self::asDocument($text, $accepted->accepted_at->setTimezone((string) config('app.timezone'))->toDateString(), true, $state);
    }

    /**
     * @param  array{version: string, title: string, intro: string, items: list<array{title: string, body: string}>, declaration?: array{title: string, body: string}, acceptance: string, sections: list<array{heading: string, body: list<string>}>}  $text
     * @return array{title: string, effective_from: string|null, intro: string, related: list<array{label: string, href: string}>, sections: list<array{heading: string, body: list<string>}>, upcoming: null, preview: false, version: string, accepted_copy: bool, experimental_area: true}
     */
    private static function asDocument(array $text, ?string $effectiveFrom, bool $acceptedCopy, string $state = ''): array
    {
        return [
            'title' => $text['title'],
            'effective_from' => $effectiveFrom,
            'intro' => $acceptedCopy
                ? "É o texto que aceitou. {$state}; o que aqui se diz continua a aplicar-se a quem aderiu. ".$text['intro']
                : $text['intro'],
            'related' => [
                ['label' => 'Termos de Utilização', 'href' => '/termos'],
                ['label' => 'Política de Privacidade', 'href' => '/privacidade'],
                ['label' => 'Acordo de Tratamento de Dados', 'href' => '/tratamento-de-dados'],
            ],
            'sections' => $text['sections'],
            'upcoming' => null,
            'preview' => false,
            'version' => $text['version'],
            'accepted_copy' => $acceptedCopy,
            // As datas da área escrevem-se em DD/MM/AAAA, também na página das condições.
            'experimental_area' => true,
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
     * Se uma aceitação (pelo id) é DESTA organização e do texto em vigor (versão, data de fim e o
     * próprio texto): o que foi aceite é o que agora se aplicaria. É a porta que decide se um pedido
     * pode ser aprovado.
     */
    public static function isCurrent(Organization $organization, ?int $acceptanceId, ExperimentalArea $area): bool
    {
        if ($acceptanceId === null) {
            return false;
        }

        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->find($acceptanceId);
        $timezone = $organization->timezone;

        return $acceptance !== null
            && $acceptance->organization_id === $organization->getKey()
            && $acceptance->module_key === $area->key()
            && $acceptance->version === self::version($area)
            && $acceptance->conditions_until === $area->endsAt($timezone)?->setTimezone($timezone)->toDateString()
            && $acceptance->text_hash === self::hash(self::text($area, $timezone));
    }

    /** Se esta pessoa aceitou alguma vez as condições desta área (em qualquer versão), nesta organização. */
    public static function everAccepted(Organization $organization, User $user, ExperimentalArea $area): bool
    {
        return ExperimentalAreaConditionAcceptance::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $user->getKey())
            ->where('module_key', $area->key())
            ->exists();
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

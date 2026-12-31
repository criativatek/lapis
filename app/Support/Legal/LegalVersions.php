<?php

namespace App\Support\Legal;

use App\Support\Commercial\FounderStanding;
use Carbon\CarbonImmutable;

/**
 * AS VERSÕES DOS DOCUMENTOS LEGAIS, POR DATA (`/privacidade?versao=AAAA-MM-DD`, e o mesmo nos Termos, no Acordo e na
 * lista de subcontratantes).
 *
 * Cada versão é a que o código mostra no início do dia em que entra em vigor (`PrivacyVersion::asOf`): não há uma cópia
 * guardada à parte que possa deixar de concordar com o texto publicado. Assim se lê, antes da data, uma versão já
 * definida que ainda não entrou em vigor — também as que não têm anúncio prévio —, e, depois de uma versão nova, a que
 * vigorou antes dela.
 *
 * As datas candidatas são as datas configuradas em `lapis.legal` (e a da renovação dos Membros Fundadores, que muda os
 * Termos): uma versão só começa numa delas. Uma data recusada pelas guardas de `PrivacyVersion` não cria versão nenhuma,
 * porque a versão se lê no próprio código que a recusa.
 */
final class LegalVersions
{
    /**
     * O primeiro dia cujas versões se oferecem por data. O texto em vigor desde este dia confere byte a byte em cada
     * publicação, e por isso o código reproduz fielmente o que se publicou; antes dele, o texto de uma versão já em vigor
     * pode ter sido revisto no próprio sítio, e reconstruí-lo pelo código atual podia mostrar o que nunca vigorou.
     */
    public const FIRST_DATE = '2026-12-31';

    /** Os documentos com versões por data, e onde se leem. */
    public const PATHS = [
        'terms' => '/termos',
        'privacy' => '/privacidade',
        'processing' => '/tratamento-de-dados',
        'subprocessors' => '/subcontratantes',
    ];

    /**
     * As datas das versões de um documento que vigoraram a partir de FIRST_DATE, a em vigor e as já definidas para o
     * futuro, por ordem.
     *
     * @param  key-of<self::PATHS>  $document
     * @return list<string>
     */
    public static function dates(string $document): array
    {
        $today = CarbonImmutable::now((string) config('app.timezone'))->toDateString();
        $dates = [self::effectiveFrom($document)];

        foreach (self::candidates($today) as $candidate) {
            $at = PrivacyVersion::dayStart($candidate);

            if ($at !== null) {
                $dates[] = PrivacyVersion::asOf($at, fn (): string => self::effectiveFrom($document));
            }
        }

        $dates = array_values(array_unique(array_filter($dates, fn (string $date): bool => PrivacyVersion::dayStart($date) !== null)));
        sort($dates);

        return $dates;
    }

    /**
     * Uma versão que não é a em vigor, lida por data: a anterior, com o último dia em que vigorou, ou a que vem, marcada
     * como pré-visualização. Nulo para a versão em vigor (a página normal) e para uma data que não é de nenhuma versão.
     *
     * @param  key-of<self::PATHS>  $document
     * @return array<string, mixed>|null
     */
    public static function document(string $document, string $date): ?array
    {
        $dates = self::dates($document);
        $current = self::effectiveFrom($document);
        $at = PrivacyVersion::dayStart($date);

        if ($at === null || $date === $current || ! in_array($date, $dates, true)) {
            return null;
        }

        $built = PrivacyVersion::asOf($at, fn (): array => self::build($document));
        $next = current(array_filter($dates, fn (string $other): bool => $other > $date));

        return [
            ...$built,
            'effective_from' => $date,
            // A página de uma versão por data não anuncia outra: a lista das versões está ao lado.
            'upcoming' => null,
            'preview' => $date > $current,
            'superseded' => $date < $current && is_string($next)
                ? ['until' => (string) PrivacyVersion::dayStart($next)?->subDay()->toDateString()]
                : null,
        ];
    }

    /**
     * As ligações para as versões de um documento, para a página o dizer ao lado do texto. Vazia com uma só versão.
     *
     * @param  key-of<self::PATHS>  $document
     * @return list<array{effective_from: string, href: string, kind: 'previous'|'current'|'next', viewing: bool}>
     */
    public static function links(string $document, ?string $viewing): array
    {
        $dates = self::dates($document);

        if (count($dates) < 2) {
            return [];
        }

        $current = self::effectiveFrom($document);
        $path = self::PATHS[$document];

        return array_map(fn (string $date): array => [
            'effective_from' => $date,
            'href' => $date === $current ? $path : $path.'?versao='.$date,
            'kind' => $date === $current ? 'current' : ($date < $current ? 'previous' : 'next'),
            'viewing' => $date === $viewing,
        ], $dates);
    }

    /**
     * A data da versão de um documento no instante em que se lê (o relógio, ou `PrivacyVersion::asOf`).
     *
     * @param  key-of<self::PATHS>  $document
     */
    private static function effectiveFrom(string $document): string
    {
        return match ($document) {
            'terms' => LegalDocuments::termsEffectiveFrom(),
            'processing' => LegalDocuments::processingEffectiveFrom(),
            // A lista de subcontratantes tem a data da Política (LegalDocuments::subprocessors).
            'privacy', 'subprocessors' => PrivacyVersion::effectiveDate(),
        };
    }

    /**
     * @param  key-of<self::PATHS>  $document
     * @return array<string, mixed>
     */
    private static function build(string $document): array
    {
        return match ($document) {
            'terms' => LegalDocuments::terms(),
            'privacy' => LegalDocuments::privacy(),
            'processing' => LegalDocuments::processing(),
            'subprocessors' => LegalDocuments::subprocessors(),
        };
    }

    /**
     * Os dias em que uma versão pode começar, de FIRST_DATE em diante: FIRST_DATE (a versão que nesse dia vigorava),
     * cada data configurada e o dia da renovação dos Membros Fundadores.
     *
     * @return list<string>
     */
    private static function candidates(string $today): array
    {
        $candidates = $today >= self::FIRST_DATE ? [self::FIRST_DATE] : [];
        $legal = config('lapis.legal');

        foreach (is_array($legal) ? $legal : [] as $value) {
            if (is_string($value) && $value >= self::FIRST_DATE && PrivacyVersion::dayStart($value) !== null) {
                $candidates[] = $value;
            }
        }

        $founder = FounderStanding::legacyUntil()?->setTimezone((string) config('app.timezone'))->toDateString();

        if ($founder !== null && $founder >= self::FIRST_DATE) {
            $candidates[] = $founder;
        }

        return array_values(array_unique($candidates));
    }
}

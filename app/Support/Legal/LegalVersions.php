<?php

namespace App\Support\Legal;

use App\Support\Commercial\FounderStanding;
use Carbon\CarbonImmutable;

/**
 * AS VERSÕES DOS DOCUMENTOS LEGAIS, POR DATA (`/privacidade?versao=AAAA-MM-DD`, e o mesmo nos Termos, no Acordo e na
 * lista de subcontratantes).
 *
 * UMA VERSÃO RECONSTRÓI-SE, NÃO SE GUARDA. É o que o código atual, com a configuração atual, mostra no FIM do dia em que
 * a versão vigorava (`PrivacyVersion::asOf`): no fim, e não no início, para incluir uma versão que começou a meio do
 * dia (o corte dos Membros Fundadores tem hora). Assim se lê, antes da data, uma versão já definida que ainda não entrou
 * em vigor — também as que não têm anúncio prévio, e também antes do anúncio, se o tiverem —, e, depois de uma versão
 * nova, a que vigorou antes dela.
 *
 * O QUE ESTÁ GARANTIDO, E O QUE NÃO ESTÁ. A reconstrução é fiel enquanto o texto de uma versão já publicada não mudar:
 * - no código, o `LegalVersionsByDateTest` fixa o sha256 de cada versão publicada, com as datas de produção, e falha se
 *   uma edição mudar uma delas (a regra: um texto em vigor só muda com uma data nova, `docs/legal.md`);
 * - NA CONFIGURAÇÃO DE PRODUÇÃO NADA O GARANTE: mudar um prazo (`retention.*`), um contacto, os valores dos Membros
 *   Fundadores (`billing.founder.*`) ou retirar uma data do `.env` muda ou faz desaparecer uma versão passada, sem aviso.
 *   Estes valores não se mudam com uma versão já publicada que os cite, e uma data legal não se retira depois de chegar.
 * Não é prova do que alguém aceitou: essa está nas aceitações (`legal_acceptance_texts`, com o hash do texto visto).
 *
 * As datas candidatas são as configuradas em `lapis.legal`, a do corte dos Membros Fundadores e a da ativação das
 * métricas de utilização: uma versão só começa num desses dias. Uma data recusada pelas guardas de `PrivacyVersion` não
 * cria versão, porque a versão se lê no código que a recusa. Nada anterior a `floor()` se reconstrói.
 */
final class LegalVersions
{
    /**
     * O primeiro dia cujas versões se oferecem por data. O texto em vigor desde este dia confere byte a byte em cada
     * publicação e está fixado no teste; antes dele, uma versão já em vigor pode ter sido revista no próprio sítio, e
     * reconstruí-la pelo código atual podia mostrar o que nunca vigorou.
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
     * A data escrita à mão de cada documento: a base do texto, que não depende do relógio. Subi-la é rever o texto no
     * próprio sítio, e daí para trás nada se pode reconstruir (`floor`).
     */
    private const WRITTEN = [
        'terms' => 'lapis.legal.terms_effective_from',
        'privacy' => 'lapis.legal.privacy_effective_from',
        'processing' => 'lapis.legal.processing_effective_from',
        'subprocessors' => 'lapis.legal.privacy_effective_from',
    ];

    /**
     * As datas das versões de um documento que vigoraram a partir de `floor()`, a em vigor e as já definidas para o
     * futuro, por ordem.
     *
     * @param  key-of<self::PATHS>  $document
     * @return list<string>
     */
    public static function dates(string $document): array
    {
        $dates = [self::effectiveFrom($document)];

        foreach (self::candidates(self::floor($document)) as $candidate) {
            $dates[] = PrivacyVersion::asOf(self::endOf($candidate), fn (): string => self::effectiveFrom($document));
        }

        $dates = array_values(array_unique(array_filter($dates, fn (string $date): bool => PrivacyVersion::dayStart($date) !== null)));
        sort($dates);

        return $dates;
    }

    /**
     * Uma versão que não é a em vigor, lida por data: a anterior, com o último dia em que vigorou, ou a que vem, marcada
     * como pré-visualização. As ligações «Ver também» para os outros documentos levam à versão deles nesse dia. Nulo
     * para a versão em vigor (a página normal), para uma data que não é de nenhuma versão e se a reconstrução não der
     * uma versão com essa data.
     *
     * @param  key-of<self::PATHS>  $document
     * @return array<string, mixed>|null
     */
    public static function document(string $document, string $date): ?array
    {
        $current = self::effectiveFrom($document);
        $dates = self::dates($document);

        if (PrivacyVersion::dayStart($date) === null || $date === $current || ! in_array($date, $dates, true)) {
            return null;
        }

        $at = self::endOf(max($date, self::floor($document)));
        [$built, $relatedDates] = PrivacyVersion::asOf($at, fn (): array => [
            self::build($document),
            array_map(fn (string $key): string => self::effectiveFrom($key), array_flip(self::PATHS)),
        ]);

        // Uma versão lê-se pela sua data: se a reconstrução der outra, não é esta versão, e não se mostra com esta data.
        if (($built['effective_from'] ?? null) !== $date) {
            return null;
        }

        $next = current(array_filter($dates, fn (string $other): bool => $other > $date));

        return [
            ...$built,
            'related' => self::relatedAsOf($built['related'] ?? [], $relatedDates),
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

        return array_map(fn (string $date): array => [
            'effective_from' => $date,
            'href' => self::href($document, $date, $current),
            'kind' => $date === $current ? 'current' : ($date < $current ? 'previous' : 'next'),
            'viewing' => $date === $viewing,
        ], $dates);
    }

    /**
     * O primeiro dia que se reconstrói para um documento: FIRST_DATE ou, se for posterior, a data escrita à mão do
     * documento (um texto revisto no próprio sítio não deixa reconstruir o que vinha antes, e por isso não se mostra).
     *
     * @param  key-of<self::PATHS>  $document
     */
    public static function floor(string $document): string
    {
        $written = config(self::WRITTEN[$document]);

        return is_string($written) && PrivacyVersion::dayStart($written) !== null && $written > self::FIRST_DATE
            ? $written
            : self::FIRST_DATE;
    }

    /** @param  key-of<self::PATHS>  $document */
    private static function href(string $document, string $date, string $current): string
    {
        return $date === $current ? self::PATHS[$document] : self::PATHS[$document].'?versao='.$date;
    }

    /**
     * «Ver também» de uma versão por data: os outros documentos com versões abrem na versão desse dia, quando ela se lê
     * por data; os restantes ficam como estão.
     *
     * @param  array<string, string>  $relatedDates  a data da versão de cada documento nesse dia, pelo caminho
     */
    private static function relatedAsOf(mixed $related, array $relatedDates): mixed
    {
        if (! is_array($related)) {
            return $related;
        }

        return array_map(function (mixed $item) use ($relatedDates): mixed {
            if (! is_array($item) || ! is_string($item['href'] ?? null) || ! isset($relatedDates[$item['href']])) {
                return $item;
            }

            $key = array_search($item['href'], self::PATHS, true);
            $date = $relatedDates[$item['href']];

            if (! is_string($key) || ! in_array($date, self::dates($key), true)) {
                return $item;
            }

            return [...$item, 'href' => self::href($key, $date, self::effectiveFrom($key))];
        }, $related);
    }

    /** O último instante de um dia (AAAA-MM-DD) em Lisboa. */
    private static function endOf(string $date): CarbonImmutable
    {
        return (PrivacyVersion::dayStart($date) ?? CarbonImmutable::now((string) config('app.timezone')))->endOfDay();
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
     * Os dias em que uma versão pode começar, de `$floor` em diante: `$floor` (a versão que nesse dia vigorava, se já
     * chegou), cada data configurada, o dia do corte dos Membros Fundadores e o da ativação das métricas.
     *
     * @return list<string>
     */
    private static function candidates(string $floor): array
    {
        $today = CarbonImmutable::now((string) config('app.timezone'))->toDateString();
        $candidates = $today >= $floor ? [$floor] : [];
        $legal = config('lapis.legal');

        foreach (is_array($legal) ? $legal : [] as $value) {
            if (is_string($value) && $value >= $floor && PrivacyVersion::dayStart($value) !== null) {
                $candidates[] = $value;
            }
        }

        foreach ([FounderStanding::legacyUntil(), PrivacyVersion::usageMetricsActivation()] as $instant) {
            $day = $instant?->setTimezone((string) config('app.timezone'))->toDateString();

            if ($day !== null && $day >= $floor) {
                $candidates[] = $day;
            }
        }

        return array_values(array_unique($candidates));
    }
}

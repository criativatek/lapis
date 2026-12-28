<?php

namespace App\Support\Seo;

use App\Support\Commercial\CommercialOffer;

/**
 * Everything a search engine or a social scraper reads about the public
 * landing page, in one place.
 *
 * IT IS HERE AND NOT IN THE BLADE because the same strings are needed three
 * or four times each — `<title>`, `og:title`, `twitter:title`; description,
 * `og:description`, `twitter:description`, and again inside the JSON-LD. Four
 * literals that must agree is four chances for them to stop agreeing, and the
 * one that drifts is invisible: nothing renders wrong, the page just starts
 * telling Google something different from what it tells LinkedIn.
 *
 * IT IS ALSO WHY THIS IS TESTABLE. `LandingSeoTest` asserts the title fits in
 * a result page, the description fits in a snippet, and every price in the
 * structured data is one of the approved figures — none of which can be
 * checked against a string typed inside a template.
 *
 * EVERYTHING A ROBOT MUST READ IS RENDERED BY THE BLADE, from here — even
 * though Inertia SSR is on (config/inertia.php). SSR renders the page body;
 * the head stays in the blade so that it never depends on the SSR process
 * being up (when it is down, the page still ships with its title, canonical,
 * Open Graph and JSON-LD) and so that one source feeds every copy of each
 * string. That is also why the structured data below carries a real
 * `featureList`: a substantial, machine-readable description of the product
 * that is in the HTML source whatever happens to the JavaScript.
 */
class LandingSeo
{
    /**
     * Brand first (this is a branded product), then the main line of the H1,
     * well inside what a result page renders before it truncates. Since
     * 0.302.0 the H1 is «Plataforma de apoio aos professores na organização e
     * gestão do trabalho letivo»; the title keeps its first half and the
     * description carries the second, so neither is cut mid-phrase.
     */
    public const TITLE = 'Lapispro — Plataforma de apoio aos professores';

    /**
     * Says what the product IS in the first words, because a snippet that
     * opens with a slogan wastes the only line most people read. It repeats the
     * H1 whole and then names the areas. No «IA» here since 0.302.0: the
     * opening of the home page leaves it out by decision, and the sections
     * that explain it (the home page's own IA section, /funcionalidades,
     * /seguranca) still say it.
     */
    public const DESCRIPTION = 'Plataforma de apoio aos professores na organização e gestão do trabalho letivo: avaliação dos alunos, aulas, acompanhamento e Educação Especial e Inclusão.';

    /** Shorter, because a social card truncates harder than a result page. */
    public const SOCIAL_TITLE = 'Lapispro — Plataforma de apoio aos professores';

    public const SOCIAL_DESCRIPTION = 'Organização e gestão do trabalho letivo: avaliação dos alunos, aulas e sumários, acompanhamento pedagógico, Educação Especial e Inclusão e colaboração entre colegas.';

    /**
     * The one address this site declares as its own.
     *
     * `url('/')` WOULD NOT DO. In an HTTP request Laravel roots its urls at
     * `$request->root()`, not at APP_URL — so an installation reachable on two
     * domains answers with a different canonical on each, and both declare
     * themselves the original. Proved live on this very deployment: the same
     * server returned `https://lapispro.com` on one host and
     * `https://lapis.criativatek.com` on the other, with APP_URL set to the
     * second the whole time.
     *
     * So the canonical comes from `lapis.public_url`, which is a decision and
     * not an accident of routing. Unset, it falls back to the request — right
     * for a local install and for any site served on exactly one domain.
     *
     * The trailing slash is trimmed because every consumer here appends its
     * own, and a trailing slash makes a different url to a crawler.
     */
    /**
     * The social-share image: the hero as rendered, 1200×630, regenerated from
     * the real page whenever the hero changes (see the note in docs/seo.md).
     * Absolute, because scrapers do not resolve relative URLs.
     *
     * STAMPED WITH THE RELEASE. The file name never changes, and Cloudflare
     * caches it for ten years — a regenerated image would reach nobody. The
     * query string is the only part of the url a deploy can move.
     */
    public static function ogImage(): string
    {
        return self::canonical().'/images/landing/og.jpg?v='.config('app.version');
    }

    public static function canonical(): string
    {
        $configured = config('lapis.public_url');

        return is_string($configured) && $configured !== ''
            ? rtrim($configured, '/')
            : url('/');
    }

    /**
     * What the application actually does, in the words a teacher would search
     * for. Every line maps to a capability that exists in the module
     * catalogue (`EntitlementsSeeder`) — this list is read by machines, and a
     * feature named here that the product does not have is the same lie as
     * one written on the page.
     *
     * It deliberately spans all three plans: it describes the APPLICATION.
     * Which plan carries what is the comparison table's job, on the page.
     *
     * @return list<string>
     */
    public static function featureList(): array
    {
        return [
            'Gestão de turmas e de alunos',
            'Perfis e critérios de avaliação com ponderações',
            'Instrumentos de avaliação e classificações',
            'Cálculo de classificações explicável',
            'Acompanhamento do progresso dos alunos',
            'Autoavaliação de alunos',
            'Estratégias e medidas pedagógicas',
            'Relatórios de avaliação',
            'Horário do professor',
            'Aulas e sumários',
            'Planeamento e sequências de aulas',
            'Agenda do ano letivo',
            'Análise da Avaliação: comparação de períodos e momentos, tendências e documento da análise',
            'IA pedagógica de apoio à decisão do professor'
                .self::aiAvailabilitySuffix(),
            'Gestão pedagógica para escolas e agrupamentos',
            'Educação Especial e Inclusão (em fase experimental): acompanhamento, medidas, objetivos e apoios',
            'Colaboração entre professores',
            'Importação de grelhas do Intuitivo e preenchimento de grelhas do INOVAR',
        ];
    }

    private static function aiAvailabilitySuffix(): string
    {
        $offer = app(CommercialOffer::class);

        return match (true) {
            $offer->aiAvailable() => '',
            $offer->anyPedagogicalAi() => ' (disponível em parte)',
            default => ' (temporariamente indisponível)',
        };
    }

    /**
     * The two offers that carry a figure.
     *
     * INSTITUCIONAL IS ABSENT ON PURPOSE — its price is «sob consulta», and an
     * `Offer` with no price is not an offer. So is the Fundador condition:
     * it is a launch price that ends on a date or on a seat count,
     * whichever comes first, and a promotional figure left in a search index
     * outlives the promotion. Both are on the page, where the conditions are
     * next to them.
     *
     * `priceValidUntil` on the free plan is the end of the school year it is
     * free for — «gratuito no ano letivo 2026/27» is a statement with an
     * expiry, and encoding it without one would be encoding a different claim.
     *
     * @return list<array<string, mixed>>
     */
    public static function offers(): array
    {
        return [
            [
                '@type' => 'Offer',
                'name' => 'Base',
                'price' => '0',
                'priceCurrency' => 'EUR',
                'priceValidUntil' => '2027-08-31',
                'description' => 'Gratuito no ano letivo 2026/27.',
                'url' => PublicPages::url('/planos'),
            ],
            [
                '@type' => 'Offer',
                'name' => 'Pro',
                'price' => number_format(CommercialOffer::regularCents() / 100, 2, '.', ''),
                'priceCurrency' => 'EUR',
                'description' => 'Subscrição anual. Não existe pagamento mensal.',
                'url' => PublicPages::url('/planos'),
            ],
        ];
    }

    /**
     * NO RATING, NO REVIEW COUNT, NO USER COUNT. Nobody has collected one, and
     * `aggregateRating` is the single easiest property to invent and the one
     * that gets a site a manual action when it is invented.
     *
     * @return array<string, mixed>
     */
    public static function structuredData(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'SoftwareApplication',
            'name' => 'Lapispro',
            'applicationCategory' => 'EducationalApplication',
            'applicationSubCategory' => 'Software de avaliação para professores',
            'operatingSystem' => 'Web',
            'softwareVersion' => (string) config('app.version'),
            'inLanguage' => 'pt-PT',
            'url' => self::canonical(),
            'image' => self::ogImage(),
            'description' => self::DESCRIPTION,
            'featureList' => self::featureList(),
            'audience' => [
                '@type' => 'EducationalAudience',
                'educationalRole' => 'teacher',
            ],
            'offers' => self::offers(),
        ];
    }
}

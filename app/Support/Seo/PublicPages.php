<?php

namespace App\Support\Seo;

use App\Support\Commercial\CommercialOffer;
use App\Support\Legal\LegalDocuments;

/**
 * Every public, indexable page of the marketing site, in one list.
 *
 * The blade head, the sitemap, robots.txt, the theme lock and the routes all
 * used to know about «the landing and the three legal pages» separately, and
 * each new page would have had to be added in five places. Now a page exists
 * when it is here: its path, the Inertia component that renders it, and the
 * two strings a search result shows.
 *
 * TITLES ARE ≤ 60 CHARACTERS AND DESCRIPTIONS ≤ 160, asserted by
 * MarketingPagesTest — the limits a result page renders before truncating.
 * The landing page's own strings stay in LandingSeo (they carry the JSON-LD
 * and older tests); this table points at them rather than repeating them.
 *
 * @phpstan-type PublicPage array{path: string, component: string, title: string, description: string, changefreq: string, priority: string, slug?: string}
 */
class PublicPages
{
    public const FEATURE_SLUGS = ['avaliacao', 'turmas', 'acompanhamento', 'aulas-e-sumarios', 'relatorios', 'educacao-especial-e-inclusao', 'colaboracao', 'importar-e-exportar'];

    public const GUIDE_SLUGS = ['calcular-classificacao-com-ponderacoes', 'avaliacao-em-falta-nao-e-zero', 'grelha-de-avaliacao-por-dominios'];

    public const GUIDE_NAMES = [
        'calcular-classificacao-com-ponderacoes' => 'Como calcular uma classificação com critérios e ponderações',
        'avaliacao-em-falta-nao-e-zero' => 'Avaliação em falta não é zero',
        'grelha-de-avaliacao-por-dominios' => 'Grelha de avaliação por domínios: como montar',
    ];

    /**
     * When the CONTENT of a page last changed — the sitemap's `<lastmod>`.
     *
     * ONLY DATES SOMEBODY CAN VOUCH FOR. A page absent from this list has no
     * `<lastmod>` at all: a search engine that catches the date lying stops
     * reading it for the whole site. Edited together with the page's copy,
     * never stamped by a deploy.
     */
    public const UPDATED = [
        '/' => '2026-12-18',
        '/funcionalidades' => '2026-12-17',
        '/funcionalidades/avaliacao' => '2026-12-18',
        '/funcionalidades/turmas' => '2026-12-17',
        '/funcionalidades/acompanhamento' => '2026-12-17',
        '/funcionalidades/aulas-e-sumarios' => '2026-12-17',
        '/funcionalidades/relatorios' => '2026-12-17',
        '/funcionalidades/educacao-especial-e-inclusao' => '2026-12-17',
        '/funcionalidades/colaboracao' => '2026-12-17',
        '/funcionalidades/importar-e-exportar' => '2026-12-17',
        '/recursos' => '2026-12-16',
        '/recursos/calcular-classificacao-com-ponderacoes' => '2026-12-16',
        '/recursos/avaliacao-em-falta-nao-e-zero' => '2026-12-16',
        '/recursos/grelha-de-avaliacao-por-dominios' => '2026-12-16',
        '/recursos/apresentar-a-minha-escola' => '2026-12-31',
        '/sobre' => '2026-12-16',
    ];

    /**
     * The name each feature page goes by in the index's ItemList, in the
     * index's order. Keyed by the same slugs as FEATURE_SLUGS — a test keeps
     * the two lists equal.
     */
    public const FEATURE_NAMES = [
        'avaliacao' => 'Avaliação de alunos',
        'turmas' => 'Turmas e alunos',
        'acompanhamento' => 'Acompanhamento pedagógico',
        'aulas-e-sumarios' => 'Aulas, sumários e horário',
        'relatorios' => 'Relatórios e pautas',
        'educacao-especial-e-inclusao' => 'Educação Especial e Inclusão',
        'colaboracao' => 'Colaboração',
        'importar-e-exportar' => 'Importar e exportar',
    ];

    /**
     * @return list<PublicPage>
     */
    public static function all(): array
    {
        return array_map(self::resolve(...), self::declared());
    }

    /**
     * As páginas como estão declaradas, com marcadores no lugar do que depende
     * da configuração ou da base de dados. O cabeçalho de TODAS as páginas passa
     * por aqui: resolver só a que corresponde evita uma consulta em cada pedido
     * da aplicação.
     *
     * @return list<PublicPage>
     */
    private static function declared(): array
    {
        return [
            self::page('/', 'Welcome', LandingSeo::TITLE, LandingSeo::DESCRIPTION, 'weekly', '1.0'),

            self::page('/funcionalidades', 'marketing/Features', 'Funcionalidades para professores | Lapispro',
                'Avaliação, turmas, acompanhamento, aulas e sumários, relatórios, Educação Especial e Inclusão:areas: o que o Lapispro faz ao longo do ano letivo.', 'monthly', '0.8'),

            self::feature('avaliacao', 'Avaliação de alunos com critérios próprios | Lapispro',
                'Domínios, ponderações, instrumentos e escala da sua escola. O Lapispro calcula a média ponderada e propõe a classificação; o professor decide sempre.'),
            self::feature('turmas', 'Gestão de turmas e alunos para professores | Lapispro',
                'Importe a pauta que a escola já lhe deu, com números, nomes e fotografias. Turmas, alunos e anos letivos organizados num único lugar.'),
            self::feature('acompanhamento', 'Acompanhamento pedagógico e evolução do aluno | Lapispro',
                'Quadro síntese, estatística da turma e evolução de cada aluno por domínio e por período. Estratégias e registos fora do cálculo.'),
            self::feature('aulas-e-sumarios', 'Aulas, sumários e horário do professor | Lapispro',
                'Horário semanal, aulas com sumário, sequências reutilizáveis e a agenda do ano letivo — ao lado das turmas e das classificações.'),
            self::feature('relatorios', 'Relatórios de avaliação e pautas | Lapispro',
                'Relatórios cujas secções partem do que já registou, pautas por período e quadro síntese exportável. Finalizar fixa o documento.'),
            self::feature('educacao-especial-e-inclusao', 'Educação Especial e Inclusão para professores | Lapispro',
                'Acompanhe alunos com ou sem turma: medidas, adaptações, objetivos, apoios no horário, diário de intervenção e colaboração entre profissionais.'),
            self::feature('colaboracao', 'Colaboração entre professores | Lapispro',
                'Pedidos de colaboração entre colegas, com prazos e respostas registadas, e partilha da configuração de avaliação com quem ensina a mesma disciplina.'),
            self::feature('importar-e-exportar', 'Importar do Intuitivo e preencher o INOVAR | Lapispro',
                'Traga as correções de testes do Intuitivo, preencha a grelha de avaliação do INOVAR, importe listas de turma e exporte todos os seus dados.'),

            self::page('/planos', 'marketing/Plans', 'Planos e preços para professores | Lapispro',
                'Base gratuito, sem cartão. Pro por :pro_price por ano, sem pagamento mensal, para comparar períodos e analisar a evolução da turma. Institucional para escolas.', 'weekly', '0.9'),
            self::page('/recursos', 'marketing/Resources', 'Recursos e guias para professores | Lapispro',
                'Guias práticos para professores: calcular classificações com ponderações, tratar avaliações em falta e montar uma grelha de avaliação por domínios.', 'monthly', '0.7'),
            self::guide('calcular-classificacao-com-ponderacoes', 'Como calcular a classificação com critérios e ponderações',
                'Exemplo passo a passo: média ponderada por elemento e por domínio, conversão para níveis de 1 a 5 ou para 0 a 20, e os erros mais comuns nas folhas de cálculo.'),
            self::guide('avaliacao-em-falta-nao-e-zero', 'Avaliação em falta não é zero: como tratar elementos',
                'Faltas a testes, elementos por realizar, «não aplicável» e alunos que chegam a meio do período: como cada caso muda a média e como evitar um zero que ninguém deu.'),
            self::guide('grelha-de-avaliacao-por-dominios', 'Grelha de avaliação por domínios: como montar | Lapispro',
                'Dos critérios da escola à grelha da turma: domínios e pesos, elementos de avaliação, descritores por nível e as verificações que evitam surpresas no fim do período.'),
            // «Apresentar o LÁPISPRO à minha escola»: um recurso, não um guia — sem Article nem lista de guias.
            self::page('/recursos/apresentar-a-minha-escola', 'marketing/PresentToSchool', 'Apresentar o LÁPISPRO à minha escola | Lapispro',
                'Sugestão de mensagem para a Direção, para adaptar e copiar, e uma apresentação em PDF sobre as funcionalidades, a segurança e a proteção de dados.', 'monthly', '0.5'),
            self::page('/seguranca', 'marketing/Security', 'Segurança e proteção de dados de alunos | Lapispro',
                'Pseudonimização, isolamento por organização, 2FA e passkeys, registo de operações e IA com dados pseudonimizados. RGPD desde a arquitetura.', 'monthly', '0.7'),
            self::page('/contacto', 'marketing/Contacto', 'Contacto e suporte | Lapispro',
                'Fale com a equipa do Lapispro. Abra um pedido de suporte mesmo sem conta — respondemos por email.', 'monthly', '0.5'),

            self::page('/sobre', 'marketing/About', 'Sobre o Lapispro e contacto | Lapispro',
                'Quem faz o Lapispro, a entidade responsável pelos dados e como falar connosco. Feito em Portugal, adaptável à organização de cada escola.', 'monthly', '0.5'),

            self::page('/termos', 'legal/Document', 'Termos de Utilização — Lapispro', 'Os termos que regem a utilização do Lapispro.', 'yearly', '0.3'),
            self::page('/privacidade', 'legal/Document', 'Política de Privacidade — Lapispro', 'Como o Lapispro trata os dados pessoais de professores e alunos.', 'yearly', '0.3'),
            self::page('/tratamento-de-dados', 'legal/Document', 'Acordo de Tratamento de Dados — Lapispro', 'O acordo de tratamento de dados entre a escola e o Lapispro.', 'yearly', '0.3'),
            self::page('/subcontratantes', 'legal/Document', 'Lista de subcontratantes — Lapispro', 'Os prestadores a que o Lapispro recorre e que tratam dados por sua conta.', 'yearly', '0.3'),
        ];
    }

    /**
     * The page for the request being rendered, or null when the page is not
     * public (and therefore noindex — see app.blade.php).
     *
     * Matched by component AND path, because the three legal pages share one
     * component and the five feature pages share another.
     *
     * @return PublicPage|null
     */
    public static function current(string $component, string $requestPath): ?array
    {
        $path = '/'.ltrim($requestPath, '/');

        foreach (self::declared() as $page) {
            if ($page['component'] === $component && $page['path'] === $path) {
                return self::resolve($page);
            }
        }

        return null;
    }

    public static function isPublicComponent(string $component): bool
    {
        foreach (self::declared() as $page) {
            if ($page['component'] === $component) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sem aplicação arrancada (os data providers dos testes só querem os
     * caminhos) não há configuração nem base de dados: os marcadores ficam.
     *
     * @param  PublicPage  $page
     * @return PublicPage
     */
    private static function resolve(array $page): array
    {
        if (! app()->bound('config')) {
            return $page;
        }

        if (str_contains($page['description'], ':pro_price')) {
            $page['description'] = str_replace(':pro_price', CommercialOffer::money(CommercialOffer::regularCents()), $page['description']);
        }

        // A IA só é nomeada como área enquanto o servidor a der como disponível.
        if (str_contains($page['description'], ':areas')) {
            $areas = app(CommercialOffer::class)->anyAdvertisedAi() ? ', colaboração e IA' : ' e colaboração';
            $page['description'] = str_replace(':areas', $areas, $page['description']);
        }

        return $page;
    }

    /**
     * The structured data of a public page other than the landing (which has
     * its own SoftwareApplication block in LandingSeo): the page itself and
     * its breadcrumb, plus the Organization on /sobre — with the real entity
     * from the legal configuration and nothing else. No ratings, no
     * invented social profiles.
     *
     * @param  PublicPage  $page
     * @return list<array<string, mixed>>
     */
    public static function structuredData(array $page): array
    {
        $url = self::url($page['path']);
        $crumbs = [['name' => 'Lapispro', 'item' => self::url('/')]];

        if (str_starts_with($page['path'], '/funcionalidades/')) {
            $crumbs[] = ['name' => 'Funcionalidades', 'item' => self::url('/funcionalidades')];
        }

        if (str_starts_with($page['path'], '/recursos/')) {
            $crumbs[] = ['name' => 'Recursos', 'item' => self::url('/recursos')];
        }

        $crumbs[] = ['name' => self::shortTitle($page['title']), 'item' => $url];

        $blocks = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebPage',
                'name' => self::shortTitle($page['title']),
                'url' => $url,
                'description' => $page['description'],
                'inLanguage' => 'pt-PT',
                'isPartOf' => ['@type' => 'WebSite', 'name' => 'Lapispro', 'url' => self::url('/')],
                'primaryImageOfPage' => LandingSeo::ogImage(),
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => array_map(fn (array $crumb, int $index): array => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $crumb['name'],
                    'item' => $crumb['item'],
                ], $crumbs, array_keys($crumbs)),
            ],
        ];

        if ($page['path'] === '/funcionalidades') {
            $blocks[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'itemListElement' => array_map(fn (string $slug, string $name, int $index): array => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $name,
                    'url' => self::url('/funcionalidades/'.$slug),
                ], array_keys(self::FEATURE_NAMES), array_values(self::FEATURE_NAMES), range(0, count(self::FEATURE_NAMES) - 1)),
            ];
        }

        if ($page['path'] === '/recursos') {
            $blocks[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'itemListElement' => array_map(fn (string $slug, string $name, int $index): array => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $name,
                    'url' => self::url('/recursos/'.$slug),
                ], array_keys(self::GUIDE_NAMES), array_values(self::GUIDE_NAMES), range(0, count(self::GUIDE_NAMES) - 1)),
            ];
        }

        // Só os guias (declarados com `guide()`, que lhes dá o slug) são artigos.
        if (str_starts_with($page['path'], '/recursos/') && isset($page['slug'])) {
            $organization = self::organization();
            $guideSlug = $page['slug'];
            $blocks[] = [
                '@context' => 'https://schema.org',
                '@type' => 'Article',
                'headline' => self::GUIDE_NAMES[$guideSlug] ?? self::shortTitle($page['title']),
                'description' => $page['description'],
                'inLanguage' => 'pt-PT',
                'datePublished' => '2026-12-16',
                'dateModified' => self::UPDATED[$page['path']] ?? '2026-12-16',
                'author' => $organization,
                'publisher' => $organization,
            ];
        }

        if ($page['path'] === '/sobre') {
            $blocks[] = self::organization(withContext: true);
        }

        return $blocks;
    }

    /** «Planos e preços para professores | Lapispro» → «Planos e preços para professores». */
    private static function shortTitle(string $title): string
    {
        return trim((string) preg_replace('/\s*[|—]\s*Lapispro\s*$/u', '', $title));
    }

    /** Absolute URL of a page, rooted at the declared public address. */
    public static function url(string $path): string
    {
        return LandingSeo::canonical().($path === '/' ? '' : $path);
    }

    /**
     * @return PublicPage
     */
    private static function feature(string $slug, string $title, string $description): array
    {
        return [...self::page('/funcionalidades/'.$slug, 'marketing/Feature', $title, $description, 'monthly', '0.8'), 'slug' => $slug];
    }

    /**
     * @return PublicPage
     */
    private static function guide(string $slug, string $title, string $description): array
    {
        return [...self::page('/recursos/'.$slug, 'marketing/Guide', $title, $description, 'monthly', '0.6'), 'slug' => $slug];
    }

    /** @return array<string, mixed> */
    private static function organization(bool $withContext = false): array
    {
        $controller = LegalDocuments::controller();
        $organization = [
            '@type' => 'Organization',
            'name' => 'Lapispro',
            'url' => self::url('/'),
            'logo' => self::url('/apple-touch-icon.png'),
            'email' => config('lapis.legal.support_email'),
        ];

        if ($withContext) {
            $organization = ['@context' => 'https://schema.org', ...$organization];
        }

        if ($controller['name'] !== null) {
            $organization['legalName'] = $controller['name'];
        }

        if ($controller['vat'] !== null) {
            $organization['vatID'] = 'PT'.$controller['vat'];
        }

        if ($controller['address'] !== null) {
            $organization['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $controller['address'], 'addressCountry' => 'PT'];
        }

        return $organization;
    }

    /**
     * @return PublicPage
     */
    private static function page(string $path, string $component, string $title, string $description, string $changefreq, string $priority): array
    {
        return compact('path', 'component', 'title', 'description', 'changefreq', 'priority');
    }
}

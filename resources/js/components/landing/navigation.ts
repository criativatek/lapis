export type LandingNavItem = {
    label: string;
    href: string;
    ariaLabel?: string;
};

/**
 * The public site's navigation — real pages since 0.94.0, not anchors into
 * one long landing. The header shows the first group; the footer and the
 * mobile sheet show everything. Paths are the ones declared in
 * App\Support\Seo\PublicPages; a link here to a page that is not there is a
 * 404, which MarketingPagesTest catches by visiting every entry.
 */
export const LANDING_NAV: readonly LandingNavItem[] = [
    { label: 'Funcionalidades', href: '/funcionalidades' },
    {
        label: 'Inclusão',
        href: '/funcionalidades/educacao-especial-e-inclusao',
        ariaLabel: 'Educação Especial e Inclusão',
    },
    { label: 'Planos', href: '/planos' },
    { label: 'Recursos', href: '/recursos' },
    { label: 'Segurança', href: '/seguranca' },
];

/** The feature pages, in the order the product is used. */
export const FEATURE_NAV: readonly LandingNavItem[] = [
    { label: 'Todas as funcionalidades', href: '/funcionalidades' },
    { label: 'Avaliação de alunos', href: '/funcionalidades/avaliacao' },
    { label: 'Turmas e alunos', href: '/funcionalidades/turmas' },
    { label: 'Acompanhamento', href: '/funcionalidades/acompanhamento' },
    { label: 'Aulas e sumários', href: '/funcionalidades/aulas-e-sumarios' },
    { label: 'Relatórios e pautas', href: '/funcionalidades/relatorios' },
    {
        label: 'Educação Especial e Inclusão',
        href: '/funcionalidades/educacao-especial-e-inclusao',
    },
    { label: 'Colaboração', href: '/funcionalidades/colaboracao' },
    {
        label: 'Importar e exportar',
        href: '/funcionalidades/importar-e-exportar',
    },
];

export const COMPANY_NAV: readonly LandingNavItem[] = [
    { label: 'Planos', href: '/planos' },
    { label: 'Segurança e dados', href: '/seguranca' },
    { label: 'Sobre', href: '/sobre' },
    { label: 'Contacto', href: '/contacto' },
];

export const RESOURCE_NAV: readonly LandingNavItem[] = [
    { label: 'Todos os guias', href: '/recursos' },
    {
        label: 'Classificação com ponderações',
        href: '/recursos/calcular-classificacao-com-ponderacoes',
    },
    {
        label: 'Avaliação em falta',
        href: '/recursos/avaliacao-em-falta-nao-e-zero',
    },
    {
        label: 'Grelha por domínios',
        href: '/recursos/grelha-de-avaliacao-por-dominios',
    },
    // Não é um guia: o recurso facultativo para apresentar a plataforma à Direção.
    {
        label: 'Apresentar à minha escola',
        href: '/recursos/apresentar-a-minha-escola',
    },
];

/**
 * THE COMMERCIAL OFFER, IN ONE FILE.
 *
 * The copy and the comparison rows are written once here and read by
 * LandingPricing, LandingFounder and LandingCompare.
 *
 * NO PRICE, DATE OR SEAT COUNT IS WRITTEN HERE. They come from the server as
 * `Offer` (`offer.ts`), so the page cannot disagree with the checkout.
 *
 * WHAT IS NOT HERE: which plan carries which capability. That is not copy —
 * it is `plan_module`, and the comparison table derives every ✓ from the
 * `moduleKeys` HomeController sends. A row states which module keys it needs;
 * the plan answers whether it has them.
 *
 * ONLY ANNUAL BILLING EXISTS. The monthly figures below are equivalences for
 * reading a yearly price, never a product: there is no monthly plan, no
 * monthly/annual toggle, and nothing anywhere charges by the month.
 */

import type { Offer } from './offer';

/**
 * The quantitative caps the Base plan really carries (`plans.limits`, seeded
 * by EntitlementsSeeder). Stated on the page because they are true: a page
 * that says «sem limites» while the server refuses the ninth class is a page
 * that creates a support ticket on the day it converts somebody.
 */
export const BASE_ACTIVE_CLASSES = 8;
export const BASE_ACTIVE_STUDENTS = 300;

export type PlanCommercial = {
    /** The one line that has to land, even if nothing else is read. */
    headline: string;
    /** Who it is for, in one sentence. */
    body: string;
    /** A line above the figure, when the figure alone would not be honest. */
    priceLead?: string;
    price: string;
    /** «/ ano» — absent when the price is not a period price. */
    priceUnit?: string;
    /** The monthly equivalence, or the «sob consulta» complement. */
    priceNote: string;
    /** A second, smaller line under the note. */
    priceFootnote?: string;
    cta: string;
    features: readonly string[];
    /** Features about AI, tagged when the server says it is suspended. */
    aiFeatures?: readonly string[];
    /** The conceptual boundary, repeated verbatim under the comparison. */
    boundary: string;
};

/**
 * Keyed by `plans.key`, so a plan renamed in the seeder still finds its copy.
 * A plan with no entry here falls back to FALLBACK_PLAN and shows no price —
 * inventing one would be worse than showing none.
 */
export const PLAN_COPY: Record<string, PlanCommercial> = {
    base: {
        headline:
            'Tudo o que precisa para registar, organizar, acompanhar e documentar.',
        body: 'Para o professor que quer ter as turmas, a avaliação e o acompanhamento dos alunos em ordem, com as pautas e os relatórios essenciais prontos quando a escola os pede.',
        priceLead: 'Gratuito no ano letivo 2026/27',
        price: '0 €',
        priceNote:
            'Sem cartão. A conta fica ativa no plano Base assim que a criar.',
        priceFootnote: `Até ${BASE_ACTIVE_CLASSES} turmas e ${BASE_ACTIVE_STUDENTS} alunos ativos. Turmas e alunos arquivados não contam.`,
        cta: 'Começar gratuitamente',
        features: [
            'Turmas e alunos',
            'Perfis e critérios de avaliação, com os seus pesos',
            'Instrumentos e classificações',
            'Acompanhamento factual do aluno, com registos positivos',
            'Registos',
            'Autoavaliação',
            'Estratégias e medidas manuais',
            'Pautas e quadro síntese, para imprimir ou exportar',
            'Relatórios essenciais',
            'Calendário do ano letivo, com acontecimentos manuais',
            'Aceitar convites, receber e responder a pedidos de colaboração, e preparar pedidos para enviar por fora',
            'Exportação dos próprios dados e restauro de uma cópia de segurança',
        ],
        boundary: 'Base regista e mostra.',
    },
    pro: {
        headline: 'Menos trabalho. Mais compreensão. Mais tempo para ensinar.',
        body: 'Tudo o que existe no Base, acrescentando as ferramentas para comparar, analisar e compreender a evolução dos resultados — e para organizar o dia a dia e ajudar o professor a agir.',
        // O preço vem do servidor: ver `proPrice()`.
        price: '',
        priceUnit: '/ ano',
        priceNote: '',
        priceFootnote:
            'Preço final. Subscrição anual, sem renovação automática. Não existe pagamento mensal.',
        cta: 'Escolher Pro',
        features: [
            'Horário do professor',
            'Aulas e sumários',
            'Planeamento e sequências de aulas',
            'Análise da Avaliação: compare períodos e momentos guardados',
            'Evolução de cada aluno ao longo do ano',
            'Pontos fortes e resultados a observar da turma',
            'Tendências e resultados abaixo do nível positivo persistentes',
            'Documento da análise para imprimir ou guardar em PDF',
            'Alertas de atenção calculados a partir dos registos',
            'Estado 360º do aluno',
            'Identificação automática de pontos fortes, potencialidades e margem de progressão',
            'Apoio à definição do próximo passo pedagógico',
            'Evolução do aluno após o início de cada estratégia',
            'Síntese de acompanhamento do aluno, para imprimir',
            'IA pedagógica: sugere estratégias e ajuda a aperfeiçoar relatórios',
            'Importações avançadas: o calendário publicado pela escola e as grelhas de correção',
            'Ligações para os alunos fazerem a autoavaliação',
            'Preenchimento da grelha do INOVAR',
            'Convidar colegas, iniciar pedidos diretos e partilhar a configuração de avaliação',
            'Registo das cópias de segurança anteriores',
        ],
        aiFeatures: [
            'IA pedagógica: sugere estratégias e ajuda a aperfeiçoar relatórios',
        ],
        boundary: 'Pro cruza, interpreta e ajuda a agir.',
    },
    institutional: {
        headline:
            'Uma linguagem comum para toda a escola, sem retirar autonomia ao professor.',
        body: 'Tudo o que existe no Pro, acrescentando a gestão pedagógica à escala da instituição — uma plataforma para escolas e agrupamentos que coordenam vários professores.',
        price: 'Sob consulta',
        priceNote:
            'Ainda não disponível para adesão. Fale connosco e avisamos quando abrir.',
        cta: 'Falar connosco',
        features: [
            'Múltiplos professores e membros',
            'Gestão de licenças (em preparação)',
            'Administradores e coordenadores',
            'Configurações partilhadas (em preparação)',
            'Perfis de avaliação institucionais',
            'Escalas e modelos comuns',
            'Calendário institucional (em preparação)',
            'Recursos partilhados e templates institucionais',
            'Visão agregada e analytics institucionais',
            'Governação da IA e políticas de retenção',
            'Auditoria e gestão institucional',
        ],
        boundary: 'Institucional coordena, partilha e agrega.',
    },
};

export const FALLBACK_PLAN: PlanCommercial = {
    headline: 'Um plano do Lapispro.',
    body: 'Veja a comparação detalhada mais abaixo.',
    price: 'Sob consulta',
    priceNote: 'Fale connosco para saber o que inclui.',
    cta: 'Comparar os planos',
    features: [],
    boundary: '',
};

/** A condição de lançamento em palavras; os valores vêm sempre da oferta. */
export const FOUNDER = {
    badge: 'Membro Fundador',
    body: 'Os primeiros professores a aderirem ao plano Pro poderão beneficiar de uma condição exclusiva de lançamento.',
    /** Said plainly, because §9 asks the visitor to understand it immediately. */
    clarification:
        'Não é um plano diferente. São exatamente as mesmas funcionalidades do plano Pro, numa condição de adesão distinta.',
    benefits: [
        'Condição comercial exclusiva',
        'Prioridade na análise de problemas reportados',
        'Consideração preferencial das propostas de novas funcionalidades',
        'Participação privilegiada na evolução do Lapispro',
    ],
    closing:
        'O mesmo plano Pro. Uma condição especial para quem acreditou desde o início.',
    cta: 'Quero ser Membro Fundador',
} as const;

export function founderTitle(offer: Offer): string {
    return `Faça parte dos primeiros ${offer.founder.seats}.`;
}

export function founderEligibility(offer: Offer): string {
    return `Disponível até ${offer.founder.deadline}, inclusive, ou até ${offer.founder.seats} adesões elegíveis, consoante o que ocorrer primeiro.`;
}

/** O preço do primeiro ano e o que acontece depois, numa frase. */
export function founderRenewal(offer: Offer): string {
    return `Preço final nos primeiros 12 meses. Nas renovações anuais consecutivas, ${offer.founder.renewalDiscountPercent} % de desconto sobre o preço regular em vigor (hoje ${offer.founder.renewalPrice}). Sem renovação automática.`;
}

/**
 * One line of the comparison table.
 *
 * `modules` are the entitlement keys a plan must carry — ALL of them — for
 * the row to read as included. A row with an empty `modules` is one the
 * commercial matrix defines and the product does not implement yet: it is
 * listed, because leaving it out would misrepresent the Institucional offer,
 * and it is marked «Em preparação» rather than ✓, because presenting it as
 * available would misrepresent the product. Neither half is negotiable.
 */
export type CompareRow = {
    label: string;
    modules: readonly string[];
    /** Plan keys where the offer places it but no capability exists yet. */
    planned?: readonly string[];
    /** About AI: tagged when the server says that feature is off. */
    ai?: 'strategies' | 'reports';
};

/**
 * The five rows the Análise da Avaliação adds to the comparison. Exported on
 * their own so a test can hold them to the seeder without searching labels.
 */
export const ANALYSIS_ROWS: readonly CompareRow[] = [
    {
        label: 'Comparação da turma entre períodos ou momentos guardados',
        modules: ['advanced_analytics'],
    },
    {
        label: 'Evolução de cada aluno «ao longo do ano»',
        modules: ['advanced_analytics'],
    },
    {
        label: 'Pontos fortes e resultados a observar da turma',
        modules: ['advanced_analytics'],
    },
    {
        label: 'Tendências e resultados abaixo do nível positivo persistentes',
        modules: ['advanced_analytics'],
    },
    {
        label: 'Documento da análise (impressão e PDF)',
        modules: ['advanced_analytics'],
    },
];

export const COMPARE_ROWS: readonly CompareRow[] = [
    { label: 'Turmas e alunos', modules: ['classes', 'students'] },
    { label: 'Perfis, critérios e pesos', modules: ['assessment_profiles'] },
    {
        label: 'Instrumentos e classificações',
        modules: ['instruments', 'assessments'],
    },
    { label: 'Acompanhamento factual do aluno', modules: ['student_progress'] },
    // The FACTS are Base and stay Base: the registos the teacher wrote, the
    // domain figures, the results behind them. What Pro adds is naming them
    // without being asked — «Pontos fortes identificados automaticamente»
    // (BuildStudentStrengths), which the Base/Pro realignment moved behind
    // `advanced_analytics`, and which this table states two rows below rather
    // than here.
    {
        label: 'Registos positivos e evidência factual',
        modules: ['records', 'student_progress'],
    },
    { label: 'Autoavaliação manual', modules: ['self_assessments'] },
    {
        label: 'Ligações para a autoavaliação dos alunos',
        modules: ['self_assessment_links'],
    },
    { label: 'Estratégias e medidas manuais', modules: ['interventions'] },
    { label: 'Relatórios essenciais', modules: ['reports'] },
    // TWO ROWS, BECAUSE THE MATRIZ HAS TWO LINES AND THE SEEDER NOW HAS TWO
    // KEYS. «Agenda integrada» was one row on `calendar` while the whole
    // calendar was Pro; with `calendar` in Base and only the import left in
    // Pro, that single row would have read ✓ Base and told a visitor the
    // school's .xlsx comes with the free plan. They are kept adjacent so the
    // boundary is read in one glance instead of inferred.
    {
        label: 'Calendário do ano letivo e acontecimentos',
        modules: ['calendar'],
    },
    {
        label: 'Importação avançada de calendário',
        modules: ['calendar_import'],
    },
    {
        label: 'Importação de grelhas de correção',
        modules: ['correction_grid_import'],
    },
    {
        label: 'Preenchimento da grelha do INOVAR',
        modules: ['inovar_export'],
    },
    {
        label: 'Receber e responder a pedidos de colaboração, ou prepará-los para enviar por fora',
        modules: ['collaboration'],
    },
    {
        label: 'Convidar colegas e iniciar pedidos diretos',
        modules: ['collaboration_initiate'],
    },
    {
        label: 'Partilha da configuração de avaliação',
        modules: ['template_sharing'],
    },
    { label: 'Horário do professor', modules: ['lessons'] },
    { label: 'Aulas e sumários', modules: ['lessons'] },
    { label: 'Planeamento e sequências de aulas', modules: ['lessons'] },
    // «Estatística da turma com evolução», and not «tendências automáticas»:
    // what Pro adds to the Estatística page is the sorting of every student
    // into progrediu / manteve-se / regrediu (`evolution`,
    // `continuous_evolution`, which ClassStatisticsController removes for
    // Base). The readings across time are the five rows below.
    {
        label: 'Estatística da turma com evolução',
        modules: ['advanced_analytics'],
    },
    { label: 'Alertas e atenção automática', modules: ['advanced_analytics'] },
    { label: 'Estado 360º', modules: ['advanced_analytics'] },
    // THE ANÁLISE DA AVALIAÇÃO (0.177.0), one row per thing a teacher can do
    // with it. All behind `advanced_analytics`: the routes carry
    // `module:advanced_analytics` and each service refuses without it.
    ...ANALYSIS_ROWS,
    // The Pro half of the same subject: not «has strengths», but «names them
    // without being asked». `BuildStudentInsights` is what reads the figures
    // the Base row above already shows.
    {
        label: 'Identificação automática de pontos fortes e potencialidades',
        modules: ['advanced_analytics'],
    },
    { label: 'Margem de progressão', modules: ['advanced_analytics'] },
    { label: 'Próximo passo pedagógico', modules: ['advanced_analytics'] },
    // Two AI rows, because the product has two AI features: «Sugestões
    // pedagógicas (IA)» over strategies, and «Aperfeiçoar redação» over a
    // report section. There is deliberately no third row for AI «applied to
    // assessment» — nothing in the code lets a model touch a classification,
    // and naming a capability the product does not have would be inventing
    // one.
    { label: 'IA pedagógica', modules: ['ai_assistance'], ai: 'strategies' },
    {
        label: 'IA aplicada a relatórios',
        modules: ['ai_assistance', 'report_pedagogical_analysis'],
        ai: 'reports',
    },
    // §7, row by row. Exporting your own data has no row at all and no key
    // behind it — §20 makes portability a property of the platform. Restoring
    // a backup is in every plan and says so; the history of past backups is
    // the half that stays Pro. Neither label names «exportação», and
    // LandingCompare's footnote says the export is in every plan.
    {
        label: 'Restauro de cópia de segurança',
        modules: ['data_backup_restore'],
    },
    {
        label: 'Registo das cópias de segurança anteriores',
        modules: ['data_backup_history'],
    },
    { label: 'Gestão de vários professores', modules: ['institution_admin'] },
    { label: 'Gestão de licenças', modules: [], planned: ['institutional'] },
    { label: 'Modelos institucionais', modules: ['institution_library'] },
    {
        label: 'Configuração partilhada',
        modules: [],
        planned: ['institutional'],
    },
    {
        label: 'Calendário institucional',
        modules: [],
        planned: ['institutional'],
    },
    { label: 'Analytics agregados', modules: ['institution_reports'] },
    { label: 'Governação institucional', modules: ['audit_log'] },
];

/**
 * As duas áreas que ainda não vêm com nenhum plano: o acesso é ativado à parte
 * (concessão por organização, ADR-0015). Não têm linha na tabela porque o ✓ é
 * derivado dos planos; ficam ditas por baixo dela e nas perguntas.
 */
export const EXPERIMENTAL_AREAS_NOTE =
    'Educação Especial e Inclusão e Ensino Superior estão em fase experimental: não vêm incluídos automaticamente em nenhum plano e o acesso é ativado caso a caso.';

export type RowAvailability = 'included' | 'planned' | 'absent';

export function availability(
    row: CompareRow,
    planKey: string,
    planModuleKeys: readonly string[],
): RowAvailability {
    if (
        row.modules.length > 0 &&
        row.modules.every((module) => planModuleKeys.includes(module))
    ) {
        return 'included';
    }

    return row.planned?.includes(planKey) ? 'planned' : 'absent';
}

/** The three sentences, in plan order. Repeated verbatim from the plan cards. */
export const BOUNDARIES = [
    { plan: 'Base', sentence: 'Base regista e mostra.' },
    { plan: 'Pro', sentence: 'Pro cruza, interpreta e ajuda a agir.' },
    {
        plan: 'Institucional',
        sentence: 'Institucional coordena, partilha e agrega.',
    },
] as const;

/**
 * «PRO EM DESTAQUE» — what the Análise da Avaliação (0.177.0) gives a teacher
 * who reads a class across the year. Written once, rendered by
 * LandingProHighlights on /planos (all five blocks) and on the landing (the
 * three in `PRO_HIGHLIGHTS_SHORT`).
 *
 * WORDS THAT ARE NOT ALLOWED HERE, and a test holds the line: nothing in this
 * block is AI, a diagnosis, a prediction or a risk. The Análise describes
 * notes and moments; it is deterministic, reads the results the teacher
 * already has, and proposes no measure. «Abaixo do nível positivo» and
 * «resultados a observar» are the vocabulary of the product's own help
 * articles (assessment.analysis*).
 */
export const PRO_HIGHLIGHTS = {
    id: 'pro-em-destaque',
    eyebrow: 'Pro em destaque',
    title: 'No Pro, vê a turma ao longo do ano — não só num momento.',
    lead: 'O Base mostra os resultados de cada período. O Pro põe-nos lado a lado, diz-lhe o que mudou e deixa-lhe o documento pronto. Tudo a partir das notas que já tem — nada é recalculado nem inventado.',
    shortLead:
        'O Base mostra os resultados de cada período. O Pro põe-nos lado a lado e diz-lhe o que mudou — a partir das notas que já tem.',
    blocks: [
        {
            key: 'compare',
            title: 'Compare dois momentos',
            sentence:
                'Escolha dois períodos, ou dois momentos que guardou na Pauta, e veja a evolução da turma domínio a domínio.',
            evidence:
                'Quantos alunos progrediram, mantiveram-se ou regrediram, com a variação em pontos percentuais.',
        },
        {
            key: 'student',
            title: 'Cada aluno, ao longo do ano',
            sentence:
                'Na Evolução do Aluno, veja o percurso em cada domínio, momento a momento.',
            evidence:
                'Um momento sem resultado fica em branco no gráfico, nunca vira zero.',
        },
        {
            key: 'strengths',
            title: 'Pontos fortes e resultados a observar',
            sentence:
                'Veja onde a turma está mais forte e onde há mais alunos abaixo do nível positivo.',
            evidence: 'Sempre com a contagem à vista: «8 de 27 alunos».',
        },
        {
            key: 'trends',
            title: 'Tendências e resultados persistentes',
            sentence:
                'Perceba se um domínio sobe, desce ou oscila ao longo de vários momentos, e onde o resultado se mantém abaixo do nível positivo.',
            evidence: 'Tendência: 3 ou mais momentos. Persistente: 2 seguidos.',
        },
        {
            key: 'document',
            title: 'Leve a análise para o papel',
            sentence:
                'Um documento com avisos, valores e critérios, para imprimir ou guardar em PDF. Sem nomes, a menos que os peça.',
            evidence: 'Gerado na hora e nunca guardado.',
        },
    ],
    honesty:
        'A Análise da Avaliação descreve notas e momentos. Não é um diagnóstico, não faz previsões e não sugere medidas — a leitura pedagógica continua a ser sua.',
    /** Under the comparison table: the same limit, in the table's voice. */
    tableNote:
        'A Análise da Avaliação descreve notas e momentos. Não indica causas, não faz previsões e não propõe medidas.',
    cta: 'Ver o que o Pro acrescenta',
    /**
     * A real capture of the page, with fictional data (24 invented students, no
     * names on show): the comparison between two terms. Cropped to the class
     * figures and the per-domain table.
     */
    screenshot: {
        src: '/images/landing/analysis-comparison.webp',
        alt: 'Análise da Avaliação no Lapispro: a evolução da turma entre dois períodos, com quantos alunos progrediram, mantiveram-se ou regrediram, e a variação de cada domínio em pontos percentuais.',
        width: 1600,
        height: 950,
        caption: 'Exemplo com dados fictícios: 24 alunos inventados.',
    },
} as const;

/** The landing's short version: three blocks, by key. */
export const PRO_HIGHLIGHTS_SHORT = ['compare', 'strengths', 'trends'] as const;

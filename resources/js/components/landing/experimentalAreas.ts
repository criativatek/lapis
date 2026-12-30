/**
 * AS ÁREAS EXPERIMENTAIS NO SITE PÚBLICO, NUM SÓ FICHEIRO.
 *
 * O texto aprovado da Educação Especial e Inclusão e do bloco conjunto com o
 * Ensino Superior, lido pela página inicial, por /funcionalidades e por
 * /planos.
 *
 * NENHUMA DATA ESTÁ ESCRITA AQUI. Vem do servidor, já escrita — DD/MM/AAAA na
 * Educação Especial e Inclusão, por extenso no Ensino Superior
 * (`App\Support\ExperimentalAreas\PublicExperimentalAreas`) —, e só vem com a
 * área aberta: desligada, a página nem recebe a prop e nada disto aparece.
 *
 * SÓ SE ANUNCIA O QUE A ÁREA JÁ FAZ: os apoios no horário, o diário das
 * sessões, os objetivos com as revisões, as medidas, a equipa que acompanha o
 * aluno e as sínteses. Nada de comunicação aumentativa nem de outra coisa que
 * ainda não exista.
 */

/** O que o servidor manda quando a Educação Especial e Inclusão está aberta. */
export type PublicExperimentalAreas = {
    accompaniment: {
        /**
         * Como se adere: `request` (o professor pede e a plataforma ativa) ou
         * `self_service` (o próprio professor ativa). O botão diz qual.
         */
        activation: 'request' | 'self_service';
        /** O último dia, já escrito pelo servidor em DD/MM/AAAA. */
        until: string;
        href: string;
    };
    /** Só quando o Ensino Superior também está aberto ao público. */
    higherEducation: { until: string; href: string } | null;
    /** As duas abertas, com o mesmo último dia: o bloco conjunto (DD/MM/AAAA). */
    jointUntil: string | null;
};

export const SPECIAL_EDUCATION = {
    id: 'educacao-especial-e-inclusao',
    title: 'Educação Especial e Inclusão',
    subtitle: 'Mais tempo para acompanhar. Menos tempo a organizar.',
    body: 'Organize o acompanhamento individual dos alunos, planeie os apoios, registe intervenções, defina objetivos e acompanhe a evolução das aprendizagens num único espaço de trabalho.',
    items: [
        'Agenda e organização dos apoios',
        'Registo das sessões e intervenções',
        'Definição e monitorização de objetivos',
        'Estratégias e medidas de apoio à aprendizagem',
        'Colaboração entre profissionais autorizados',
        'Preparação de sínteses e relatórios pedagógicos',
    ],
    conditions:
        'Sem cartão de crédito. Sem compromisso de subscrição. Sem cobrança automática.',
    afterwards:
        'Após a fase experimental, as funcionalidades especializadas continuarão disponíveis nos planos Pro e Institucional, sem suplemento.',
    /** O botão com a área em `request`. */
    cta: 'Pedir acesso experimental',
    /** O botão com a área em `self_service`. */
    ctaActivate: 'Ativar o acesso experimental',
} as const;

/** O botão da área, conforme o modo de adesão. */
export function specialEducationCta(
    activation: PublicExperimentalAreas['accompaniment']['activation'],
): string {
    return activation === 'self_service'
        ? SPECIAL_EDUCATION.ctaActivate
        : SPECIAL_EDUCATION.cta;
}

export function specialEducationFreeUntil(until: string): string {
    return `Experimentação gratuita até ${until}.`;
}

export const JOINT_AREAS = {
    id: 'areas-experimentais',
    title: 'Duas áreas especializadas para experimentar gratuitamente',
    subtitle: 'Educação Especial e Inclusão e Ensino Superior',
    afterwards:
        'Após a fase experimental, ambas estarão incluídas nos planos Pro e Institucional, sem suplementos por especialidade.',
    higherEducation: {
        title: 'Ensino Superior',
        /** O que a aplicação já diz a quem o pode ativar. */
        body: 'É gratuito durante a experimentação e fica separado da escola.',
        /** O botão que a aplicação já usa. */
        cta: 'Ativar o Ensino Superior',
    },
} as const;

export function jointAreasLead(until: string): string {
    return `Experimente gratuitamente estas áreas do Lapispro até ${until}, sem cartão de crédito e sem cobrança automática.`;
}

/** A linha da comparação de planos (/planos). Nunca um preço. */
export function specialEducationPlanLine(until: string): string {
    return `Educação Especial e Inclusão — experimentação gratuita até ${until}; depois incluída em Pro e Institucional.`;
}

/**
 * A nota por baixo da comparação quando a Educação Especial e Inclusão está
 * aberta: só o Ensino Superior continua a ser ativado caso a caso.
 */
export const HIGHER_EDUCATION_ONLY_NOTE =
    'O Ensino Superior está em fase experimental: não vem incluído automaticamente em nenhum plano e o acesso é ativado caso a caso.';

/**
 * A nota da comparação sobre o Ensino Superior, com a Educação Especial e
 * Inclusão aberta. Aberto à ativação autónoma, continua a não estar nos
 * planos: diz-se a data dele em vez de «caso a caso».
 */
export function higherEducationCompareNote(until: string): string {
    return `O Ensino Superior está em experimentação gratuita até ${until}: não vem incluído automaticamente em nenhum plano.`;
}

/**
 * A nota da comparação sobre a Educação Especial e Inclusão quando ela está
 * fechada mas o Ensino Superior está aberto: só ela continua «caso a caso».
 * Com as duas fechadas fica a nota de sempre (`EXPERIMENTAL_AREAS_NOTE`).
 */
export const SPECIAL_EDUCATION_ONLY_NOTE =
    'A Educação Especial e Inclusão está em fase experimental: não vem incluída automaticamente em nenhum plano e o acesso é ativado caso a caso.';

/**
 * A pergunta frequente sobre a Educação Especial e Inclusão nos planos, com a
 * área aberta: a forma de acesso de hoje em vez de «caso a caso… fale
 * connosco». Fechada, fica a resposta de sempre (em LandingFaq).
 */
export function specialEducationFaqAnswer(
    until: string,
    activation: PublicExperimentalAreas['accompaniment']['activation'] = 'request',
): string {
    return `Ainda não vem incluída automaticamente em nenhum plano: está em experimentação gratuita até ${until}, sem cartão de crédito e sem cobrança automática. Para ter acesso, escolha «${specialEducationCta(activation)}» na página inicial ou nas funcionalidades. ${SPECIAL_EDUCATION.afterwards} As medidas, estratégias e registos das suas turmas fazem parte dos planos.`;
}

/** A nota de acesso da página da área (/funcionalidades/…), com ela aberta. */
export function specialEducationFeatureAccess(until: string): string {
    return `Esta área está em experimentação gratuita até ${until}, sem cartão de crédito e sem cobrança automática. ${SPECIAL_EDUCATION.afterwards}`;
}

/**
 * O Ensino Superior aberto à ativação autónoma, com o período em vigor. Só
 * nesse estado /planos recebe a prop; fechado, a pergunta frequente fica
 * palavra por palavra como sempre (em LandingFaq).
 */
export type HigherEducationState = {
    open: true;
    /** A data de fim configurada, por extenso. */
    until: string;
};

/**
 * A pergunta «O Lapispro serve para o Ensino Superior?» com o Superior aberto
 * à ativação autónoma: onde se ativa e a data da configuração.
 */
export function higherEducationOpenFaqAnswer(until: string): string {
    return `Há uma área de Ensino Superior em fase experimental, gratuita até ${until}. Uma conta pessoal pode ativá-la na aplicação, em Configurações › Níveis de ensino, depois de ler e aceitar as condições; a ativação é para dados fictícios. Não há cobrança automática. A continuidade depois desse termo depende de uma subscrição que a inclua, se estiver disponível, nas condições então em vigor, comunicadas com pelo menos 30 dias de antecedência e aplicáveis só a quem as aceitar expressamente. A inteligência artificial não faz parte desta área.`;
}

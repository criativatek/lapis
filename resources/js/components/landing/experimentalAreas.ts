/**
 * AS ÁREAS EXPERIMENTAIS NO SITE PÚBLICO, NUM SÓ FICHEIRO.
 *
 * O texto aprovado da Educação Especial e Inclusão e do bloco conjunto com o
 * Ensino Superior, lido pela página inicial, por /funcionalidades e por
 * /planos.
 *
 * NENHUMA DATA ESTÁ ESCRITA AQUI. Vem do servidor, já por extenso
 * (`App\Support\ExperimentalAreas\PublicExperimentalAreas`), e só vem com a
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
        /** Como se adere: pede-se, ou ativa-se. */
        activation: 'request' | 'self_service';
        /** O último dia, já escrito por extenso pelo servidor. */
        until: string;
        href: string;
    };
    /** Só quando o Ensino Superior também está aberto ao público. */
    higherEducation: { until: string; href: string } | null;
    /** As duas abertas, com a mesma data: o bloco conjunto. */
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
    cta: {
        request: 'Pedir acesso experimental',
        self_service: 'Experimentar Educação Especial',
    },
} as const;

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

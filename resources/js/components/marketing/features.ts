import {
    BarChart3,
    BookOpen,
    CalendarDays,
    Camera,
    ClipboardCheck,
    FileText,
    Gauge,
    ListChecks,
    Lock,
    NotebookPen,
    Route,
    Scale,
    ShieldCheck,
    Sparkles,
    TrendingUp,
    Users,
    Wand2,
} from '@lucide/vue';
import type { Component } from 'vue';

/**
 * The copy of the five feature pages, keyed by the slug the route carries.
 *
 * ONE COMPONENT, FIVE PAGES. The pages share a structure (hero, product,
 * benefits, how it works, closing) and differ only in words and pictures;
 * five .vue files would have been five places for the structure to drift.
 * Everything here describes the product as it is — a benefit that needs a
 * feature that does not exist is not written.
 *
 * The H1, title and description a search engine reads are declared on the
 * server (App\Support\Seo\PublicPages), next to the route.
 */

export type FeatureBenefit = { icon: Component; title: string; body: string };
export type FeatureStep = { title: string; body: string };

export type Feature = {
    slug: string;
    eyebrow: string;
    title: string;
    /** The second line of the headline, in blue. */
    titleAccent?: string;
    lead: string;
    photo?: { src: string; alt: string };
    /** A real capture of the application. Absent until there is one that shows what the page describes. */
    screenshot?: { src: string; alt: string; width: number; height: number };
    /** The sentence over the screenshot, on the blue band. */
    claim: string;
    benefits: readonly FeatureBenefit[];
    steps: readonly FeatureStep[];
    framework?: { title: string; body: string };
    /** The pages a reader of this one is most likely to want next. */
    related: readonly { label: string; href: string }[];
};

const PHOTOS = {
    hands: {
        src: '/images/marketing/hero.webp',
        alt: 'Mãos de uma professora a escrever num caderno ao lado de um portátil aberto.',
    },
    classroom: {
        src: '/images/marketing/classroom.webp',
        alt: 'Sala de aula vazia ao fim da tarde, com luz a entrar pela janela.',
    },
    board: {
        src: '/images/marketing/teacher-back.webp',
        alt: 'Professora de costas a olhar para um quadro com anotações.',
    },
    planning: {
        src: '/images/marketing/planning.webp',
        alt: 'Mesa vista de cima com um planificador semanal, caneta e café.',
    },
} as const;

export const FEATURES: readonly Feature[] = [
    {
        slug: 'avaliacao',
        eyebrow: 'Avaliação de alunos',
        title: 'Os seus critérios, o seu peso, a sua escala.',
        titleAccent: 'O professor decide.',
        lead: 'Domínios com os nomes que a escola usa, ponderações por elemento, e uma escala de 1 a 5, de 0 a 20 ou a que a escola definiu. O Lapispro calcula a média ponderada e propõe a classificação — o professor confirma, corrige ou descarta.',
        photo: PHOTOS.hands,
        screenshot: {
            src: '/images/landing/grid.webp',
            alt: 'Grelha de resultados de uma turma no Lapispro: média ponderada por domínio, proposta na escala e nível atribuído pelo professor.',
            width: 1600,
            height: 854,
        },
        claim: 'Uma grelha que sabe o que aconteceu — e nunca inventa um zero.',
        benefits: [
            {
                icon: Scale,
                title: 'Vazio nunca é zero',
                body: 'Uma avaliação por preencher não conta como zero. O Lapispro distingue o que falta avaliar de uma classificação de zero.',
            },
            {
                icon: ListChecks,
                title: '«Não aplicável» fica fora do cálculo',
                body: 'Se um critério, questão ou domínio não se aplica a um aluno, sai do denominador — o resultado usa só o que era avaliável.',
            },
            {
                icon: Users,
                title: 'Quem chega tarde não é penalizado',
                body: 'Um aluno que entra a meio do período é avaliado só com os elementos em que podia efetivamente participar.',
            },
            {
                icon: Wand2,
                title: 'O sistema propõe, o professor decide',
                body: 'A proposta na escala nunca vira classificação sozinha. Confirmar é um gesto do professor, e o rasto do que entrou fica guardado.',
            },
        ],
        steps: [
            {
                title: 'Defina o perfil de avaliação',
                body: 'Domínios, ponderações e escala — uma vez por disciplina e ano, reutilizável no ano seguinte.',
            },
            {
                title: 'Registe os elementos',
                body: 'Testes, trabalhos, apresentações. A grelha preenche-se pelo teclado, com oito estados por célula.',
            },
            {
                title: 'Confirme a classificação',
                body: 'A média ponderada e a proposta aparecem por aluno e por período. Publicar fecha a pauta.',
            },
        ],
        related: [
            {
                label: 'Acompanhamento do aluno',
                href: '/funcionalidades/acompanhamento',
            },
            {
                label: 'Relatórios e pautas',
                href: '/funcionalidades/relatorios',
            },
            {
                label: 'Como calcular uma classificação com critérios e ponderações',
                href: '/recursos/calcular-classificacao-com-ponderacoes',
            },
            {
                label: 'Avaliação em falta não é zero',
                href: '/recursos/avaliacao-em-falta-nao-e-zero',
            },
        ],
    },
    {
        slug: 'turmas',
        eyebrow: 'Turmas e alunos',
        title: 'As suas turmas, prontas em minutos.',
        titleAccent: 'Sem as escrever outra vez.',
        lead: 'Importe a pauta que a escola já lhe deu — números, nomes e fotografias no mesmo passo. Cada turma fica ligada ao ano letivo, à disciplina e ao perfil de avaliação com que é avaliada.',
        photo: PHOTOS.classroom,
        screenshot: {
            src: '/images/landing/roster.webp',
            alt: 'Ecrã de uma turma no Lapispro: a lista de alunos importada da pauta, com número, nome e pseudónimo.',
            width: 1600,
            height: 1058,
        },
        claim: 'Da pauta da escola a uma turma pronta a avaliar, em minutos.',
        benefits: [
            {
                icon: ClipboardCheck,
                title: 'Importação da pauta',
                body: 'Ficheiros exportados do Inovar, ou compatíveis: a lista de alunos em Excel e as fotografias em Word entram no mesmo passo.',
            },
            {
                icon: Camera,
                title: 'Fotografias com os nomes',
                body: 'A cara ao lado do nome desde o primeiro dia — na turma, na grelha e no acompanhamento.',
            },
            {
                icon: Lock,
                title: 'Identidade separada e protegida',
                body: 'O nome fica cifrado e separado. No trabalho diário usa-se o pseudónimo, e antes de qualquer pedido de IA os nomes de alunos que a aplicação conhece são substituídos por designações genéricas.',
            },
            {
                icon: CalendarDays,
                title: 'Um ano letivo de cada vez',
                body: 'Turmas arquivadas continuam consultáveis e não contam para os limites do plano. O próximo ano começa limpo.',
            },
        ],
        steps: [
            {
                title: 'Crie o ano letivo',
                body: 'Períodos ou semestres, interrupções e feriados — importados do calendário da escola no plano Pro.',
            },
            {
                title: 'Importe ou inscreva os alunos',
                body: 'Da pauta ou um a um. A data de entrada de cada aluno é o que protege quem chega mais tarde.',
            },
            {
                title: 'Ligue ao perfil de avaliação',
                body: 'A turma passa a ser avaliada com os domínios, pesos e escala desse perfil.',
            },
        ],
        related: [
            {
                label: 'Avaliação de alunos',
                href: '/funcionalidades/avaliacao',
            },
            { label: 'Segurança e dados', href: '/seguranca' },
        ],
    },
    {
        slug: 'acompanhamento',
        eyebrow: 'Acompanhamento pedagógico',
        title: 'A turma inteira num ecrã.',
        titleAccent: 'Cada aluno, ao longo do ano.',
        lead: 'Quadro síntese por domínio e por período, estatística da turma, evolução de cada aluno. E o que o professor faz com isso — estratégias, medidas e registos — fica no processo do aluno, fora do cálculo.',
        photo: PHOTOS.board,
        screenshot: {
            src: '/images/landing/analysis.webp',
            alt: 'Quadro síntese de uma turma no Lapispro: por domínio, a média de cada período, a evolução, o acumulado e a menção na escala.',
            width: 1600,
            height: 800,
        },
        claim: 'Ver quem subiu, quem desceu e onde — antes da reunião, não depois.',
        benefits: [
            {
                icon: BarChart3,
                title: 'Quadro síntese',
                body: 'Por domínio: a média de cada período, a evolução face ao anterior, o acumulado e a menção na escala. Verde e vermelho dizem tendência, não nível.',
            },
            {
                icon: TrendingUp,
                title: 'Evolução do aluno',
                body: 'O percurso de um aluno ao longo dos períodos, domínio a domínio, com a autoavaliação ao lado quando existe.',
            },
            {
                icon: Route,
                title: 'Estratégias e medidas',
                body: 'A dificuldade, a estratégia adotada, o objetivo e a data de revisão. Registado no processo do aluno; nunca altera a classificação.',
            },
            {
                icon: Sparkles,
                title: 'IA que lê, não que decide',
                body: 'No plano Pro, a IA interpreta os resultados já calculados e sugere o próximo passo pedagógico. Com dados pseudonimizados, e sem tocar numa nota.',
            },
        ],
        steps: [
            {
                title: 'Avalie como sempre',
                body: 'O acompanhamento não pede registos a mais: parte da grelha que já preencheu.',
            },
            {
                title: 'Leia a turma',
                body: 'Quadro síntese e estatística por período — distribuição pela escala, taxa de sucesso, quem está por classificar.',
            },
            {
                title: 'Registe o que fez',
                body: 'Estratégias, medidas e observações, por aluno ou para a turma inteira, com data.',
            },
        ],
        related: [
            {
                label: 'Avaliação de alunos',
                href: '/funcionalidades/avaliacao',
            },
            {
                label: 'Relatórios e pautas',
                href: '/funcionalidades/relatorios',
            },
            {
                label: 'Grelha de avaliação por domínios: como montar',
                href: '/recursos/grelha-de-avaliacao-por-dominios',
            },
        ],
    },
    {
        slug: 'aulas-e-sumarios',
        eyebrow: 'Organização do trabalho docente',
        title: 'Planeie a semana, escreva o sumário.',
        titleAccent: 'O ano inteiro no mesmo sítio.',
        lead: 'O horário do professor, as aulas com sumário, as sequências reutilizáveis e a agenda do ano letivo — ao lado das turmas e das classificações, não noutra aplicação.',
        photo: PHOTOS.planning,
        screenshot: {
            src: '/images/landing/calendar.webp',
            alt: 'Calendário do ano letivo no Lapispro: o mês com os períodos, as interrupções e os acontecimentos marcados pelo professor.',
            width: 1600,
            height: 1017,
        },
        claim: 'O sumário como centro da aula — com notas, recursos e trabalho de casa no mesmo registo.',
        benefits: [
            {
                icon: Gauge,
                title: 'Horário do professor',
                body: 'A semana inteira num ecrã, montada à mão ou importada do horário que a escola já emitiu.',
            },
            {
                icon: NotebookPen,
                title: 'Aulas e sumários',
                body: 'Cada aula com o seu sumário, lembretes pessoais, recursos e trabalho de casa. O que é para os alunos e o que é só seu ficam separados.',
            },
            {
                icon: BookOpen,
                title: 'Sequências de aulas',
                body: 'Uma progressão escrita uma vez e aplicada a outra turma sem a escrever de novo.',
            },
            {
                icon: CalendarDays,
                title: 'Agenda do ano letivo',
                body: 'Períodos, interrupções e feriados no mesmo calendário onde marca o que é seu — em todos os planos.',
            },
        ],
        steps: [
            {
                title: 'Importe o horário',
                body: 'Ou monte-o à mão. Cada bloco fica ligado à turma e à disciplina.',
            },
            {
                title: 'Escreva o sumário na aula',
                body: 'A aula de hoje já está lá, com a turma certa. Só falta o que aconteceu.',
            },
            {
                title: 'Reutilize no ano seguinte',
                body: 'Sequências e planificações passam de um ano para o outro sem copiar e colar.',
            },
        ],
        related: [
            { label: 'Turmas e alunos', href: '/funcionalidades/turmas' },
            { label: 'Planos', href: '/planos' },
        ],
    },
    {
        slug: 'relatorios',
        eyebrow: 'Relatórios e pautas',
        title: 'O relatório parte do que já registou.',
        titleAccent: 'Já vem meio escrito.',
        lead: 'Relatórios de avaliação cujas secções partem do que já registou — resultados, classificações, estratégias. Pautas por período e quadro síntese exportáveis. Finalizar fixa o documento; corrigir depois deriva outro.',
        photo: PHOTOS.hands,
        screenshot: {
            src: '/images/landing/analysis.webp',
            alt: 'Quadro síntese exportável de uma turma no Lapispro.',
            width: 1600,
            height: 800,
        },
        claim: 'Do que está registado ao documento que a escola pede — sem recomeçar do zero.',
        benefits: [
            {
                icon: FileText,
                title: 'Relatórios a partir dos dados',
                body: 'As secções são compostas do que já existe. O professor edita, acrescenta e assina; não começa em branco.',
            },
            {
                icon: ClipboardCheck,
                title: 'Pautas por período',
                body: 'Só classificações decididas — confirmadas ou publicadas. Exportar em CSV ou imprimir, com ou sem os registos do professor.',
            },
            {
                icon: ShieldCheck,
                title: 'Finalizar fixa o documento',
                body: 'Um relatório finalizado não muda. Uma correção posterior cria outro, e o histórico guarda os dois.',
            },
            {
                icon: Sparkles,
                title: 'Redação apoiada por IA',
                body: 'No plano Pro, a IA aperfeiçoa a redação do que o Lapispro já compôs. Números e datas saem como marcadores e um guarda recusa o que voltar alterado.',
            },
        ],
        steps: [
            {
                title: 'Escolha o modelo',
                body: 'Modelos de relatório guardam a organização das secções para a próxima vez.',
            },
            {
                title: 'Reveja o que foi composto',
                body: 'Cada secção mostra de onde veio. O que não concorda, corrige.',
            },
            {
                title: 'Finalize e exporte',
                body: 'PDF para a escola, CSV para quem precisa dos números.',
            },
        ],
        related: [
            {
                label: 'Acompanhamento',
                href: '/funcionalidades/acompanhamento',
            },
            {
                label: 'Avaliação de alunos',
                href: '/funcionalidades/avaliacao',
            },
        ],
    },
    {
        slug: 'educacao-especial-e-inclusao',
        eyebrow: 'Educação Especial e Inclusão',
        title: 'Cada aluno acompanhado, com ou sem turma.',
        titleAccent: 'E uma equipa que trabalha em conjunto.',
        lead: 'Para docentes de Educação Especial, diretores de turma e professores que acompanham alunos com medidas de suporte à aprendizagem e à inclusão. Registe as medidas e as adaptações, defina objetivos, organize os apoios no horário e acompanhe a evolução — sem depender de uma turma e sem espalhar a informação por documentos soltos.',
        claim: 'O que cada profissional faz por um aluno, num único sítio — e só visível a quem o acompanha.',
        benefits: [
            {
                icon: Users,
                title: 'Alunos com ou sem turma',
                body: 'Acompanhe um aluno mesmo que não lhe dê aulas numa turma. A ficha junta identificação, turmas, potencialidades e interesses, medidas, objetivos e apoios.',
            },
            {
                icon: Route,
                title: 'Medidas e adaptações',
                body: 'Registe cada medida com fundamento, vigência, responsáveis e revisões. As adaptações curriculares e à avaliação aparecem a quem prepara um teste ou uma grelha, e o mapa de medidas da turma sai em PDF.',
            },
            {
                icon: TrendingUp,
                title: 'Objetivos com evolução',
                body: 'Objetivos individuais com situação inicial, resultado esperado, prazo e indicador, observações datadas e revisões — e continuação no ano seguinte.',
            },
            {
                icon: CalendarDays,
                title: 'Apoios e horários',
                body: 'Os apoios entram no horário, com participantes, modalidade e local. O horário do aluno mostra sobreposições como aviso, sem bloquear.',
            },
            {
                icon: NotebookPen,
                title: 'Diário de intervenção',
                body: 'Cada sessão regista presenças, o que foi feito e os próximos passos, ligada às medidas e aos objetivos. Exporta para Excel.',
            },
            {
                icon: ClipboardCheck,
                title: 'Responsabilidades claras',
                body: 'Apoio direto, coadjuvação, tutoria, direção de turma, coordenação do plano do aluno: cada profissional sabe o que lhe cabe, e a escola vê quem acompanha quem sem ver o conteúdo.',
            },
            {
                icon: BookOpen,
                title: 'Colaboração pedagógica',
                body: 'Uma caderneta partilhada com âmbitos de partilha, pedidos de colaboração aos colegas e sínteses de avaliação por aluno, em PDF ou Word.',
            },
            {
                icon: Lock,
                title: 'Dados protegidos',
                body: 'Os textos sensíveis ficam cifrados, quem não acompanha o aluno não os vê, e nada desta área é enviado à IA.',
            },
        ],
        framework: {
            title: 'Enquadramento legal português',
            body: 'Em Portugal, o catálogo de medidas segue o regime legal em vigor na data em que cada medida começa — o Decreto-Lei n.º 54/2018 e o regime que vigora a partir de 1 de janeiro de 2027 —, sem reclassificar o que já foi registado. As capacidades pedagógicas acima não dependem deste enquadramento.',
        },
        steps: [
            {
                title: 'Crie o acompanhamento',
                body: 'Indique o aluno, a sua responsabilidade e as datas. Com ou sem turma.',
            },
            {
                title: 'Registe medidas e objetivos',
                body: 'Fundamento, vigência, adaptações, objetivos e indicadores, revistos ao longo do ano.',
            },
            {
                title: 'Trabalhe em equipa',
                body: 'Apoios no horário, diário das sessões, caderneta partilhada e sínteses de avaliação.',
            },
        ],
        related: [
            {
                label: 'Acompanhamento pedagógico',
                href: '/funcionalidades/acompanhamento',
            },
            { label: 'Colaboração', href: '/funcionalidades/colaboracao' },
        ],
    },
    {
        slug: 'colaboracao',
        eyebrow: 'Colaboração',
        title: 'Trabalhar com colegas, sem perder o fio.',
        lead: 'Peça uma observação, uma consulta ou um apoio a um colega, combine um prazo e fique com o registo do que foi pedido e respondido. Partilhe a configuração de avaliação com quem ensina a mesma disciplina, e mantenha a continuidade quando um professor é substituído.',
        claim: 'Cada pedido tem um prazo, uma resposta e um rasto — sem conversas perdidas no email.',
        benefits: [
            {
                icon: ClipboardCheck,
                title: 'Pedidos com prazo e resposta',
                body: 'Observação, consulta, apoio, colaboração, apreciação de necessidades ou adaptações à avaliação: cada pedido tem estado, prazo e notas de seguimento.',
            },
            {
                icon: Users,
                title: 'Entre colegas, também em contas pessoais',
                body: 'Convide um colega por email ou por código e colabore diretamente, sem depender de uma conta da escola.',
            },
            {
                icon: Scale,
                title: 'Partilhar a configuração',
                body: 'Exporte escalas, disciplinas e perfis de avaliação para um colega importar, com pré-visualização antes de confirmar.',
            },
            {
                icon: Route,
                title: 'Continuidade na substituição',
                body: 'Numa escola, uma substituição tem início e fim, e quem regressa vê o que foi registado na sua ausência.',
            },
        ],
        steps: [
            {
                title: 'Prepare o pedido',
                body: 'Escolha o tipo, o colega e o prazo.',
            },
            {
                title: 'Acompanhe a resposta',
                body: 'Aceite, alternativa proposta ou respondido: o estado é sempre claro.',
            },
            {
                title: 'Feche com registo',
                body: 'O que foi pedido e respondido fica guardado para consulta.',
            },
        ],
        related: [
            {
                label: 'Educação Especial e Inclusão',
                href: '/funcionalidades/educacao-especial-e-inclusao',
            },
            { label: 'Turmas e alunos', href: '/funcionalidades/turmas' },
        ],
    },
    {
        slug: 'importar-e-exportar',
        eyebrow: 'Importar e exportar',
        title: 'Aproveite os ficheiros que já tem.',
        lead: 'O Lapispro lê os ficheiros que as plataformas da escola já exportam — sem ligação direta e sem pedir credenciais — e devolve os seus dados quando precisar deles, num formato que abre sem o Lapispro.',
        screenshot: {
            src: '/images/landing/roster.webp',
            alt: 'Lista de alunos importada no Lapispro, com número, nome e pseudónimo.',
            width: 1600,
            height: 1058,
        },
        claim: 'Nenhum valor é sobrescrito em silêncio, e uma célula vazia nunca vira zero.',
        benefits: [
            {
                icon: ClipboardCheck,
                title: 'Correções do Intuitivo',
                body: 'Importe a folha de notas exportada do Intuitivo, com os itens e as cotações, para um elemento de avaliação — como resultado global ou questão a questão.',
            },
            {
                icon: ListChecks,
                title: 'Grelha do INOVAR preenchida',
                body: 'Carregue a grelha de avaliação qualitativa exportada do INOVAR e receba o mesmo ficheiro com as menções preenchidas, depois de confirmar cada uma.',
            },
            {
                icon: Camera,
                title: 'Listas de turma e fotografias',
                body: 'A relação de turma em Excel e as fotografias em Word entram no mesmo passo.',
            },
            {
                icon: CalendarDays,
                title: 'Horário e calendário',
                body: 'O horário a partir do PDF da escola e o calendário do agrupamento a partir de Excel.',
            },
            {
                icon: Lock,
                title: 'Os seus dados, sempre seus',
                body: 'Exporte tudo num ZIP com Excel, JSON e os relatórios em PDF, e restaure uma cópia de segurança com pré-visualização.',
            },
            {
                icon: FileText,
                title: 'Para a reunião de avaliação',
                body: 'A pauta, o quadro síntese e as grelhas de cada elemento num pacote de Excel, pronto a levar.',
            },
        ],
        framework: {
            title: 'Integrações específicas de Portugal',
            body: 'O Intuitivo e o INOVAR são plataformas usadas nas escolas portuguesas. A importação de folhas de cálculo, a exportação dos dados e a cópia de segurança funcionam em qualquer contexto.',
        },
        steps: [
            {
                title: 'Exporte da outra plataforma',
                body: 'O ficheiro que já costuma descarregar.',
            },
            {
                title: 'Reveja a pré-visualização',
                body: 'Alunos associados, colunas reconhecidas e o que vai mudar.',
            },
            { title: 'Confirme', body: 'Só entra o que confirmou.' },
        ],
        related: [
            {
                label: 'Avaliação de alunos',
                href: '/funcionalidades/avaliacao',
            },
            {
                label: 'Relatórios e pautas',
                href: '/funcionalidades/relatorios',
            },
        ],
    },
];

export function featureFor(slug: string): Feature {
    const feature = FEATURES.find((candidate) => candidate.slug === slug);

    if (!feature) {
        throw new Error(`Funcionalidade desconhecida: ${slug}`);
    }

    return feature;
}

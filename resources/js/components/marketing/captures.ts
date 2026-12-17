/**
 * The real captures of the application used by the public pages, in one list.
 *
 * FICTIONAL DATA, REAL SCREENS. Every picture is the application running on an
 * isolated database with invented names — never a mock-up, never a real class.
 *
 * A NEW PICTURE GETS A NEW FILE NAME. The CDN keeps these for years, so
 * overwriting a file would leave visitors on the old one.
 */
export type Capture = {
    src: string;
    alt: string;
    width: number;
    height: number;
};

const capture = (
    file: string,
    width: number,
    height: number,
    alt: string,
): Capture => ({ src: `/images/landing/${file}.webp`, alt, width, height });

export const CAPTURES = {
    pauta: capture(
        'pauta',
        1600,
        787,
        'Pauta de avaliação de uma turma no Lapispro, com dados fictícios: resultado e apreciação por domínio, resultado global e nível por atribuir pelo professor.',
    ),
    grelha: capture(
        'grelha',
        1600,
        570,
        'Grelha de resultados de uma turma no Lapispro, com dados fictícios: média ponderada por domínio, proposta na escala e nível atribuído pelo professor.',
    ),
    perfil: capture(
        'perfil',
        1200,
        634,
        'Perfil de avaliação no Lapispro: os domínios da disciplina e a ponderação de cada um.',
    ),
    alunos: capture(
        'alunos',
        1600,
        986,
        'Lista de alunos no Lapispro, com dados fictícios: nome, pseudónimo, turma e estado da inscrição.',
    ),
    turma: capture(
        'roster',
        1600,
        1058,
        'Lista de alunos importada no Lapispro, com número, nome e pseudónimo.',
    ),
    quadroSintese: capture(
        'quadro-sintese',
        1600,
        685,
        'Quadro síntese de uma turma no Lapispro, com dados fictícios: resultado e apreciação de cada momento do ano, tendência e avaliação contínua.',
    ),
    estatistica: capture(
        'estatistica',
        1200,
        669,
        'Acompanhamento da turma no Lapispro: média acumulada, taxa de sucesso, alunos com resultado e evolução entre períodos.',
    ),
    aulas: capture(
        'aulas',
        1600,
        879,
        'Aulas e sumários no Lapispro: a semana do professor, com o sumário e o número da lição de cada aula.',
    ),
    horario: capture(
        'horario',
        1200,
        594,
        'Horário do professor no Lapispro: as aulas das várias turmas na mesma semana.',
    ),
    relatorio: capture(
        'relatorio',
        1200,
        888,
        'Criação de um relatório no Lapispro: escolha do tipo, da turma e do período.',
    ),
    apoios: capture(
        'apoios',
        1600,
        1061,
        'Horários e apoios em Educação Especial e Inclusão no Lapispro, com dados fictícios: apoios individuais e em grupo ao longo da semana.',
    ),
    objetivo: capture(
        'objetivo',
        1200,
        1058,
        'Objetivo individual de um aluno fictício no Lapispro: situação inicial, resultado pretendido, estratégias e evolução da autonomia ao longo do tempo.',
    ),
    pedidos: capture(
        'pedidos',
        1500,
        1100,
        'Pedidos de colaboração recebidos no Lapispro, com dados fictícios: um à espera de resposta e outro já aceite.',
    ),
    pedido: capture(
        'pedido',
        1200,
        649,
        'Pedido de colaboração aceite no Lapispro, com dados fictícios: finalidade, observações e estratégias já tentadas.',
    ),
} as const;

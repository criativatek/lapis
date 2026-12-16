export type TextSegment = {
    text: string;
    href?: string;
    strong?: boolean;
};

export type ParagraphBlock = { type: 'paragraph'; content: TextSegment[] };
export type ListBlock = { type: 'list'; items: TextSegment[][] };
export type TableBlock = {
    type: 'table';
    headers: string[];
    rows: string[][];
};
export type FormulaBlock = { type: 'formula'; content: TextSegment[] };

export type Block = ParagraphBlock | ListBlock | TableBlock | FormulaBlock;

export type Guide = {
    slug: string;
    title: string;
    description: string;
    h1: string;
    lead: string;
    summary: string;
    published: '2026-12-16';
    reviewed: '2026-12-16';
    sections: readonly {
        heading: string;
        blocks: readonly Block[];
        lapispro?: boolean;
    }[];
};

const text = (value: string, strong = false): TextSegment => ({
    text: value,
    ...(strong ? { strong: true } : {}),
});

const link = (value: string, href: string): TextSegment => ({
    text: value,
    href,
});

const paragraph = (...content: TextSegment[]): ParagraphBlock => ({
    type: 'paragraph',
    content,
});

const formula = (...content: TextSegment[]): FormulaBlock => ({
    type: 'formula',
    content,
});

export const GUIDES: readonly Guide[] = [
    {
        slug: 'calcular-classificacao-com-ponderacoes',
        title: 'Como calcular a classificação com critérios e ponderações',
        description:
            'Exemplo passo a passo: média ponderada por elemento e por domínio, conversão para níveis de 1 a 5 ou para 0 a 20, e os erros mais comuns nas folhas de cálculo.',
        h1: 'Como calcular uma classificação com critérios e ponderações',
        lead: 'A classificação de um período parte de duas decisões da escola: que domínios se avaliam e quanto pesa cada um. O resto é aritmética, mas aritmética que se engana com facilidade. Este guia faz o cálculo completo para um aluno, do teste ao nível final.',
        summary:
            'A classificação de um período parte de duas decisões da escola: que domínios se avaliam e quanto pesa cada um.',
        published: '2026-12-16',
        reviewed: '2026-12-16',
        sections: [
            {
                heading: '1. Antes das contas: o que a escola definiu',
                blocks: [
                    paragraph(
                        text(
                            'Os critérios de avaliação definem, para cada disciplina e ano, os ',
                        ),
                        text('domínios', true),
                        text(
                            ' (por exemplo, Leitura, Escrita, Oralidade e Gramática) e o ',
                        ),
                        text('peso', true),
                        text(
                            ' de cada um na classificação. Em muitas escolas portuguesas são aprovados pelo conselho pedagógico; noutros sistemas, pelo departamento ou pela direção. O cálculo tem de os seguir à letra, por isso convém tê-los à mão.',
                        ),
                    ),
                    paragraph(
                        text('Dentro de cada domínio, o professor decide que '),
                        text('elementos de avaliação', true),
                        text(
                            ' usa (testes, trabalhos, apresentações, fichas) e quanto pesa cada um nesse domínio.',
                        ),
                    ),
                ],
            },
            {
                heading: '2. O exemplo',
                blocks: [
                    paragraph(
                        text(
                            'Português, 7.º ano, 1.º período. Os critérios da escola:',
                        ),
                    ),
                    {
                        type: 'table',
                        headers: ['Domínio', 'Peso'],
                        rows: [
                            ['Leitura', '30 %'],
                            ['Escrita', '30 %'],
                            ['Oralidade', '20 %'],
                            ['Gramática', '20 %'],
                        ],
                    },
                    paragraph(
                        text(
                            'Resultados de um aluno (todos convertidos em percentagem):',
                        ),
                    ),
                    {
                        type: 'table',
                        headers: [
                            'Domínio',
                            'Elemento',
                            'Peso no domínio',
                            'Resultado',
                        ],
                        rows: [
                            ['Leitura', 'Teste de compreensão', '70 %', '72 %'],
                            ['Leitura', 'Ficha de leitura', '30 %', '85 %'],
                            ['Escrita', 'Texto de opinião', '50 %', '64 %'],
                            ['Escrita', 'Texto narrativo', '50 %', '78 %'],
                            ['Oralidade', 'Apresentação oral', '100 %', '80 %'],
                            [
                                'Gramática',
                                'Teste de gramática',
                                '100 %',
                                '58 %',
                            ],
                        ],
                    },
                ],
            },
            {
                heading: '3. Primeiro, a média de cada domínio',
                blocks: [
                    paragraph(
                        text(
                            'Multiplica-se cada resultado pelo seu peso no domínio e somam-se os produtos:',
                        ),
                    ),
                    {
                        type: 'list',
                        items: [
                            [
                                text('Leitura:', true),
                                text(' 0,70 × 72 + 0,30 × 85 = 50,4 + 25,5 = '),
                                text('75,9 %', true),
                            ],
                            [
                                text('Escrita:', true),
                                text(' 0,50 × 64 + 0,50 × 78 = 32 + 39 = '),
                                text('71,0 %', true),
                            ],
                            [
                                text('Oralidade:', true),
                                text(' '),
                                text('80,0 %', true),
                            ],
                            [
                                text('Gramática:', true),
                                text(' '),
                                text('58,0 %', true),
                            ],
                        ],
                    },
                ],
            },
            {
                heading: '4. Depois, a média ponderada dos domínios',
                blocks: [
                    paragraph(
                        text('O mesmo gesto, agora com os pesos da escola:'),
                    ),
                    formula(
                        text(
                            '0,30 × 75,9 + 0,30 × 71,0 + 0,20 × 80,0 + 0,20 × 58,0 = 22,77 + 21,30 + 16,00 + 11,60 = ',
                        ),
                        text('71,67 %', true),
                    ),
                ],
            },
            {
                heading: '5. Por fim, a escala',
                blocks: [
                    paragraph(
                        text(
                            'A percentagem ainda não é a classificação: falta convertê-la para a escala que a escola usa. Um exemplo comum no ensino básico em Portugal (confirme sempre a tabela da sua escola):',
                        ),
                    ),
                    {
                        type: 'table',
                        headers: ['Percentagem', 'Nível'],
                        rows: [
                            ['0 – 19 %', '1'],
                            ['20 – 49 %', '2'],
                            ['50 – 69 %', '3'],
                            ['70 – 89 %', '4'],
                            ['90 – 100 %', '5'],
                        ],
                    },
                    paragraph(
                        text('Com 71,67 %, a proposta é o '),
                        text('nível 4', true),
                        text(
                            '. Numa escala de 0 a 20, a mesma percentagem dá 14,3, ou seja ',
                        ),
                        text('14 valores', true),
                        text(' com a regra de arredondamento habitual.'),
                    ),
                ],
            },
            {
                heading: '6. Os erros mais comuns',
                blocks: [
                    {
                        type: 'list',
                        items: [
                            [
                                text('Arredondar a meio do caminho.', true),
                                text(
                                    ' Se arredondar cada domínio antes da média final (76, 71, 80, 58), o resultado muda. Arredonde só no fim, e só se a escola o pedir antes da conversão.',
                                ),
                            ],
                            [
                                text('Pesos que não somam 100 %.', true),
                                text(
                                    ' Basta um domínio a 25 % em vez de 20 % para todas as classificações da turma saírem enviesadas. Confirme a soma em cada domínio e no total.',
                                ),
                            ],
                            [
                                text(
                                    'Cotações diferentes tratadas como iguais.',
                                    true,
                                ),
                                text(
                                    ' Um teste cotado para 100 pontos e uma ficha cotada para 20 só se comparam depois de convertidos em percentagem.',
                                ),
                            ],
                            [
                                text(
                                    'Uma célula vazia a contar como zero.',
                                    true,
                                ),
                                text(
                                    ' É o erro mais caro; tem um guia próprio: ',
                                ),
                                link(
                                    'Avaliação em falta não é zero',
                                    '/recursos/avaliacao-em-falta-nao-e-zero',
                                ),
                                text('.'),
                            ],
                            [
                                text(
                                    'Confundir o cálculo com a decisão.',
                                    true,
                                ),
                                text(
                                    ' A média é uma proposta. A classificação é um juízo do professor, que conhece o percurso do aluno, e pode — com fundamento — afastar-se da proposta.',
                                ),
                            ],
                        ],
                    },
                ],
            },
            {
                heading: 'Como o Lapispro faz isto',
                lapispro: true,
                blocks: [
                    paragraph(
                        text(
                            'No Lapispro, os domínios, os pesos e a escala ficam no perfil de avaliação da disciplina. Cada elemento entra na grelha com o seu peso e o cálculo aparece explicado, aluno a aluno, até à proposta na escala. O professor confirma, corrige ou descarta: nenhuma classificação é atribuída sozinha. Ver ',
                        ),
                        link(
                            'Avaliação de alunos',
                            '/funcionalidades/avaliacao',
                        ),
                        text('.'),
                    ),
                ],
            },
        ],
    },
    {
        slug: 'avaliacao-em-falta-nao-e-zero',
        title: 'Avaliação em falta não é zero: como tratar elementos',
        description:
            'Faltas a testes, elementos por realizar, «não aplicável» e alunos que chegam a meio do período: como cada caso muda a média e como evitar um zero que ninguém deu.',
        h1: 'Avaliação em falta não é zero',
        lead: 'Uma célula vazia numa grelha pode querer dizer muitas coisas: o teste ainda não foi corrigido, o aluno faltou com justificação, entrou na turma depois, ou aquele critério não se lhe aplica. Nenhuma delas é um zero — mas é assim que muitas folhas de cálculo a tratam.',
        summary:
            'Uma célula vazia numa grelha pode querer dizer muitas coisas: o teste ainda não foi corrigido, o aluno faltou com justificação, entrou na turma depois, ou aquele critério não se lhe aplica.',
        published: '2026-12-16',
        reviewed: '2026-12-16',
        sections: [
            {
                heading: '1. Cinco situações diferentes',
                blocks: [
                    {
                        type: 'table',
                        headers: [
                            'Situação',
                            'O que significa',
                            'Entra no cálculo?',
                        ],
                        rows: [
                            [
                                'Classificação de zero',
                                'O aluno fez e obteve zero',
                                'Sim, como zero',
                            ],
                            [
                                'Por realizar ou por corrigir',
                                'Ainda não há resultado',
                                'Não, por agora',
                            ],
                            [
                                'Falta justificada',
                                'O aluno não pôde fazer',
                                'Não, ou é reposto',
                            ],
                            [
                                'Não aplicável',
                                'O elemento ou critério não se aplica a este aluno',
                                'Não',
                            ],
                            [
                                'Entrada a meio do período',
                                'O elemento é anterior à chegada do aluno',
                                'Não',
                            ],
                        ],
                    },
                    paragraph(
                        text(
                            'Só a primeira é um zero. Quando os critérios da escola preveem uma consequência para uma falta injustificada, essa consequência deve ser uma decisão registada como tal, não o efeito acidental de uma célula vazia.',
                        ),
                    ),
                ],
            },
            {
                heading: '2. O impacto numa média',
                blocks: [
                    paragraph(
                        text(
                            'Um aluno com três elementos no período: Teste 1 (peso 40 %) com 80 %, Teste 2 (peso 40 %) a que faltou com justificação, Trabalho (peso 20 %) com 70 %.',
                        ),
                    ),
                    {
                        type: 'list',
                        items: [
                            [
                                text(
                                    'Se a célula vazia contar como zero:',
                                    true,
                                ),
                                text(
                                    ' 0,40 × 80 + 0,40 × 0 + 0,20 × 70 = 32 + 0 + 14 = ',
                                ),
                                text('46 %', true),
                                text(' — uma classificação negativa.'),
                            ],
                            [
                                text('Se o elemento ficar de fora', true),
                                text(
                                    ', os pesos que restam redistribuem-se: (0,40 × 80 + 0,20 × 70) ÷ 0,60 = 46 ÷ 0,60 = ',
                                ),
                                text('76,7 %', true),
                                text('.'),
                            ],
                        ],
                    },
                    paragraph(
                        text(
                            'A diferença entre um nível 2 e um nível 4 está numa célula que ninguém preencheu.',
                        ),
                    ),
                ],
            },
            {
                heading: '3. A armadilha das folhas de cálculo',
                blocks: [
                    paragraph(
                        text('Em Excel ou Google Sheets, a função '),
                        text('MÉDIA', true),
                        text(' ignora células vazias, mas '),
                        text('SOMARPRODUTO', true),
                        text(
                            ' — a mais usada para médias ponderadas — trata-as como zero. Se usar SOMARPRODUTO, divida pela soma dos pesos dos elementos que têm resultado, e não por 100 %. E nunca use o zero para dizer «falta».',
                        ),
                    ),
                ],
            },
            {
                heading: '4. «Não aplicável» também sai do denominador',
                blocks: [
                    paragraph(
                        text(
                            'Quando um critério ou uma questão não se aplica a um aluno — por exemplo, por uma adaptação ao processo de avaliação —, o resultado deve usar apenas o que era avaliável para ele. Retirar a questão do numerador e deixá-la no denominador é, de novo, um zero escondido.',
                        ),
                    ),
                ],
            },
            {
                heading: '5. Quem chega tarde',
                blocks: [
                    paragraph(
                        text(
                            'Um aluno que entra na turma em novembro não fez o teste de outubro. Avaliá-lo com esse teste a zero penaliza-o por uma mudança de escola. O justo é calcular a média só com os elementos em que podia participar e, se a escola o previr, acrescentar um elemento de recuperação.',
                        ),
                    ),
                ],
            },
            {
                heading: '6. Uma regra simples',
                blocks: [
                    paragraph(
                        text('Cada célula deve dizer '),
                        text('o que aconteceu', true),
                        text(
                            ', e não apenas um número. Um resultado, «por realizar», «faltou», «não aplicável» — e só o primeiro entra nas contas.',
                        ),
                    ),
                ],
            },
            {
                heading: 'Como o Lapispro faz isto',
                lapispro: true,
                blocks: [
                    paragraph(
                        text(
                            'Na grelha do Lapispro, cada célula tem um estado: resultado, por avaliar, falta, não aplicável e outros. Só os resultados entram no cálculo, e um aluno que chega a meio do período é avaliado apenas com os elementos em que podia participar. Ver ',
                        ),
                        link(
                            'Avaliação de alunos',
                            '/funcionalidades/avaliacao',
                        ),
                        text('.'),
                    ),
                ],
            },
        ],
    },
    {
        slug: 'grelha-de-avaliacao-por-dominios',
        title: 'Grelha de avaliação por domínios: como montar',
        description:
            'Dos critérios da escola à grelha da turma: domínios e pesos, elementos de avaliação, descritores por nível e as verificações que evitam surpresas no fim do período.',
        h1: 'Grelha de avaliação por domínios: como montar',
        lead: 'Uma boa grelha poupa horas no fim do período e evita discussões difíceis com alunos e famílias. Este guia mostra como passar dos critérios de avaliação da escola para uma grelha de turma que se preenche ao longo do período e se explica sozinha.',
        summary:
            'Uma boa grelha poupa horas no fim do período e evita discussões difíceis com alunos e famílias.',
        published: '2026-12-16',
        reviewed: '2026-12-16',
        sections: [
            {
                heading: '1. Comece pelos critérios, não pela folha',
                blocks: [
                    paragraph(
                        text(
                            'Antes de abrir qualquer ficheiro, tenha à frente os critérios de avaliação da disciplina e do ano: os domínios, o peso de cada um e, se existirem, os descritores de desempenho por nível. A grelha é a tradução desses critérios, não uma alternativa a eles.',
                        ),
                    ),
                ],
            },
            {
                heading: '2. Domínios e pesos',
                blocks: [
                    paragraph(
                        text(
                            'Liste os domínios com os nomes exatos que a escola usa e o peso de cada um. Confirme que somam 100 %.',
                        ),
                    ),
                    {
                        type: 'table',
                        headers: ['Domínio', 'Peso'],
                        rows: [
                            ['Compreensão oral', '15 %'],
                            ['Leitura', '25 %'],
                            ['Escrita', '30 %'],
                            ['Gramática', '15 %'],
                            ['Interação e produção oral', '15 %'],
                        ],
                    },
                ],
            },
            {
                heading: '3. Elementos de avaliação para cada domínio',
                blocks: [
                    paragraph(
                        text(
                            'Planeie, para o período, que elementos alimentam cada domínio. Algumas regras práticas:',
                        ),
                    ),
                    {
                        type: 'list',
                        items: [
                            [
                                text(
                                    'Pelo menos dois elementos por domínio',
                                    true,
                                ),
                                text(
                                    ', sempre que possível: um único elemento faz de um mau dia uma classificação.',
                                ),
                            ],
                            [
                                text(
                                    'Um instrumento pode alimentar vários domínios.',
                                    true,
                                ),
                                text(
                                    ' Num teste, as questões de leitura contam para Leitura e as de gramática para Gramática. Registe o resultado por domínio, não só o total.',
                                ),
                            ],
                            [
                                text('Pesos dentro do domínio', true),
                                text(
                                    ' explícitos: o teste vale 60 % da Leitura e a ficha 40 %, por exemplo.',
                                ),
                            ],
                        ],
                    },
                ],
            },
            {
                heading: '4. A escala e os descritores',
                blocks: [
                    paragraph(
                        text(
                            'Defina a escala final (1 a 5, 0 a 20, menções qualitativas) e a tabela de conversão a partir da percentagem. Se a escola tiver descritores por nível — o que caracteriza um desempenho de nível 3 ou de nível 4 em Escrita —, junte-os à grelha: ajudam a corrigir com consistência e a explicar a classificação.',
                        ),
                    ),
                ],
            },
            {
                heading: '5. O que fica fora do cálculo',
                blocks: [
                    paragraph(
                        text(
                            'Nem tudo o que se regista entra na média. Observações de aula, registos de avaliação formativa, estratégias combinadas com o aluno: são informação valiosa para a decisão e para o relatório, mas não devem diluir-se num número. Mantenha-os numa área própria, ligada ao aluno.',
                        ),
                    ),
                ],
            },
            {
                heading: '6. Verificações antes de começar o período',
                blocks: [
                    {
                        type: 'list',
                        items: [
                            [
                                text(
                                    'Os pesos dos domínios somam 100 %? E os pesos dentro de cada domínio?',
                                ),
                            ],
                            [
                                text(
                                    'Todos os domínios têm elementos previstos no período?',
                                ),
                            ],
                            [
                                text(
                                    'A grelha distingue uma célula vazia de um zero? (Ver ',
                                ),
                                link(
                                    'Avaliação em falta não é zero',
                                    '/recursos/avaliacao-em-falta-nao-e-zero',
                                ),
                                text('.)'),
                            ],
                            [
                                text(
                                    'O arredondamento acontece só no fim? (Ver ',
                                ),
                                link(
                                    'Como calcular uma classificação com critérios e ponderações',
                                    '/recursos/calcular-classificacao-com-ponderacoes',
                                ),
                                text('.)'),
                            ],
                            [
                                text(
                                    'Consegue explicar a um encarregado de educação, linha a linha, como chegou à proposta?',
                                ),
                            ],
                        ],
                    },
                ],
            },
            {
                heading: 'Como o Lapispro faz isto',
                lapispro: true,
                blocks: [
                    paragraph(
                        text(
                            'No Lapispro, os domínios, os pesos e a escala ficam num perfil de avaliação que se reutiliza de um ano para o outro. Cada elemento de avaliação indica os domínios que alimenta, a grelha da turma preenche-se pelo teclado e os registos de acompanhamento ficam fora do cálculo, ao lado do aluno. Ver ',
                        ),
                        link(
                            'Avaliação de alunos',
                            '/funcionalidades/avaliacao',
                        ),
                        text(' e '),
                        link(
                            'Acompanhamento pedagógico',
                            '/funcionalidades/acompanhamento',
                        ),
                        text('.'),
                    ),
                ],
            },
        ],
    },
];

export function guideFor(slug: string): Guide {
    const guide = GUIDES.find((candidate) => candidate.slug === slug);

    if (!guide) {
        throw new Error(`Guia desconhecido: ${slug}`);
    }

    return guide;
}

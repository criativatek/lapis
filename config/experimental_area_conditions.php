<?php

/*
|--------------------------------------------------------------------------
| Condições específicas das áreas experimentais
|--------------------------------------------------------------------------
|
| O ÚNICO sítio onde o texto vive, por área: o ecrã do pedido mostra os `items`, a página pública
| (`/condicoes-educacao-especial`) mostra as `sections`, e o registo das aceitações e a auditoria
| guardam a `version` que cada pessoa aceitou. Mudar QUALQUER texto obriga a mudar a `version` — e
| volta a pedir a aceitação a quem adira depois. Uma mudança dos Termos, da Política ou do Acordo
| NÃO invalida uma aceitação já feita: só conta a versão destas condições.
|
| `:until` é o último dia da experimentação, lido da configuração da área
| (`lapis.experimental_areas.<área>.until`). Sem data, o texto não escreve nenhuma: sai o
| parêntese `(até :until)` e a frase fica sem prazo. Nenhum prazo aqui é inventado: os únicos
| números são os que a decisão aprovada fixa.
|
| A declaração de responsabilidade faz parte das condições (a mesma caixa única) e escreve-se UMA
| vez: o ecrã da adesão mostra-a num bloco próprio, com título, junto à caixa (não como mais um
| ponto do resumo), e a página pública numa secção. Tem um identificador estável,
| `responsibility_declaration` (a chave da área e o `id` da secção, que o texto mostrado e guardado
| não inclui), para um dia poder dar lugar a uma remissão para a mesma declaração nos Termos sem
| perder de vista as aceitações já feitas desta versão.
|
*/

$declaration = 'Declaro que exerço a minha atividade no âmbito das minhas funções profissionais e que disponho de legitimidade e das autorizações necessárias para tratar os dados pessoais que introduzir nesta área. Comprometo-me a cumprir a legislação de proteção de dados, as orientações e normas da instituição em que exerço funções, quando aplicáveis (ou, quando exerço por conta própria, as obrigações profissionais que se me aplicam), e os deveres de confidencialidade; a introduzir apenas os dados adequados, pertinentes e necessários ao acompanhamento pedagógico; e a utilizar a informação no âmbito das minhas competências e autorizações.';

return [
    'accompaniment' => [
        'version' => 'educacao-especial-experimental-3',

        'responsibility_declaration' => $declaration,

        'title' => 'Condições específicas da experimentação da Educação Especial e Inclusão',

        'items' => [
            ['title' => 'É gratuita durante a experimentação', 'body' => '(até :until). Não pede cartão, não há pagamento e não há cobrança automática no fim.'],
            ['title' => 'A adesão é voluntária.', 'body' => 'Só começa quando pede ou ativa o acesso e aceita estas condições. Não muda o seu plano e não consome o período experimental do Pro.'],
            ['title' => 'Depois da experimentação.', 'body' => 'A área passa a estar incluída nos planos Pro e Institucional, sem suplemento. Avisamos na aplicação com pelo menos 30 dias de antecedência antes de qualquer mudança.'],
            ['title' => 'O seu trabalho fica preservado.', 'body' => 'Quando a experimentação termina, nada é apagado por esse motivo: pode consultar o que registou e exportá-lo em Configurações › Perfil, «Exportar os meus dados».'],
            ['title' => 'Sem inteligência artificial.', 'body' => 'A inteligência artificial não é usada no acompanhamento especializado.'],
            ['title' => 'Os dados dos alunos.', 'body' => 'Não registe diagnósticos, relatórios clínicos nem dados de saúde, e dê acesso apenas a profissionais autorizados. Nas sessões de suporte técnico, o conteúdo desta área não é mostrado nem alterado.'],
            ['title' => 'Documentos que se aplicam.', 'body' => 'Estas condições complementam a Política de Privacidade e o Acordo de Tratamento de Dados em vigor.'],
        ],

        'acceptance' => 'Li e aceito as condições específicas da experimentação da Educação Especial e Inclusão e a declaração de responsabilidade.',

        'intro' => 'Estas condições aplicam-se a quem adere, por aceitação expressa, à experimentação da área de Educação Especial e Inclusão do Lapispro. Complementam os Termos de Utilização, a Política de Privacidade e o Acordo de Tratamento de Dados, que continuam a valer em tudo o que aqui não se diz.',

        'sections' => [
            [
                'heading' => 'Como se aplicam',
                'body' => [
                    'A adesão é voluntária. Aplicam-se a si a partir do momento em que as aceita, ao pedir ou ativar o acesso experimental; ficam registadas a versão e a data. Não há aceitação automática, pré-selecionada nem retroativa.',
                    'Quem não adere não é abrangido, e o seu plano continua exatamente como está.',
                ],
            ],
            [
                'heading' => 'Experimentação gratuita',
                'body' => [
                    'A experimentação é gratuita (até :until). Não pede cartão nem outro meio de pagamento, e não há cobrança automática no fim.',
                    'Não consome o período experimental do plano Pro, e não altera o seu plano, os seus códigos nem outros acessos que já tenha.',
                ],
            ],
            [
                'heading' => 'Depois da experimentação',
                'body' => [
                    'A área passa a estar incluída nos planos Pro e Institucional, sem suplemento.',
                    'Antes de qualquer mudança destas condições, avisamos na aplicação com pelo menos 30 dias de antecedência.',
                    'O seu trabalho fica preservado: quando a experimentação termina, nada é apagado por esse motivo. Pode consultar o que registou e exportá-lo em Configurações › Perfil, «Exportar os meus dados».',
                ],
            ],
            [
                'heading' => 'Inteligência artificial',
                'body' => [
                    'A inteligência artificial não é usada no acompanhamento especializado.',
                ],
            ],
            [
                'id' => 'responsibility_declaration',
                'heading' => 'Declaração de responsabilidade',
                'body' => [
                    'Quem adere faz esta declaração, que fica registada com a aceitação destas condições:',
                    '«'.$declaration.'»',
                ],
            ],
            [
                'heading' => 'O que lhe cabe a si',
                'body' => [
                    'Dê acesso apenas a profissionais autorizados a conhecer o acompanhamento.',
                    'Registe só o necessário, sem diagnósticos, relatórios clínicos nem dados de saúde: o acompanhamento pedagógico não precisa deles.',
                    'Nas sessões de suporte técnico, o conteúdo desta área não é mostrado nem alterado. O acesso técnico segue o Acordo de Tratamento de Dados.',
                ],
            ],
            [
                'heading' => 'Privacidade e tratamento de dados',
                'body' => [
                    'Em tudo o que aqui não se diz, valem a Política de Privacidade e o Acordo de Tratamento de Dados em vigor, incluindo a segurança, os subcontratantes, as violações de dados e os direitos dos titulares.',
                ],
            ],
        ],
    ],
];

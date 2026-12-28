<?php

// resources/help/articles/ai.followup.php
//
// «Síntese de acompanhamento com IA» — a leitura da Evolução de um aluno.
//
// A síntese com IA está fechada no código (`AiUseCase::exclusion()`): este artigo
// diz que não está disponível e não descreve botões nem secções que o professor
// não vai encontrar. O assistente de ajuda responde a partir dele.

return [
    'title' => 'Síntese de acompanhamento de um aluno com IA',
    'summary' => 'A síntese de acompanhamento com IA não está disponível nesta fase. O que a Evolução de um aluno mostra sem IA.',
    'category' => 'Acompanhamento',
    'order' => 30,
    'content' => [
        'A síntese de acompanhamento com inteligência artificial não está disponível nesta fase. Na página de Evolução de um aluno não vai encontrar essa secção nem um botão para a pedir.',
        'O resto da página funciona na mesma, sem IA. As secções «Factos a assinalar» e «Pontos fortes» são calculadas pelo Lapispro a partir do que registou, e continuam ao lado dos resultados, dos registos e das intervenções.',
        'Para juntar tudo num documento, use os relatórios e escreva a sua própria leitura do percurso do aluno.',
        'As decisões pedagógicas continuam a ser do professor.',
    ],
    'keywords' => ['acompanhamento', 'síntese', 'evolução', 'aluno', 'ia', 'inteligência artificial', 'percurso', 'conversa', 'tendência'],
    'related' => ['ai.strategies', 'ai.privacy', 'ai.limits'],
    'contexts' => ['student-progress.student'],
];

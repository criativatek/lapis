<?php

// resources/help/articles/instruments.descriptors.php
//
// P8.2 (D2) — a biblioteca pessoal de descritores. Confirmado em
// App\Http\Controllers\DescriptorLibraryController (rotas 'descriptors.*', módulo
// instruments), resources/js/components/instruments/DescriptorPicker.vue (o seletor
// no editor da observação de um aluno) e App\Services\Assessment\Descriptors\DescriptorTextGuard.

return [
    'title' => 'Descritores: escrever uma vez, escolher com um toque',
    'summary' => 'Guardar aprendizagens consolidadas, dificuldades e orientações para as acrescentar, com um toque, às observações dos alunos nos elementos de avaliação.',
    'category' => 'Avaliação',
    'order' => 27,
    'content' => [
        'Um descritor é um texto curto que serve para vários alunos, como «Interpreta enunciados com várias etapas». Há três tipos: aprendizagens consolidadas, dificuldades e orientações. A biblioteca é pessoal e serve qualquer turma.',
        'Para usar um descritor, abra a observação de um aluno na grelha de correção (o ícone junto ao nome) ou no separador «Comentários», e toque em «Descritores». Um toque acrescenta o texto, tal como está na biblioteca, numa linha própria; outro toque no mesmo tira-o. Nada fica gravado até escolher «Guardar». Também pode criar um descritor novo ali mesmo, em «Novo descritor».',
        'Em «Descritores» cria, altera, arquiva e reativa os seus descritores. Alterar ou arquivar um descritor não muda as observações onde já foi usado: o texto foi copiado para elas. Arquivar nunca apaga. Cada pessoa pode ter até 500 descritores ativos.',
        'Um descritor não deve ter nomes nem dados de alunos. A aplicação recusa um texto com o nome de um aluno das suas turmas escrito com maiúscula. Se a palavra coincidir com um nome mas estiver em minúsculas (por exemplo, «clara»), pede que confirme que não se refere a um aluno. Esta verificação é uma ajuda: não reconhece alcunhas nem nomes de alunos de outras turmas.',
        'Numa escola, pode partilhar um descritor com os colegas, que o veem no seletor sem o poder alterar. Ao partilhar, qualquer coincidência com o nome de um aluno impede a partilha. Numa conta pessoal não há com quem partilhar.',
        'Os seus descritores entram na cópia de segurança pessoal e voltam, privados, quando a restaura na mesma conta.',
    ],
    'keywords' => ['descritores', 'descritor', 'biblioteca de descritores', 'comentário do aluno', 'observação do aluno', 'aprendizagens consolidadas', 'dificuldades', 'orientações', 'feedback', 'seleção rápida'],
    'related' => ['instruments.create', 'results.record'],
    'contexts' => ['descriptors.index', 'instruments.comments'],
    'action' => ['label' => 'Abrir «Descritores»', 'href' => '/descritores'],
];

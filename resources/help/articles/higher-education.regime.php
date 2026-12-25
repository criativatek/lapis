<?php

// resources/help/articles/higher-education.regime.php
//
// Confirmado em App\Domain\HigherEducation\RegimeTemplate (os dois modelos e os seus valores),
// App\Actions\HigherEducation\SaveHigherEducationRegime (o que fica bloqueado depois de haver
// classificações; conflito de revisão).

return [
    'title' => 'Regime de avaliação de uma unidade curricular',
    'summary' => 'Os dois modelos de partida, o que se pode ajustar e o que deixa de se poder alterar.',
    'category' => 'Ensino Superior',
    'audience' => 'higher_education',
    'order' => 20,
    'content' => [
        'O regime diz quantas provas há, quanto pesa cada uma, os mínimos e a nota de aprovação. No Ensino Superior corresponde ao que as fichas das unidades curriculares costumam chamar «métodos de avaliação».',
        'O modelo «Duas provas escritas» tem duas provas de 50%, sem mínimo por prova e sem acréscimo de melhoria, com média mínima de 9,50 e nota mínima de 9,50 em 20 no exame.',
        'O modelo «Duas provas com mínimos e acréscimo de melhoria» tem duas provas de 50% com mínimo de 8 em 20, pontos de carteira até 5, acréscimo de melhoria até 1,50, média mínima de 9,50 e nota mínima de 9,50 em 20 no exame.',
        'Um modelo é só um ponto de partida: confirme cada valor na ficha da unidade, ajuste o que for preciso e carregue em «Guardar regime». Nenhum modelo se aplica sozinho.',
        'Depois de haver classificações registadas, só se podem alterar designações e critérios pedagógicos. Os pesos, os mínimos, os limites e o número de provas ficam fixos, por isso confirme o regime antes de lançar a primeira nota.',
    ],
    'keywords' => ['regime de avaliação', 'métodos de avaliação', 'modelo', 'mínimos', 'peso', 'acréscimo de melhoria', 'carteira', 'ensino superior'],
    'related' => ['higher-education.getting-started', 'higher-education.grades'],
    'contexts' => [],
];

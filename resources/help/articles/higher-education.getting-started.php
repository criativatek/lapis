<?php

// resources/help/articles/higher-education.getting-started.php
//
// Primeiro contacto do Ensino Superior. Confirmado em routes/web.php (grupo `/superior`),
// HigherEducationController e pages/higher-education/Index.vue. `audience` = só aparece no
// contexto do Ensino Superior (ver HelpCenter).

return [
    'title' => 'Começar no Ensino Superior',
    'summary' => 'Do ano letivo à primeira unidade curricular, e como voltar ao ensino básico e secundário.',
    'category' => 'Ensino Superior',
    'audience' => 'higher_education',
    'order' => 10,
    'content' => [
        'Entra-se no Ensino Superior pelo menu lateral ou pelo menu da conta, em «Ensino superior». O que já existe no ensino básico e secundário não muda: para lá voltar, abra o menu da conta e escolha «Ensino básico e secundário».',
        '1. Crie o ano letivo em «Novo ano letivo (superior)»: a designação (por exemplo, 2026/2027), as datas e a instituição. A designação só não pode repetir-se na mesma instituição.',
        '2. Crie cada unidade curricular em «Nova unidade curricular», com o nome, a edição (por exemplo, «1.º semestre») e, se quiser, o código. A avaliação faz-se toda dentro da unidade, nos separadores «Estudantes», «Regime de avaliação», «Classificações» e «Resultados e pauta».',
        '3. Defina o regime de avaliação antes de lançar classificações, e junte os estudantes um a um ou por lista colada.',
        'As unidades curriculares não contam para o limite de turmas do plano. Os estudantes contam para o limite de estudantes, quando o plano o tem.',
        'A inteligência artificial não faz parte da área do Ensino Superior.',
    ],
    'keywords' => ['ensino superior', 'unidade curricular', 'começar', 'primeiros passos', 'ano letivo', 'instituição', 'docente'],
    'related' => ['higher-education.regime', 'higher-education.students', 'higher-education.grades', 'higher-education.results'],
    'contexts' => [],
];

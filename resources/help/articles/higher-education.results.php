<?php

// resources/help/articles/higher-education.results.php
//
// Confirmado em pages/higher-education/Unit.vue («Resultados e pauta»), HigherEducationExportController,
// DataExportController (exportação sem portão de módulo) e GenerateDataExport (folha por unidade no
// Excel da exportação pessoal, mesmo depois de o acesso ao módulo terminar, 0.333.0).

return [
    'title' => 'Resultados, pauta e cópia dos dados do Ensino Superior',
    'summary' => 'Onde ver os resultados, como imprimir ou exportar a pauta e como guardar uma cópia.',
    'category' => 'Ensino Superior',
    'audience' => 'higher_education',
    'order' => 50,
    'content' => [
        'O separador «Resultados e pauta» mostra o resultado de cada estudante e o que o determinou: provas, mínimos, acréscimo de melhoria e exames.',
        '«Imprimir» produz a pauta em papel ou em PDF e «Exportar Excel» leva os resultados para uma folha de cálculo.',
        'A pauta é um documento de apoio à avaliação e não substitui a pauta oficial da instituição. Confira os resultados antes de os lançar no sistema oficial.',
        'Em «Configurações», «Perfil», «Exportar os meus dados» gera uma cópia dos seus dados, com as classificações e o histórico, e uma folha de Excel por unidade curricular que leciona. Faça-o antes de terminar o período de acesso: a área fecha nessa altura, mas a exportação continua disponível.',
    ],
    'keywords' => ['pauta', 'resultados', 'excel', 'imprimir', 'exportar', 'cópia de segurança', 'ensino superior'],
    'related' => ['higher-education.grades', 'data.export'],
    'contexts' => [],
];

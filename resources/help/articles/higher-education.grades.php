<?php

// resources/help/articles/higher-education.grades.php
//
// Confirmado em pages/higher-education/Unit.vue (teclas da grelha, conflitos, conclusão das
// melhorias, exames), App\Actions\HigherEducation\SaveHigherEducationClassifications (falta,
// justificação obrigatória do acréscimo, histórico) e HigherEducationCalculator.

return [
    'title' => 'Lançar classificações, faltas, melhorias e exames',
    'summary' => 'Como se preenche a grelha, o que significa cada estado e como se corrige uma nota.',
    'category' => 'Ensino Superior',
    'audience' => 'higher_education',
    'order' => 40,
    'content' => [
        'No separador «Classificações», escreva as notas na grelha e carregue em «Guardar». Enter passa ao estudante seguinte, Shift+Enter ao anterior e Tab ao campo seguinte.',
        'A tecla F marca falta e Delete anula uma falta. Uma célula vazia é uma nota por lançar, nunca um zero. Aceitam-se no máximo duas casas decimais.',
        'O acréscimo de melhoria, quando o regime o prevê, exige uma justificação. «Concluir o registo de melhorias», em «Resultados e pauta», mostra quem fica sem acréscimo e o que muda antes de confirmar.',
        'Os exames registam-se por tentativa, com a época e, se quiser, a data. Uma tentativa corrige-se em «corrigir». Registada por engano, anula-se em «anular»: deixa de contar, fica guardada e pode repor-se. Havendo várias tentativas aprovadas com notas diferentes, é o docente que decide qual conta, indicando o motivo.',
        'Para corrigir uma nota, escreva o novo valor e guarde. O histórico de cada estudante, no botão de detalhes da linha, guarda o valor anterior, o novo, a data e quem fez a alteração.',
        'Se a mesma nota tiver sido alterada noutra janela, o Lapispro pede que decida entre o valor guardado e o seu. Nunca substitui sem perguntar.',
    ],
    'keywords' => ['classificações', 'notas', 'falta', 'acréscimo de melhoria', 'exame', 'recurso', 'histórico', 'corrigir', 'ensino superior'],
    'related' => ['higher-education.regime', 'higher-education.results'],
    'contexts' => [],
];

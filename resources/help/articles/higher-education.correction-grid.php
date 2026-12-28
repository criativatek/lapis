<?php

// resources/help/articles/higher-education.correction-grid.php
//
// Confirmado em pages/higher-education/{Grid,GridStructure,GridReview}.vue e nas ações de
// App\Actions\HigherEducation\Grid.

return [
    'title' => 'Corrigir uma prova por questões',
    'summary' => 'Criar a grelha de uma prova, pontuar questão a questão e passar o resultado para a pauta.',
    'category' => 'Ensino Superior',
    'audience' => 'higher_education',
    'order' => 45,
    'content' => [
        'No separador «Classificações» da unidade, abra «Corrigir uma prova por questões» e carregue em «Criar grelha» na prova ou na época de exame. Defina as questões e as cotações; a cotação total é a que quiser.',
        'Na grelha, Enter passa ao estudante seguinte na mesma questão e Tab à questão seguinte do mesmo estudante. A vírgula é o separador decimal. Uma célula vazia é «por corrigir», não é zero; B marca «em branco» (vale zero), N/A marca «não aplicável» (sai da cotação) e F marca falta.',
        'A gravação é automática: o indicador diz «Guardado», «A guardar», «Por guardar» ou «Em conflito». Se sair antes de gravar, o que escreveu fica neste dispositivo e é recuperado. Se a mesma célula foi alterada noutra janela, decide qual fica.',
        'Gravar não classifica. Em «Conferir e confirmar» vê quem está incompleto e o que muda na pauta, e confirma. Só grelhas completas (e faltas) passam. Um valor lançado à mão só é substituído se o marcar expressamente, e o histórico guarda o anterior.',
        'Numa unidade arquivada ou num ano encerrado a pauta não muda: a conferência mostra o impacto proposto. A grelha de um exame é uma tentativa dessa época e nunca substitui as das outras.',
        'Ainda não há subquestões, critérios, rubricas nem importação de pontuações.',
    ],
    'keywords' => ['grelha', 'correção', 'questões', 'cotação', 'pontuação', 'prova', 'teste', 'exame', 'ensino superior'],
    'related' => ['higher-education.grades', 'higher-education.results'],
    'contexts' => [],
];

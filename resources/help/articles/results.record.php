<?php

// resources/help/articles/results.record.php
//
// Confirmado em App\Http\Controllers\InstrumentController::show()/saveScores()/
// completeCorrection() — route 'instruments.show', resources/js/pages/instruments/Grid.vue.

return [
    'title' => 'Registar resultados',
    'summary' => 'Como preencher a grelha de correção de um elemento de avaliação e concluir a correção.',
    'category' => 'Avaliação',
    'order' => 30,
    'content' => [
        'A grelha de correção de um elemento de avaliação já preparado mostra os alunos da turma em linhas e as questões em colunas.',
        'Para cada aluno e cada questão, indica a pontuação obtida — ou um estado como «não realizou» ou «não aplicável», quando for o caso. Um aluno que se inscreveu depois da data do elemento de avaliação aparece assinalado, e as questões ficam automaticamente não aplicáveis para ele.',
        'A grelha guarda apenas as células que alterar — não precisa de reenviar tudo de cada vez, e pode ir e voltar a esta página as vezes que precisar antes de terminar.',
        'Se alterou ou apagou uma classificação sem querer, use «Desfazer» (e «Refazer») junto ao botão «Guardar», ou os atalhos Ctrl+Z e Ctrl+Y (Cmd+Z e Cmd+Shift+Z no Mac). Recupera o valor anterior, uma alteração de cada vez, e o que se faz a uma linha inteira (por exemplo, marcar «Faltou» a todas as questões de um aluno) desfaz-se de uma só vez. Funciona mesmo que a grelha já tenha guardado sozinha o valor: o valor anterior é guardado da mesma forma, e os totais e as menções recalculam-se como em qualquer outra alteração.',
        'Os atalhos não mexem na escrita de texto: dentro de uma caixa que está a escrever, o Ctrl+Z desfaz o texto, como sempre. Se a classificação mudou entretanto (noutro separador, por exemplo), a grelha não a repõe e avisa. O histórico vale só para esta grelha e esquece-se ao sair da página; com a correção concluída ou em modo de consulta não há nada para desfazer. «Desfazer» não é «Anular elemento de avaliação»: esse tira o elemento inteiro do cálculo.',
        'Se duas pessoas (ou dois separadores) editarem a mesma grelha ao mesmo tempo, o Lapispro deteta o conflito por célula e avisa quando um valor foi entretanto alterado, em vez de sobrepor silenciosamente uma alteração à outra.',
        'Quando todos os alunos aplicáveis tiverem um resultado registado, pode concluir a correção — a partir desse momento a grelha fica só de leitura. Pode reabrir a correção mais tarde, se precisar de corrigir algo.',
        'A coluna «Pontuação obtida» mostra, para cada aluno, os pontos obtidos sobre a cotação, a percentagem e a menção: é a classificação do elemento, o desempenho que o aluno demonstrou neste teste ou ficha. À direita, a coluna «Desempenho por domínio» mostra o resultado de cada domínio (pontos, percentagem e menção) e, no fim, a «Média ponderada dos domínios»: um indicador complementar, calculado com os pesos dos domínios do perfil da turma, sem menção qualitativa. Não é a classificação do elemento nem a do período. O ícone junto a ela mostra que pesos foram usados. O cabeçalho é o mesmo com a correção em curso ou concluída; o estado da correção vê-se no selo junto ao título do elemento, e um aviso por baixo da grelha lembra que os valores só refletem o que está guardado.',
        'Registar resultados não decide a classificação por si só — os resultados alimentam o cálculo, mas a classificação final de cada aluno é sempre confirmada pelo professor, na página de resultados da turma.',
    ],
    'keywords' => ['resultados', 'grelha de correção', 'notas', 'cotação', 'lançar notas', 'corrigir', 'anular', 'refazer', 'desfazer', 'Ctrl+Z', 'repor nota', 'apaguei uma nota'],
    'related' => ['instruments.create', 'reports.view'],
    'contexts' => ['instruments.show'],
];

<?php

// resources/help/articles/reports.view.php
//
// Confirmado em App\Http\Controllers\Reports\ReportController (routes
// 'reports.*') e App\Http\Controllers\EvaluationSheetController (routes
// 'evaluation-sheets.*'). São dois artefactos distintos, deliberadamente não
// confundidos — e desde que a pauta antiga foi absorvida pela Pauta de
// Avaliação vivem em menus diferentes: Relatórios e Avaliação.

return [
    'title' => 'Consultar relatórios e a Pauta de Avaliação',
    'summary' => 'A diferença entre a pauta (as classificações decididas) e o relatório (o documento com secções, exportável).',
    'category' => 'Relatórios e pautas',
    'order' => 10,
    'content' => [
        'O Lapispro distingue duas coisas que, à primeira vista, parecem a mesma: a pauta e o relatório.',
        'A pauta é uma tabela — a Pauta de Avaliação, no menu Avaliação, mostra a situação de uma turma num período, aluno a aluno: o quantitativo e a apreciação por domínio, o global, e o nível atribuído. Distingue sempre o que o Lapispro propõe do que o professor decidiu. Pode ser impressa tal como está no ecrã, ou exportada em CSV.',
        'O relatório é um documento — tem secções, um autor, pode ser editado, regenerado a partir dos dados mais recentes, e só depois de finalizado é exportado em PDF ou Word. Enquanto não é finalizado, continua a poder ser ajustado.',
        'Em resumo: abra a Pauta de Avaliação para ver classificações; consulte ou crie um relatório quando precisar de um documento — para uma reunião, para os encarregados de educação, ou para arquivo.',
        'Ambos dependem de resultados já registados e de classificações já decididas nas turmas a que se referem. O relatório vive no menu Relatórios; a pauta vive no menu Avaliação.',
        'O relatório de turma tem uma secção «Aulas previstas e lecionadas», com seis contagens do período — aulas previstas, contabilizadas como lecionadas, com desenvolvimento efetivo da disciplina, professor ausente, turma em outras atividades letivas e por registar (aulas passadas sem resultado) — e uma tabela cronológica com o resultado de cada aula. O motivo de uma ausência do professor nunca aparece no relatório.',
        'Ao criar um relatório de turma ou de aluno, escolhe-se a base. «Situação atual» calcula os números com os dados de hoje, e o relatório diz sempre de que dia são. «Momento consolidado» usa o que um momento guardou: os números são os da Pauta guardada nesse dia, coincidem com os da comparação de momentos e não mudam se corrigir uma pontuação depois. Os registos, as medidas, a assiduidade e as aulas continuam a ler-se no dia, mas limitados ao intervalo do momento. A linha por baixo do título di-lo: «Com base no momento consolidado …, de … (versão …)».',
        'Usar o momento consolidado é sempre uma escolha sua. Quando o período já tem um momento consolidado, o formulário sugere-o, e pode seguir com a situação atual. Um momento só serve de base se guardou a leitura da turma, o que acontece nos momentos consolidados a partir desta versão: os anteriores aparecem desativados, e para ter um relatório sobre eles use a situação atual ou retifique o momento, o que cria uma versão nova com os dados do dia da retificação. Num relatório de um aluno, o aluno tem de constar do momento. Uma avaliação intercalar escolhida na lista abre o relatório sobre a avaliação intercalar, como sempre.',
        'Se o momento for retificado, o rascunho avisa, com a data e o motivo, e mantém a versão em que se apoia até escolher «Atualizar para a versão em vigor», que troca a versão e conserva o texto que escreveu. Se o momento for anulado, o rascunho avisa e não pode ser finalizado: escolha outra base ou elimine-o. Um relatório já finalizado não muda; no ecrã aparece uma nota («entretanto retificada» ou «entretanto anulada») com a ação «Criar relatório sobre a versão em vigor». A nota não faz parte do documento guardado.',
        'Retificar uma classificação já publicada não altera nenhum momento. Um relatório sobre um momento continua a mostrar a classificação que o momento guardou, e um relatório sobre a situação atual passa a mostrar a retificada.',
    ],
    'keywords' => ['relatório', 'momento consolidado', 'base do relatório', 'versão do momento', 'pauta', 'pauta de avaliação', 'documento', 'classificações', 'exportar relatório', 'csv', 'pdf', 'word', 'aulas previstas e lecionadas', 'professor ausente'],
    'related' => ['results.record', 'data.export', 'lessons.summary'],
    'contexts' => ['reports.index', 'evaluation-sheets.index', 'evaluation-sheets.show'],
];

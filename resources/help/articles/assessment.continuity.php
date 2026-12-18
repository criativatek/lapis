<?php

// resources/help/articles/assessment.continuity.php
//
// O CAMINHO DO PROFESSOR AO LONGO DOS SEMESTRES, e os quatro nomes que se
// confundem: resultado do semestre, avaliação contínua, desempenho acumulado e
// classificação final. Confirmado em App\Services\Assessment\FormalProposalBasis
// (de que número nasce a proposta de cada unidade) e nos ecrãs Resultados,
// Classificações, Pauta, Quadro Síntese e Acompanhamento da Turma.
//
// É SÓ EXPLICAÇÃO: nenhum valor muda por causa deste texto, e as regras de
// cálculo continuam as de «Avaliação» (docs/domain-model.md §6.4).

return [
    'title' => 'Continuidade da avaliação e classificação final',
    'summary' => 'O caminho de um semestre para o outro, a diferença entre resultado do semestre, avaliação contínua, desempenho acumulado e classificação final, e onde clicar em cada passo.',
    'category' => 'Avaliação',
    'order' => 31,
    'content' => [
        'O CAMINHO, UM SEMESTRE DE CADA VEZ. No fim de cada semestre faz o mesmo: em «Resultados» vê a grelha do semestre, atribui a classificação de cada aluno (ou usa a proposta), em «Classificações» publica, e na «Pauta» guarda o momento. O que atribuiu fica no semestre a que pertence. Quando passa ao semestre seguinte, nada disto se apaga nem se mistura: cada semestre tem a sua grelha, a sua pauta e as suas classificações.',
        'QUE SEMESTRE ABRE PRIMEIRO. Ao abrir Resultados, Classificações ou a Pauta sem escolher um semestre, o Lapispro abre o semestre em que está hoje (ou o último que já começou, se estiver entre dois). Se escolher outro semestre, o Lapispro respeita sempre a sua escolha.',
        'QUATRO NOMES, QUATRO COISAS. O RESULTADO DO SEMESTRE é a média ponderada dos elementos desse semestre, em percentagem — é a coluna «Média Ponderada». A AVALIAÇÃO CONTÍNUA é a média dos resultados de cada semestre, com os pesos do perfil de avaliação: é a leitura formal do ano, e é a que se vê no «Quadro Síntese», em «Leitura anual». O DESEMPENHO ACUMULADO trata todos os elementos do ano em conjunto, até ao momento: é uma leitura complementar, que se vê no «Acompanhamento da Turma» e na «Evolução do Aluno», e por isso pode ser diferente da avaliação contínua sem que nenhuma esteja errada. A CLASSIFICAÇÃO FINAL é a que o professor atribui no fim do ano, na última unidade: é uma decisão sua e o Lapispro nunca a preenche sozinho.',
        'NO PRIMEIRO SEMESTRE, a proposta do Lapispro traduz para a escala o resultado desse semestre. NO ÚLTIMO SEMESTRE, a «Proposta calculada» traduz para a escala a avaliação contínua do ano — e não só o resultado do semestre. É por isso que, nessa última unidade, a coluna «Média Ponderada» mostra apenas o semestre e a proposta ao lado pode não corresponder à banda desse número. O Lapispro explica-o numa caixa no topo da grelha, e não altera nenhum valor.',
        'ONDE CLICAR. Para decidir aluno a aluno: «Resultados», na célula da classificação (ou «Usar proposta»). Para decidir em lista e publicar: «Gerir classificações». Para guardar o semestre: «Pauta». Para ver o ano inteiro de uma vez: o separador «Quadro Síntese», onde cada semestre mostra a apreciação do próprio semestre e a «Leitura anual (avaliação contínua)» mostra a proposta e a classificação final do ano. Para o desempenho acumulado: «Acompanhamento da turma».',
        'SE VIR «DESATUALIZADA». Se as pontuações mudaram depois de a proposta ser gerada, a proposta guardada já não corresponde aos dados e o Lapispro não deixa usá-la. A grelha e as Classificações avisam-no antes de clicar: use «Gerar / atualizar propostas» em «Classificações» e depois «Usar proposta». A classificação que já atribuiu não muda por causa disso.',
        'DEPOIS DE PUBLICAR. Uma classificação publicada só muda por retificação, com motivo e histórico. Retificar não altera as pontuações nem a proposta original.',
    ],
    'keywords' => ['semestre', 'semestres', 'classificação final', 'avaliação contínua', 'desempenho acumulado', 'resultado do semestre', 'último semestre', 'fim do ano', 'proposta calculada', 'proposta desatualizada', 'leitura anual', 'quadro síntese', 'de um semestre para o outro'],
    'related' => ['classifications.rectify', 'results.record', 'assessment.profiles'],
    'contexts' => ['results.show', 'classifications.show', 'evaluation-sheets.show', 'results.summary'],
];

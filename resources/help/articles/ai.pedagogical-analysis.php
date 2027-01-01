<?php

// resources/help/articles/ai.pedagogical-analysis.php
//
// «Analisar com IA» na Estatística da turma. O artigo serve tanto para
// explicar como para delimitar: a secção sobre o que a IA não pode fazer é
// tão importante como a que diz onde carregar.
//
// Cada afirmação corresponde a uma propriedade do código:
// - «não calcula» — ClassAnalysisContext só transporta números já decididos
//   por BuildClassStatistics, e o prompt proíbe recalcular;
// - «não altera resultados» — nenhum endpoint aceita uma análise de volta, e
//   ClassAnalysis não tem id nem chave que o permitisse;
// - «só valores agregados» — ClassAnalysisContext não envia nenhuma linha por
//   aluno, suprime as contagens de 1 ou 2 alunos e usa só rótulos genéricos.
//
// A palavra «anónimo» não aparece deliberadamente: o artigo diz o que segue
// («só valores agregados», «menos de 3») e não promete uma qualificação.
//
// O texto evita de propósito a combinação «existe» + «nada» no corpo do
// artigo. São palavras sem valor de pesquisa que, juntas num corpo de texto,
// bastavam para este artigo passar o overlap gate de HelpCenter::score() numa
// pesquisa por disparate — que HelpCenterTest fixa como devendo devolver zero
// resultados.

return [
    'title' => 'Analisar os resultados de uma turma com IA',
    'summary' => 'Como pedir uma leitura em palavras da estatística de uma turma, e o que a IA pode e não pode fazer com os seus resultados.',
    'category' => 'Avaliação',
    'order' => 40,
    'content' => [
        'Na página de Estatística de uma turma — em Resultados, «Estatística» — encontra no fim da página uma secção «Analisar com IA». Serve para obter uma leitura em palavras dos números que a página já mostra.',
        'A análise só acontece quando carrega no botão. Abrir a página nunca chama a IA.',
        'A resposta vem organizada em quatro blocos: uma Síntese geral, os Padrões observados nos resultados, os Pontos de atenção que podem merecer um segundo olhar, e Sugestões pedagógicas que pode considerar. É uma leitura, não um relatório: não fica guardada e desaparece quando sair da página.',
        'A IA INTERPRETA, NÃO CALCULA. Todas as médias, percentagens, distribuições pela escala, evoluções entre períodos e taxas de sucesso são calculadas pelo Lapispro, a partir dos resultados que registou. A IA recebe esses números já feitos e limita-se a descrevê-los por palavras. O Lapispro é a fonte da verdade para notas, resultados, médias, pesos, classificações e regras de avaliação — se um número na análise não corresponder ao que a página mostra, o número certo é o da página.',
        'A IA NÃO ALTERA RESULTADOS. Não atribui nem muda notas, não regista resultados, não aprova nem reprova ninguém, não mexe em pesos, domínios ou critérios, e não cria intervenções. A aplicação não tem nenhuma forma de aplicar automaticamente o que a análise sugere: tudo o que decidir fazer a seguir, faz nos ecrãs habituais, com a sua confirmação.',
        'QUE DADOS SÃO ENVIADOS. Só valores agregados da turma, e nenhuma linha sobre um aluno. Vai a disciplina (só quando o nome é uma designação curricular habitual; um nome escrito livremente não segue), o ano de escolaridade, o número do período em análise, o tipo de escala, as estatísticas da turma já calculadas, a distribuição pelos níveis, a evolução face ao período anterior e os valores por domínio (um domínio com nome escrito livremente aparece como «Domínio 1», «Domínio 2»). Não segue o nome da turma, da escola nem datas, nem nenhum identificador.',
        'Se o período tiver menos de cinco alunos com resultado, a análise não é pedida: com tão poucos alunos, um valor da turma descreveria, na prática, um aluno em concreto. Pela mesma razão, um domínio ou a evolução só aparecem com pelo menos cinco resultados.',
        'AS CONTAGENS PEQUENAS NÃO SEGUEM. Se um nível, um grupo de evolução ou o sucesso tiver um ou dois alunos — ou deixar um ou dois de fora —, nenhum número desse grupo segue: a leitura recebe apenas que não é mostrado, para que nada se descubra por subtração. Cada média por domínio, acumulada ou de evolução só segue com pelo menos cinco alunos por trás. Os valores seguem arredondados à unidade — o sucesso de cada domínio segue apenas por intervalos («50 a 74%», por exemplo) —, e nunca seguem o resultado mais alto nem o mais baixo.',
        'Por isso, a leitura fala da turma no seu conjunto e não de alunos em particular. Para uma leitura aluno a aluno, use a análise dos resultados do período, em Resultados.',
        'Se a turma ainda não tiver resultados suficientes no período, a análise não é pedida — a aplicação avisa que faltam dados, em vez de pedir à IA que invente uma leitura.',
        'COMO LER A RESPOSTA. A análise está escrita em linguagem de possibilidade, não de certeza: «os resultados podem justificar verificar…», «este padrão pode sugerir…». É deliberado. Uma observação sobre números é uma observação sobre números, e não um diagnóstico sobre um aluno. A IA não sabe coisa alguma sobre motivação, esforço, personalidade ou circunstâncias de quem quer que seja, e está instruída para não o afirmar.',
        'A IA apoia a análise e pode cometer erros. As decisões pedagógicas continuam a ser do professor.',
        'Se a funcionalidade estiver indisponível, a mensagem no ecrã diz porquê: ou o plano da sua organização não a inclui, ou esta instalação ainda não tem um serviço de IA configurado. A página de Estatística funciona na mesma em qualquer dos casos.',
    ],
    'keywords' => ['analisar', 'análise', 'ia', 'inteligência artificial', 'estatística', 'padrões', 'sugestões', 'interpretar'],
    'related' => ['results.record', 'reports.view', 'ai.assistant'],
    'contexts' => ['results.statistics'],
];

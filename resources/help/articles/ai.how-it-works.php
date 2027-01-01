<?php

// resources/help/articles/ai.how-it-works.php
//
// «A inteligência artificial: porque pode errar» — o artigo de literacia em IA: o que um
// modelo de linguagem faz e não faz, porque erra, como se confere o que ele
// devolve e o que nunca se lhe deve escrever. É o texto geral; os artigos de
// cada funcionalidade (ai.assessment, ai.strategies, ai.reports, ai.assistant)
// dizem o pormenor de cada uma, e ai.privacy diz o que sai e o que fica.
//
// SÓ O QUE O CÓDIGO FAZ. Cada frase sobre o comportamento da aplicação tem
// origem no código: o aviso antes do pedido (`AiNotice`) e por baixo da resposta
// (`AiDisclosure`), a marca nos elementos gerados, a ligação funcionalidade a
// funcionalidade (`AiFeatureSwitches`), as exclusões (`AiExclusions`) e o facto
// de nada ser gravado sem o professor aceitar. Não nomeia o fornecedor: esse está
// na lista de subcontratantes, que é o único sítio onde é identificado.
//
// AS KEYWORDS SÃO SÓ AS DA LITERACIA, e o título não diz «confirmar», «rever», «erro»
// nem «o que faz».
// Palavras gerais («erro», «confirmar», «limite», «privacidade», «aparece») levavam
// este artigo para o primeiro lugar de perguntas que não são sobre a IA («erro na
// importação», «como confirmar o meu email») e, como o assistente lê os três
// primeiros artigos da pesquisa, para o contexto dele. AiHelpArticlesTest fixa
// essas perguntas nos artigos que lhes respondem.

return [
    'title' => 'A inteligência artificial: porque pode errar',
    'summary' => 'O que a inteligência artificial faz e não faz no Lapispro, porque pode enganar-se, como rever o que propõe e o que nunca deve escrever nos campos de IA.',
    'category' => 'Avaliação',
    'order' => 43,
    'content' => [
        'As funcionalidades de inteligência artificial do Lapispro usam um modelo de linguagem: um programa que escreve texto plausível a partir do que lhe é enviado. É útil para dizer por palavras o que os números já mostram, para propor ideias e para melhorar a redação. Não sabe nada sobre os seus alunos para além do que lhe é enviado em cada pedido, não se lembra de pedidos anteriores e não consulta a internet.',
        'A IA PROPÕE, O PROFESSOR DECIDE. Nenhuma classificação é atribuída ou alterada pela IA, nenhuma estratégia é criada por ela e nenhum texto de relatório muda sem que aceite a sugestão. O que a IA devolve aparece como sugestão, e as decisões pedagógicas continuam a ser do professor.',
        'PORQUE PODE ERRAR. Um modelo de linguagem escreve o que é provável, e não o que verificou. Por isso pode, entre outras coisas: descrever uma tendência que os números não sustentam; generalizar a partir de poucos alunos; propor uma estratégia que não se adequa à sua turma; escrever com segurança uma frase que está errada; ou, numa reescrita, mudar ligeiramente o sentido de uma frase. Um texto bem escrito não é, por isso, um texto certo.',
        'COMO REVER O QUE PROPÕE. Leia a sugestão ao lado dos dados que a originaram: os resultados do período, a evolução do aluno ou o texto original da secção. Desconfie de afirmações sobre alunos concretos, de causas que não estão registadas e de números que não reconhece. Numa reescrita, compare o texto atual com a sugestão, que aparecem lado a lado. Se a sugestão não servir, pode voltar a pedir ou simplesmente ignorá-la: nada é alterado.',
        'O QUE A APLICAÇÃO FAZ PARA REDUZIR ERROS. Nas leituras dos resultados, a IA recebe números que o Lapispro já calculou e não os calcula ela própria. Na reescrita de um relatório, os números e as datas escritos com algarismos seguem como marcadores e a sugestão é recusada se algum deles tiver mudado. Quando a informação disponível é pouca, a aplicação diz que é insuficiente em vez de pedir uma leitura. Estas proteções reduzem os erros, mas não os eliminam.',
        'COMO RECONHECER O QUE FOI ESCRITO PELA IA. Antes de pedir, uma frase lembra que o texto é gerado por inteligência artificial e pode conter erros, e o que a IA devolve aparece num bloco próprio, separado do resto da página. As leituras e as respostas do assistente não são guardadas; uma sugestão só entra nos seus registos por uma ação sua.',
        'O QUE NUNCA DEVE ESCREVER nos campos que seguem para a IA — o objetivo de uma estratégia, o texto de uma secção de relatório ou uma pergunta ao assistente: nomes, números de aluno, contactos, informação de saúde, situações familiares ou outra informação sensível. Não são precisos para a resposta. A aplicação procura e retira alguns destes dados antes do envio e recusa os pedidos com termos sensíveis que reconhece, mas não reconhece todas as formulações. A regra continua a ser não os escrever.',
        'O QUE FICA SEMPRE DE FORA, qualquer que seja o plano: os dados do Ensino Superior, as turmas de apoio e a Educação Especial, as medidas educativas de natureza reservada, o texto das ocorrências e a síntese de acompanhamento de um aluno. No texto que escreve à mão, a proteção depende de a aplicação reconhecer os termos usados: uma situação sensível ou um nome descritos de outra forma podem não ser reconhecidos. As restantes funcionalidades são ligadas uma a uma pelo operador da plataforma e podem não estar todas disponíveis ao mesmo tempo.',
        'QUANDO NÃO RECORRER À IA. Não peça à IA que decida uma classificação, que fundamente sozinha uma medida nem que escreva sobre um aluno o que não verificou. Trate o que ela devolve como um primeiro rascunho ou como uma segunda leitura, e mantenha o seu próprio juízo sobre o que sabe da turma.',
        'O que sai da aplicação em cada pedido, o que fica registado e durante quanto tempo está explicado no artigo sobre os dados nas funcionalidades de IA e na Política de Privacidade. Se encontrar uma resposta errada ou estranha, pode reportá-la ao suporte sem copiar dados de alunos: basta indicar a funcionalidade e o momento.',
    ],
    'keywords' => ['literacia', 'inteligência artificial', 'ia errar', 'engana'],
    'related' => ['ai.privacy', 'ai.limits', 'ai.assessment', 'ai.strategies', 'ai.reports', 'ai.assistant'],
    'contexts' => [],
];

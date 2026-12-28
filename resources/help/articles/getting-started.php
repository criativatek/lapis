<?php

// resources/help/articles/getting-started.php
//
// «Começar a utilizar o Lapispro» — a orientação geral, com a ordem real
// confirmada em DashboardController::readiness()/firstSteps(): ano letivo →
// disciplinas → perfil de avaliação → turma → perfil associado, e depois
// aluno → instrumento → resultado → relatório. É a mesma sequência que o
// cartão «Primeiros passos» do Painel já segue (A1) — este artigo explica
// por palavras o que aquele cartão mostra por passos.

return [
    'title' => 'Começar a utilizar o Lapispro',
    'summary' => 'A ordem pela qual configurar o Lapispro pela primeira vez, do ano letivo ao primeiro relatório.',
    'category' => 'Começar',
    'order' => 10,
    'content' => [
        'O Lapispro organiza-se à volta de um ano letivo. É por aí que se começa, e é dentro dele que tudo o resto — disciplinas, perfis de avaliação, turmas, resultados — passa a fazer sentido.',
        '1. Crie o ano letivo. O primeiro ano da organização já nasce «Ativo», com o ano escolar habitual (1 de setembro a 31 de agosto, dois semestres) como valores iniciais — confirme-os ou mude-os e guarde. Sem um ano letivo ativo, o Painel não sabe a que período pertence o resto do que fizer.',
        '2. Configure as disciplinas que leciona, em «Ano letivo e disciplinas» (separador «Disciplinas»). Basta o nome: o código é opcional e, se o deixar vazio, o Lapispro gera-o. Cada turma pertence a uma disciplina, por isso as disciplinas vêm antes das turmas.',
        '3. Crie ou reutilize um perfil de avaliação para este ano. É aqui que define os domínios que avalia e a ponderação de cada um — a base sobre a qual as classificações são calculadas. O passo só fica concluído quando o perfil está disponível: um perfil ainda «em preparação» não pode ser associado a turmas — use «Tornar disponível» na lista de perfis.',
        '4. Crie a sua primeira turma, associada a uma disciplina e a este ano letivo. Enquanto ainda não tem turma, a lista «Prepare o ano letivo» fica no topo do Painel, com os passos de avaliação recolhidos, e a frase do topo leva ao próximo passo; o cartão «Primeiros passos» aparece quando a primeira turma existir.',
        '5. Associe um perfil de avaliação à turma. Sem perfil associado, a turma existe mas o Lapispro ainda não sabe como calcular classificações para ela.',
        '6. Inscreva os alunos na turma. Numa turma nova, a página abre logo nos alunos, com duas portas: «Importar lista» (a lista de turma em Excel) e «Adicionar um a um».',
        '7. Crie o primeiro elemento de avaliação (um teste, uma ficha, um trabalho) e prepare a grelha de correção.',
        '8. Registe os resultados dos alunos nesse elemento de avaliação.',
        '9. Consulte o relatório ou a pauta da turma — é onde os resultados registados se juntam às classificações e, mais tarde, a um documento pronto a exportar.',
        'Não precisa de terminar todos os passos de uma só vez. O Painel mostra sempre qual é o próximo passo em falta, e o cartão «Primeiros passos» acompanha o mesmo progresso até o dispensar. Se trabalha em Educação Especial e Inclusão e ainda não tem turmas nem acompanhamentos, a frase do topo oferece também «Novo acompanhamento».',
    ],
    'keywords' => ['começar', 'primeiros passos', 'introdução', 'onboarding', 'ano letivo', 'configuração inicial'],
    'related' => ['demo.class', 'classes.create', 'assessment.profiles', 'instruments.create', 'results.record'],
    'contexts' => [],
];

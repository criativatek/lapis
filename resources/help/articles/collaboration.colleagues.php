<?php

// resources/help/articles/collaboration.colleagues.php
//
// Confirmado em App\Http\Controllers\PersonalCollaborationController, App\Support\Collaboration\ColleagueSearch e
// App\Actions\Collaboration\CollaborationInvitations; página resources/js/pages/collaboration/Colleagues.vue.

return [
    'title' => 'Encontrar e convidar colegas',
    'summary' => 'Como começar a colaborar com outro professor: procurá-lo pelo nome, convidá-lo por email ou com um código, e decidir se quer ser encontrado.',
    'category' => 'Colaboração',
    'order' => 10,
    'content' => [
        'Em «Colaboração → Colegas» convida outros professores para trocarem pedidos de colaboração. A relação só começa quando a outra pessoa aceita o convite, e aceitar não dá acesso às turmas, aos alunos nem aos registos de nenhum dos dois. Convidar faz parte do plano Pro; aceitar convites, receber e responder a pedidos está em todos os planos.',
        'Procurar pelo nome: escreva pelo menos três letras e carregue em «Procurar». Não precisa de acentos nem do nome completo. Só aparecem professores que autorizaram ser encontrados, com o nome e, se a tiverem escrito, uma informação profissional curta. Se não encontrar a pessoa, convide-a por email ou com um código.',
        'Por email: indique o endereço da pessoa. O convite aparece-lhe na entrada «Colaboração», se tiver conta com esse endereço; o Lapispro não lhe diz se tem.',
        'Com um código: crie-o e entregue-o à pessoa por uma via sua. Ela escreve-o em «Recebeu um código de convite?».',
        'Ser encontrado pelo nome: ninguém o encontra enquanto não ligar «Permitir que outros professores me encontrem pelo nome», na mesma página. Antes de guardar, vê exatamente o que os outros veem. Nunca mostramos o seu email, contactos, turmas ou alunos. Pode desligar quando quiser, e deixa logo de aparecer.',
        'Se preferir não ser contactado: pode recusar um convite (quem convidou não é avisado da recusa), bloquear a pessoa, que deixa de o encontrar e de lhe poder fazer chegar convites, ou desligar «Receber convites de colaboração». Pode também denunciar um convite abusivo.',
    ],
    'keywords' => ['colegas', 'convidar', 'convite', 'colaboração', 'procurar professor', 'encontrar pelo nome', 'código de convite', 'bloquear'],
    'related' => ['getting-started'],
    'contexts' => ['personal-collaboration.colleagues'],
];

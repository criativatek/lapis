<?php

// resources/help/articles/assessment.profiles.php
//
// Confirmado em App\Http\Controllers\AssessmentProfileController (create,
// store, edit, update, activate) e resources/js/pages/assessment-profiles/
// ProfileForm.vue — routes 'assessment-profiles.*', módulo assessment_profiles.

return [
    'title' => 'Configurar perfis, domínios e pesos',
    'summary' => 'Como criar um perfil de avaliação, definir os domínios e as suas ponderações, e ativá-lo.',
    'category' => 'Avaliação',
    'order' => 10,
    'content' => [
        'Um perfil de avaliação define COMO uma turma é avaliada: em que domínios (por exemplo, «Conhecimentos», «Comunicação»), com que peso cada um tem na classificação final, e segundo que escala.',
        'Ao criar um perfil, indica um nome, o ano letivo e a disciplina a que se destina, e opcionalmente o ano de escolaridade.',
        'Os domínios são a parte central: cada um tem um nome e um peso percentual, e a soma de todos os pesos tem de ser exatamente 100%. O Lapispro não deixa guardar um perfil cuja soma não feche.',
        'A escala determina como os resultados são traduzidos em classificação — pode escolher uma escala já existente ou criar uma nova, sem sair do formulário.',
        'Guardar um perfil novo cria-o como RASCUNHO. Um rascunho pode ser editado livremente e ainda não pode ser associado a nenhuma turma.',
        'Ativar o perfil torna-o definitivo: a versão fica congelada (imutável) a partir desse momento, e só então pode ser associada a uma turma. Se voltar a editar um perfil já ativo, o Lapispro abre um novo rascunho — a versão ativa e os resultados já calculados com ela mantêm-se intactos até ativar a nova versão.',
        'Para mudar o perfil de uma turma, abra a página da turma e use «Mudar de perfil», por baixo de «Avaliada por». A lista mostra primeiro os perfis disponíveis do ano letivo da turma (os da disciplina da turma antes dos de outras disciplinas) e depois os da disciplina da turma noutros anos, cada um com a disciplina, a versão e a escala. Se a turma ainda não tem classificações, a mudança é imediata. Se já tem, o passo seguinte mostra o impacto em cada aluno e pede um motivo; as decisões já confirmadas ficam como foram tomadas. Um perfil de outra disciplina usa outros domínios: os elementos de avaliação da turma deixam de contar para as propostas até serem associados aos novos domínios; os elementos e as pontuações não se apagam. Depois da mudança, a página da turma oferece «Associar elementos aos domínios do perfil»: diz a que domínio atual passa cada domínio antigo, mostra o impacto nas propostas em aberto e pede um motivo antes de confirmar, de uma só vez para todos os elementos. Só o professor titular da turma pode mudar o perfil.',
        'Disponível conforme o seu plano: reutilizar um perfil de um ano letivo anterior noutro ano é uma forma de poupar trabalho quando os domínios não mudam de um ano para o outro.',
    ],
    'keywords' => ['perfil de avaliação', 'domínios', 'pesos', 'ponderação', 'escala', 'critérios', 'ativar perfil'],
    'related' => ['classes.create', 'instruments.create', 'results.record'],
    'contexts' => ['assessment-profiles.create', 'assessment-profiles.edit'],
    'plan_note' => 'A reutilização de um perfil de um ano letivo anterior está disponível conforme o seu plano.',
];

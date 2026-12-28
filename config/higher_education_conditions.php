<?php

/*
|--------------------------------------------------------------------------
| Condições da fase experimental do ensino superior — fase experimental
|--------------------------------------------------------------------------
|
| O ÚNICO sítio onde o texto vive: os ecrãs de ativação e de aceitação mostram-no, e o registo
| das aceitações e a auditoria guardam a `version` que cada pessoa aceitou. Mudar o texto obriga a
| mudar a `version` — e volta a pedir a aceitação a todos. `:until` é o fim previsto.
|
| Duas modalidades: `synthetic` (só dados fictícios, a atual) e `real_data`, inacessível enquanto a
| conta não estiver autorizada (`lapis.higher_education.real_data_*`) e sem autenticação em dois
| passos. Há UMA só caixa de aceitação: os deveres de quem usa explicam-se nos documentos.
| Os textos completos estão nas Condições específicas (`/condicoes-ensino-superior`).
|
| Origem: textos-legais-F1-F4-20261226/AVISO-FASE-EXPERIMENTAL.
|
*/

return [
    'synthetic' => [
        'version' => 'experimental-2026-12-28',

        'items' => [
            ['title' => 'É experimental.', 'body' => 'Pode mudar, ter falhas ou deixar de estar disponível. Confirme sempre os resultados antes de os usar; a pauta oficial é a da sua instituição.'],
            ['title' => 'É gratuito durante a experimentação', 'body' => '(prevista até :until). Não há cobrança automática no fim.'],
            ['title' => 'Avisamos com antecedência', 'body' => 'antes de qualquer mudança das condições. Nada passa a ser pago sem a sua aceitação.'],
            ['title' => 'Use apenas dados fictícios.', 'body' => 'Nesta modalidade, não introduza nomes, números ou classificações de estudantes reais.'],
            ['title' => 'O que introduzir pode não poder ser retirado.', 'body' => 'Pode corrigir e anular inscrições, mas a aplicação não permite eliminar estudantes nem unidades curriculares.'],
            ['title' => 'Se as condições mudarem ou a experimentação terminar', 'body' => ', os seus dados não são apagados automaticamente por esse motivo, e pode sempre exportá-los em Configurações › Perfil, «Exportar os meus dados».'],
        ],

        'acceptance' => 'Li e aceito os Termos e Condições e o Acordo de Tratamento de Dados e tomei conhecimento da Política de Privacidade.',
    ],

    'real_data' => [
        'version' => 'superior-experimental-dados-reais-2026-12-28',

        'items' => [
            ['title' => 'É experimental.', 'body' => 'Pode mudar, ter falhas ou deixar de estar disponível. Confirme sempre os resultados; a pauta oficial é a da sua instituição.'],
            ['title' => 'É gratuito durante a experimentação', 'body' => '(prevista até :until). Pode ser prolongada. Não há cobrança automática; avisamos com pelo menos 30 dias de antecedência e nada passa a ser pago sem a sua aceitação.'],
            ['title' => 'Os dados dos seus estudantes.', 'body' => 'Use esta área no âmbito das suas funções e segundo as regras da sua instituição. Introduza só o necessário — nas justificações, sem motivos de saúde. Informar os estudantes cabe ao responsável pelo tratamento; há um texto-modelo no Centro de Ajuda.'],
            ['title' => 'Como estão protegidos.', 'body' => 'O nome e o número são guardados cifrados e cada conta só vê os seus dados (a nossa equipa apenas em acesso técnico, que fica registado, nos termos da Política de Privacidade). Os dados do ensino superior não são usados em inteligência artificial.'],
            ['title' => 'Autenticação em dois passos.', 'body' => 'É obrigatória para usar dados reais nesta fase.'],
            ['title' => 'Corrigir, retirar e exportar.', 'body' => 'Pode corrigir nomes e números e anular tentativas registadas por engano. Pode anular uma inscrição; para retirar a identificação de um estudante, peça-nos ajuda. Pode exportar tudo em Configurações › Perfil, «Exportar os meus dados».'],
            ['title' => 'Condições específicas.', 'body' => 'As Condições específicas do Ensino Superior complementam os Termos, a Política de Privacidade e o Acordo de Tratamento de Dados. Ao aceitar abaixo, aceita também estas Condições, que passam a fazer parte dos Termos e do Acordo para si.'],
        ],

        'acceptance' => 'Li e aceito os Termos e Condições e o Acordo de Tratamento de Dados e tomei conhecimento da Política de Privacidade.',
    ],
];

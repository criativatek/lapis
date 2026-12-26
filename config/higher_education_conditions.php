<?php

/*
|--------------------------------------------------------------------------
| Condições da fase experimental do ensino superior — PROPOSTA «a aprovar»
|--------------------------------------------------------------------------
|
| O ÚNICO sítio onde o texto vive: o ecrã de ativação mostra-o e a auditoria guarda a `version`
| que cada pessoa aceitou. Mudar o texto obriga a mudar a `version`. `:until` é o fim previsto.
|
| Origem: textos-legais-F1-F4-20261226/AVISO-FASE-EXPERIMENTAL.
|
*/

return [
    'version' => 'experimental-2026-12-26-a-aprovar',

    'items' => [
        ['title' => 'É experimental.', 'body' => 'Pode mudar, ter falhas ou deixar de estar disponível. Confirme sempre os resultados antes de os usar; a pauta oficial é a da sua instituição.'],
        ['title' => 'É gratuito durante a experimentação', 'body' => '(prevista até :until). Não há cobrança automática no fim.'],
        ['title' => 'Avisamos com antecedência', 'body' => 'antes de qualquer mudança das condições. Nada passa a ser pago sem a sua aceitação.'],
        ['title' => 'Use apenas dados fictícios.', 'body' => 'Os textos legais sobre o ensino superior ainda não estão aprovados: não introduza nomes, números ou classificações de estudantes reais.'],
        ['title' => 'O que introduzir pode não poder ser retirado.', 'body' => 'Nesta fase, a aplicação não permite eliminar estudantes nem unidades curriculares.'],
        ['title' => 'Se as condições mudarem ou a experimentação terminar', 'body' => ', os seus dados não são apagados automaticamente por esse motivo, e pode sempre exportá-los em Configurações › Perfil, «Exportar os meus dados».'],
    ],

    'acceptance' => 'Li e aceito. Vou usar apenas dados fictícios até ser informado de que os textos aplicáveis estão em vigor.',
];

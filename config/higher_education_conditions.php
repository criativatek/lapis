<?php

/*
|--------------------------------------------------------------------------
| Condições da fase experimental do ensino superior — PROPOSTA «a aprovar»
|--------------------------------------------------------------------------
|
| O ÚNICO sítio onde o texto vive: os ecrãs de ativação e de aceitação mostram-no, e o registo
| das aceitações e a auditoria guardam a `version` que cada pessoa aceitou. Mudar o texto obriga a
| mudar a `version` — e volta a pedir a aceitação a todos. `:until` é o fim previsto.
|
| Duas modalidades: `synthetic` (só dados fictícios, a atual) e `real_data` (com declaração de
| legitimidade), inacessível enquanto `lapis.higher_education.real_data_enabled` estiver desligada.
| A de dados reais é a PROPOSTA de textos-legais (TEXTOS-F1-F4.md §8.1), por aprovar.
|
| Origem: textos-legais-F1-F4-20261226/AVISO-FASE-EXPERIMENTAL.
|
*/

return [
    'synthetic' => [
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
    ],

    'real_data' => [
        'version' => 'superior-experimental-dados-reais-a-aprovar',

        'items' => [
            ['title' => 'É experimental.', 'body' => 'Pode mudar, ter falhas ou deixar de estar disponível. Confirme sempre os resultados antes de os usar; a pauta oficial é a da sua instituição.'],
            ['title' => 'A adesão é voluntária.', 'body' => 'Pode deixar de usar esta área quando quiser. O que registou fica guardado na sua conta.'],
            ['title' => 'É gratuito durante a experimentação', 'body' => '(prevista até :until). Não há cobrança automática. A continuidade depois dessa data depende de uma subscrição que inclua o ensino superior, se estiver disponível; avisamos com pelo menos 30 dias de antecedência e nada passa a ser pago sem a sua aceitação.'],
            ['title' => 'Dados de estudantes reais.', 'body' => 'Introduza-os só se for o responsável pelo tratamento ou estiver autorizado pelo responsável competente (por exemplo, a sua instituição), e se as regras da instituição o permitirem. Introduza apenas o necessário. Informar os estudantes cabe ao responsável pelo tratamento.'],
            ['title' => 'Como estão protegidos.', 'body' => 'O nome e o número são guardados cifrados, cada conta só vê os seus dados, e os dados do ensino superior não são usados em inteligência artificial.'],
            ['title' => 'Corrigir e retirar.', 'body' => 'Pode corrigir o nome e o número e anular inscrições e tentativas registadas por engano. Para eliminar a identificação de um estudante, peça-nos ajuda: fazemo-lo a seu pedido.'],
            ['title' => 'O seu trabalho fica preservado.', 'body' => 'No fim da fase experimental nada é apagado por esse motivo, e pode sempre exportar tudo em Configurações › Perfil, «Exportar os meus dados», com uma folha por unidade curricular.'],
        ],

        'acceptance' => 'Li e aceito as condições da fase experimental do ensino superior.',
        'declaration' => 'Declaro que introduzo dados de estudantes enquanto responsável pelo tratamento ou devidamente autorizado pelo responsável competente, e que as regras da minha instituição o permitem.',
    ],
];

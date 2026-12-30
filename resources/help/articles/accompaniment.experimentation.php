<?php

// resources/help/articles/accompaniment.experimentation.php
//
// «Experimentar a Educação Especial e Inclusão». Confirmado em
// App\Support\ExperimentalAreas\ExperimentalArea (modos, data de fim, consulta e exportação no fim),
// App\Support\ExperimentalAreas\ExperimentalAreaActivation (só conta pessoal, plano em vigor; numa
// instituição decide a administração), App\Http\Middleware\RequireModule (terminada pela data: só
// leitura), App\Support\ExperimentalAreas\PublicExperimentalAreas e
// App\Http\Controllers\ExperimentalAreaStartController (o botão do site público).
//
// SÓ EXISTE COM A ÁREA ABERTA AO PÚBLICO (`enabled`), a mesma regra do site: o modo `request` ou
// `self_service`, uma data de fim no futuro e a versão da Política que descreve a área já em vigor.
// Com `off`, sem data, com a data passada ou sem a data legal alcançada, não se lista, não se pesquisa
// e o endereço dá 404. Em `request` explica o pedido (a plataforma ativa); em `self_service`, a
// ativação pelo próprio professor. A data nunca se escreve aqui: vem da configuração, em DD/MM/AAAA.

use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\ExperimentalAreas\PublicExperimentalAreas;

$experimentalAreaEndsAt = PublicExperimentalAreas::accompanimentIsOpen()
    ? ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT)->endsAt(PublicExperimentalAreas::TIMEZONE)
    : null;

// O artigo lê-se dentro da aplicação: a ligação direta ao ecrã do pedido, só com a área aberta.
$requestScreen = PublicExperimentalAreas::requestScreenUrl();
$selfService = ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT)->activation() === ExperimentalArea::SELF_SERVICE;
$joinLabel = $selfService ? 'Ativar o acesso experimental' : 'Pedir acesso experimental';

return [
    'enabled' => $experimentalAreaEndsAt !== null,
    'title' => 'Experimentar a Educação Especial e Inclusão',
    'summary' => 'Como ter acesso à área durante a fase experimental, em que condições, o que inclui e o que acontece quando a experimentação termina.',
    'category' => 'Acompanhamento',
    'order' => 5,
    'content' => [
        'A área «Educação Especial e Inclusão» está em fase experimental. Pode experimentá-la gratuitamente até '.($experimentalAreaEndsAt === null ? '' : PublicExperimentalAreas::date($experimentalAreaEndsAt)).', inclusive.',
        $selfService
            ? 'COMO ATIVAR. Escolha «'.$joinLabel.'», no topo deste artigo. O mesmo botão está na página inicial do site do Lapispro, no bloco «Educação Especial e Inclusão»: aí, se ainda não tiver sessão iniciada, crie a sua conta ou entre, e continue a partir daí. Leia as condições, aceite-as e ative: a área fica disponível de imediato, e pode começar pelo primeiro aluno.'
            : 'COMO PEDIR ACESSO. Escolha «'.$joinLabel.'», no topo deste artigo. O mesmo botão está na página inicial do site do Lapispro, no bloco «Educação Especial e Inclusão»: aí, se ainda não tiver sessão iniciada, crie a sua conta ou entre, e continue a partir daí. O acesso é ativado pela plataforma depois do pedido. Enquanto o pedido estiver pendente, pode retirá-lo no mesmo ecrã ou em Configurações › Plano, e voltar a pedir mais tarde.',
        'QUEM PODE. A experimentação é para contas pessoais com um plano em vigor — o Base, gratuito, também serve. Numa conta de uma escola ou agrupamento, quem decide é a administração da instituição.',
        'AS CONDIÇÕES. Sem cartão de crédito. Sem compromisso de subscrição. Sem cobrança automática. A experimentação não muda o seu plano nem gasta o período experimental do Pro.',
        'O QUE INCLUI. A agenda e a organização dos apoios, o registo das sessões e intervenções, a definição e a monitorização de objetivos, as estratégias e medidas de apoio à aprendizagem, a colaboração entre profissionais autorizados e a preparação de sínteses e relatórios pedagógicos.',
        'SEM TURMA. Pode acompanhar um aluno mesmo que não lhe dê aulas numa turma: não precisa de criar uma turma nem um ano letivo artificial para começar.',
        'NO FIM DA EXPERIMENTAÇÃO. Quando a data termina, o que registou não se perde: continua a poder consultar e exportar o seu trabalho, mas deixa de poder alterar. Após a fase experimental, as funcionalidades especializadas continuarão disponíveis nos planos Pro e Institucional, sem suplemento.',
    ],
    'keywords' => ['educação especial', 'inclusão', 'experimentar', 'experimentação', 'fase experimental', 'pedir acesso', 'ativar', 'gratuito', 'acompanhamento', 'apoios'],
    'related' => ['accompaniment.class-guidance', 'account.plans'],
    'action' => $requestScreen === null ? null : ['label' => $joinLabel, 'href' => $requestScreen],
    'contexts' => [],
];

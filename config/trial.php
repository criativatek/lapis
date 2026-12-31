<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Voluntary Pro trial
    |--------------------------------------------------------------------------
    |
    | How many days a Personal organization's self-service Pro trial lasts.
    | See App\Support\Trial\TrialPolicy (the typed reader over this file) and
    | App\Services\Organizations\ChangeOrganizationPlan::startProTrial().
    |
    */

    'pro_days' => (int) env('TRIAL_PRO_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Avisos de fim do período experimental Pro
    |--------------------------------------------------------------------------
    |
    | O calendário (7, 3 e 1 dia antes e o dia do fim) conta-se a partir da
    | data EFETIVA de fim, no fuso da organização — ver
    | App\Support\Trial\TrialReminderSchedule. Ligado por omissão; estas chaves
    | existem para o desligar sem publicar.
    |
    |  - `enabled`: desliga tudo (faixa, Painel, Plano e emails).
    |  - `emails_enabled`: desliga só os emails; os avisos na aplicação ficam.
    |  - `ended_notice_days`: durante quantos dias depois do fim o aviso
    |    «terminou» continua na aplicação (até ser dispensado).
    |  - `ended_email_hours`: até quantas horas depois do fim ainda se envia o
    |    email do fim; passado isso não se envia (nada retroativo).
    |  - `email_retry_hours`: espera entre tentativas de um email que falhou
    |    (1 h, depois 4 h, depois 12 h — quatro tentativas, dentro da validade
    |    da etapa). Esgotadas, o email fica «falhou» e o Backoffice mostra-o.
    |  - `active_since`: o primeiro dia (AAAA-MM-DD, Lisboa) em que o mecanismo
    |    corre. Nenhum email de uma etapa que começou antes desse dia — nada
    |    retroativo na ativação. Sem valor, é o dia do primeiro registo em
    |    `trial_reminders` (a primeira passagem do comando ou a primeira
    |    dispensa).
    |
    */

    'reminders' => [
        'enabled' => (bool) env('LAPIS_TRIAL_REMINDERS_ENABLED', true),
        'emails_enabled' => (bool) env('LAPIS_TRIAL_REMINDER_EMAILS_ENABLED', true),
        'ended_notice_days' => 7,
        'ended_email_hours' => 48,
        'email_retry_hours' => [1, 4, 12],
        'active_since' => env('LAPIS_TRIAL_REMINDERS_ACTIVE_SINCE'),
    ],

];

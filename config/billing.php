<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Preços praticados, em cêntimos
    |--------------------------------------------------------------------------
    |
    | Por chave de plano. `float` nunca toca em dinheiro, pela mesma razão que
    | nunca toca numa classificação (§24.4).
    |
    | O Base é gratuito e o Institucional é sob consulta — nenhum dos dois está
    | aqui, e é isso que faz o checkout recusá-los, em vez de haver uma lista de
    | exclusões noutro sítio a ficar desactualizada.
    |
    | ISTO É O QUE SE PEDE AO CLIENTE, e não o que se conclui que ele pagou. O
    | `RecordSubscriptionPayment` continua a registar exactamente o valor que
    | entrou, venha ele daqui ou não.
    |
    */

    /*
    | Os preços e as condições comerciais públicas NÃO vêm do .env: são decisões
    | comerciais, revistas e versionadas com o código. Um .env antigo não pode
    | reverter uma campanha ou um preço sem ninguém o ver.
    */

    'prices' => [
        // Pro regular: preço final por 12 meses, sem renovação automática.
        'pro' => 4990,
    ],

    /*
    | Quantos meses cobre um preço do Pro — o regular e o de Membro Fundador
    | («primeiros 12 meses»). Os avisos do período experimental leem-no daqui
    | em vez de escreverem o número no texto.
    */

    'period_months' => 12,

    /*
    | A condição Membro Fundador: até 31 de março de 2027 (fim do dia, Lisboa,
    | inclusive) ou até 250 adesões elegíveis, o que ocorrer primeiro. O preço é
    | o dos primeiros 12 meses; nas renovações anuais consecutivas há um desconto
    | percentual sobre o preço regular então em vigor (ADR-0023).
    |
    | O SERVIDOR TEM DE SABER CONTAR. O número vivia só em `commercial.ts`, que
    | não conta nada — o 251.º comprador veria o preço de fundador numa página
    | sem forma de saber que era o 251.º. Ver App\Support\Commercial\FounderAvailability.
    */

    'founder' => [
        // Primeiros 12 meses, preço final.
        'price_cents' => 2990,
        'seats' => 250,
        // Inclusivo: um pedido feito nesse dia ainda conta.
        'deadline' => '2027-03-31',
        'renewal_discount_percent' => 20,
        // A partir de quantos dias antes do fim do período pago se oferece a
        // renovação na página do plano.
        'renewal_notice_days' => 30,

        /*
        | PRESERVAÇÃO DE UM COMPROMISSO (ADR-0023). Quem reservou o lugar ANTES
        | deste instante renova a 29,90 €. O guião de publicação define
        | BILLING_FOUNDER_LEGACY_UNTIL com o instante do deploy, no formato
        | «AAAA-MM-DD HH:MM:SS» (hora de Lisboa), e verifica-o com
        | `lapis:billing-check-founder-cutoff`; o mesmo valor data a versão dos
        | Termos que o descreve. Outro formato é tratado como ausente.
        |
        | SEM VALOR EM PRODUÇÃO, quem já tem lugar fica no regime antigo (o mais
        | favorável), e os Termos não descrevem os dois regimes. O valor por
        | omissão fora de produção é só para desenvolvimento e testes.
        */
        'legacy_until' => env('BILLING_FOUNDER_LEGACY_UNTIL', env('APP_ENV', 'production') === 'production' ? null : '2026-12-28 00:00:00'),
        'legacy_renewal_price_cents' => 2990,
    ],

    /*
    |--------------------------------------------------------------------------
    | Promoções por tempo limitado
    |--------------------------------------------------------------------------
    |
    | A landing diz «Gratuito no ano letivo 2026/27» sobre o plano Base
    | (`commercial.ts:69`, `LandingFaq.vue:67`, `LandingSeo.php:143`) e até aqui
    | isso não estava escrito em lado nenhum da base de dados: uma conta Base
    | criada hoje ficava com as quatro colunas de snapshot a NULL, e «quem
    | aderiu ao abrigo da promoção» era arqueologia sobre `created_at`.
    |
    | UMA DATA, NÃO DUAS. É ao mesmo tempo o fim do termo comercial e o fim da
    | janela de adesão, porque é isso que a frase promete: quem criar conta em
    | junho de 2027 ainda adere «no ano letivo 2026/27», e é gratuito até ao fim
    | desse mesmo ano letivo. Duas datas seriam duas promessas, e a página só
    | faz uma.
    |
    | O QUE ACONTECE DEPOIS DESTA DATA NÃO ESTÁ AQUI, e é deliberado
    | (ADR-0008 §8): `commercial_term_ends_at` é prova do que foi acordado e
    | nada no resolvedor de direitos a lê. Terminada a condição, a conta deve
    | uma conversa, não um corte de acesso.
    |
    */

    'promotions' => [
        'free_base' => [
            'enabled' => (bool) env('BILLING_FREE_BASE_ENABLED', true),
            // Fim do ano letivo 2026/27. Inclusivo: uma adesão feita nesse dia
            // ainda é feita ao abrigo da promoção.
            'ends_at' => env('BILLING_FREE_BASE_ENDS_AT', '2027-08-31'),
        ],
    ],

    /*
    | Anuidades cobradas antes da atual. Só servem para ler um registo manual
    | antigo sem datas de período: um valor que não seja uma anuidade não
    | estende a cobertura paga.
    */

    'previous_annual_prices_cents' => [4490],

    'currency' => env('BILLING_CURRENCY', 'EUR'),

    /*
    |--------------------------------------------------------------------------
    | Transferência bancária
    |--------------------------------------------------------------------------
    |
    | Não há gateway: o cliente transfere e um administrador confirma. É lento e
    | é honesto — e continuará a fazer sentido depois de haver gateway, porque é
    | assim que uma escola paga.
    |
    | FICA NO .env E NÃO NA BASE DE DADOS, ao contrário do SMTP e do endereço de
    | contacto. Um IBAN é para onde vai dinheiro: numa tabela, quem entrasse no
    | backoffice redirecionava os pagamentos sem tocar no servidor.
    |
    */

    'bank_transfer' => [
        'enabled' => (bool) env('BILLING_BANK_TRANSFER_ENABLED', true),
        'beneficiary' => env('BILLING_BANK_BENEFICIARY'),
        'iban' => env('BILLING_BANK_IBAN'),
        'bic' => env('BILLING_BANK_BIC'),

        // Quantos dias o pedido fica de pé (15). Não cobra nada por si — deixa de
        // aparecer nos alertas de pedidos por confirmar, e um pagamento que chegue
        // depois continua a poder ser confirmado no Backoffice, com aviso. A data
        // fica guardada no pedido (`subscription_payments.expires_at`) e é a que
        // o comprador vê no ecrã do pedido e no email. A reserva do lugar de
        // Membro Fundador e a do voucher usam a mesma janela.
        'window_days' => (int) env('BILLING_BANK_WINDOW_DAYS', 15),
    ],

    /*
    | O prefixo da referência que o cliente escreve na descrição da
    | transferência. É por ela que se liga uma linha do extrato a um pedido,
    | muitas vezes lida ao telefone — por isso curta e sem caracteres que se
    | confundam.
    */

    'reference_prefix' => env('BILLING_REFERENCE_PREFIX', 'LPRO'),

];

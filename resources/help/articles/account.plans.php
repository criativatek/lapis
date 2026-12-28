<?php

// resources/help/articles/account.plans.php
//
// Planos, condição Membro Fundador e renovação — só o que a página pública de
// preços já diz. NENHUM PREÇO, DATA OU NÚMERO DE LUGARES: vêm de
// config/billing.php (CommercialOffer) e um artigo que os repetisse ficaria
// falso no dia em que mudassem. O artigo remete para /planos e Definições › Plano.

return [
    'title' => 'Planos, Membro Fundador e renovação',
    'summary' => 'Onde ver o seu plano e os preços, o que é a condição Membro Fundador e como se renova a subscrição.',
    'category' => 'Conta e dados',
    'audience' => 'all',
    'order' => 40,
    'content' => [
        'Há três planos: Base, Pro e Institucional. O Institucional é para escolas e agrupamentos e ainda não está disponível para adesão. O que cada plano inclui, e os preços em vigor, estão na página pública «Planos»; o plano da sua conta está em Definições › Plano.',
        'O plano Pro é uma subscrição de 12 meses, sem renovação automática e sem pagamento mensal. Paga-se por transferência bancária: preenche os dados de faturação, recebe o IBAN e uma referência, e o plano é ativado depois de confirmada a entrada do pagamento. Até lá a conta mantém o plano que tinha.',
        'Membro Fundador é uma condição de adesão ao plano Pro, e não um plano diferente: as funcionalidades são as mesmas. Está disponível por tempo e por número de adesões limitados — o prazo, os lugares e o preço estão na página «Planos».',
        'RENOVAR COMO FUNDADOR. Nas renovações anuais consecutivas há um desconto sobre o preço regular em vigor, indicado na página «Planos». Quem adquiriu o lugar antes da alteração das condições mantém a condição mais favorável; a página Definições › Plano diz qual se aplica à sua conta.',
        'A renovação não é automática: é pedida em Definições › Plano, onde o botão aparece perto do fim do período pago. É consecutiva quando o pedido é feito até ao último dia desse período e o pagamento é feito dentro do prazo indicado no pedido. Se houver uma interrupção, o benefício de renovação perde-se.',
        'Terminar ou não renovar um plano superior não elimina dados: as funcionalidades correspondentes deixam de estar disponíveis e o que registou continua guardado.',
        'Educação Especial e Inclusão e Ensino Superior estão em fase experimental: não vêm incluídos automaticamente em nenhum plano e o acesso é ativado caso a caso. Para saber como ter acesso, fale connosco através do Suporte.',
    ],
    'keywords' => ['plano', 'planos', 'preço', 'preços', 'pro', 'fundador', 'renovação', 'renovar', 'subscrição', 'pagamento', 'transferência'],
    'related' => ['data.export'],
    'contexts' => [],
];

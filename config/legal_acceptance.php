<?php

/*
|--------------------------------------------------------------------------
| A aceitação transversal e as condições específicas das áreas
|--------------------------------------------------------------------------
|
| Com a versão dos Termos que inclui a Declaração de Responsabilidade do Utilizador em vigor
| (`lapis.legal.terms_responsibility_effective_from`), a declaração aceita-se UMA vez, na caixa única
| (App\Support\Legal\TransversalAcceptance), e as condições específicas de uma área deixam de a
| repetir: remetem para ela. Também deixam de voltar a aceitar os Termos, o Acordo e a Política, que já
| foram aceites na caixa única.
|
| Cada área passa a ter uma versão DERIVADA da sua (`<versão>` + `version_suffix`): o mesmo texto, com
| a declaração própria da área (o item e a secção com `id` `responsibility_declaration`, quando
| existem) substituída pela remissão abaixo, e a frase da caixa substituída pela desta configuração.
| As aceitações da versão de base CONTINUAM A VALER na derivada — a diferença é só a remissão para uma
| declaração que toda a gente aceita na caixa única — e ninguém tem de aceitar outra vez.
|
| Mudar QUALQUER texto deste ficheiro obriga a mudar o `version_suffix` (um teste prende-os).
|
*/

return [
    'version_suffix' => '+declaracao-nos-termos-1',

    'experimental_areas' => [
        'item' => [
            'title' => 'Declaração de Responsabilidade do Utilizador.',
            'body' => 'Aplica-se a declaração dos Termos de Utilização, aceite uma vez para todo o Lapispro; estas condições não a repetem.',
        ],
        'section' => [
            'heading' => 'Declaração de Responsabilidade do Utilizador',
            'body' => [
                'Aplica-se a esta área a Declaração de Responsabilidade do Utilizador, que faz parte dos Termos de Utilização (secção «Declaração de Responsabilidade do Utilizador») e que se aceita uma vez para todo o Lapispro. Estas condições não a repetem nem lhe acrescentam outra.',
            ],
        ],
        'acceptance' => [
            'accompaniment' => 'Li e aceito as condições específicas da experimentação da Educação Especial e Inclusão.',
        ],
    ],

    'higher_education' => [
        'acceptance' => [
            'synthetic' => 'Li e aceito as condições da fase experimental do Ensino Superior.',
            'real_data' => 'Li e aceito as Condições específicas do Ensino Superior.',
        ],
    ],
];

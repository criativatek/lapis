<?php

// resources/help/articles/demo.class.php
//
// Confirmado em App\Http\Controllers\Demo, App\Http\Middleware\RequireDemoClass e
// em resources/js/pages/demo, components/demo e components/dashboard (EntryPaths,
// DemoLink). Com `lapis.demo_class_enabled` desligada o artigo não existe.

return [
    'enabled' => (bool) config('lapis.demo_class_enabled', false),
    'demo_entry' => true,
    'title' => 'Explorar a turma de demonstração',
    'summary' => 'Uma turma com alunos e resultados inventados, para experimentar a pauta sem tocar no seu trabalho.',
    'category' => 'Começar',
    'order' => 20,
    'content' => [
        'A turma de demonstração é uma turma de exemplo, com alunos e resultados inventados. Serve para ver a pauta, os resultados por domínio, a correção de uma avaliação, a evolução de um aluno e a preparação de uma reunião, sem ter de criar nada.',
        'Está sempre em Configuração e ajuda › Ajuda › «Turma de demonstração», na barra lateral. Também se abre no Painel: numa conta nova, em «Experimentar com uma turma de exemplo»; nos outros casos, na ligação «Turma de demonstração», no fim do Painel.',
        'A pauta aparece em primeiro lugar. Em «Experimentar alterações» pode ver exemplos já preparados ou mudar classificações, estados e ponderações e ver o que muda. Para voltar ao início, use «Repor o exemplo».',
        'O que experimenta não fica guardado e não altera o seu trabalho: as suas turmas, alunos, classificações e perfis ficam como estavam.',
        'A única exceção é «Usar este perfil como ponto de partida», na pauta: depois de confirmar, cria um perfil de avaliação seu, em rascunho, com os domínios, as ponderações de exemplo e a escala, sem alunos nem classificações. Os domínios que ainda não existam ficam criados na disciplina escolhida. O perfil não fica ativo nem associado a nenhuma turma.',
    ],
    'keywords' => ['demonstração', 'turma de demonstração', 'turma de exemplo', 'exemplo', 'experimentar', 'dados fictícios'],
    'related' => ['getting-started', 'assessment.profiles'],
    'contexts' => [],
];

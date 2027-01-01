<?php

// resources/help/articles/data.export.php
//
// Confirmado em App\Http\Controllers\DataExportController — route
// 'data-exports.index'/'data-exports.store'/'data-exports.download', e no
// próprio docblock do controlador: «disponível em cada plano — é
// portabilidade, não uma funcionalidade paga».
//
// Repor: a rota 'data-imports.*' exige `module:data_backup_restore`
// (routes/web.php), que todos os planos incluem. O histórico das exportações
// anteriores é `data_backup_history`, do Pro e do Institucional
// (DataExportController::index). A exportação — as três rotas acima — continua
// sem gate nenhum e o texto continua a dizê-lo.

return [
    'title' => 'Exportar os seus dados',
    'summary' => 'Como gerar e transferir uma cópia dos seus dados, disponível em qualquer plano.',
    'category' => 'Conta e dados',
    'audience' => 'all',
    'order' => 10,
    'content' => [
        'Pode gerar, a qualquer momento, uma exportação com os dados da sua organização — turmas, alunos, avaliações, resultados e o resto do que registou.',
        'A partir da versão 0.145.0 a exportação inclui também as aulas das suas turmas: grupos (T1/T2), horário, aulas canceladas, sumários, planificações e a assiduidade (Presente/Falta). Uma exportação gerada antes dessa versão continua a poder ser reposta, mas não traz aulas nem assiduidade.',
        'A exportação é gerada como um ficheiro compactado (.zip) e fica disponível para transferir durante 24 horas; depois disso é eliminada automaticamente.',
        'Esta funcionalidade está disponível em qualquer plano — é uma forma de garantir que os seus dados são sempre seus e sempre portáveis, não uma funcionalidade paga.',
        'A exportação reflete apenas os dados a que já tem acesso através da sua conta — não acrescenta nem revela nada que não pudesse já consultar na aplicação.',
        'Repor esses dados mais tarde — na mesma organização ou numa nova — faz-se através da importação de dados, a partir de uma exportação gerada anteriormente, em qualquer plano. Antes de gravar alguma coisa, o Lapispro mostra-lhe o que vai acrescentar. No plano Pro, a lista das exportações guarda também as anteriores; no Base mostra as que ainda pode transferir.',
        'Por omissão, repor uma cópia só acrescenta o que falta: o que já está na conta fica como está. Se alterou por engano, depois de fazer a cópia, uma pontuação, um comentário sobre um aluno ou o texto de um registo, a pré-visualização mostra-os em «Registos alterados depois da cópia» e pode escolher repor os valores da cópia, marcando a caixa e confirmando. Os valores de hoje desses registos só se recuperam com uma cópia feita antes; se alguma coisa falhar durante o restauro, nada é gravado. Só se substitui o que pode alterar nas turmas que leciona.',
        'Ao pedir a exportação, pode escolher incluir as fotografias dos alunos inscritos nas suas turmas (as de alunos que já saíram ou concluíram não vão) e o logótipo da escola (o logótipo, só se for o responsável da conta). Vem desligado: as fotografias de alunos, muitos deles menores, passam a circular no ficheiro, que fica também maior. Com a palavra-passe, vão protegidas como o resto. Ao repor, as fotografias só entram nos alunos que ficam sem fotografia e o logótipo numa escola sem logótipo.',
        'O restauro pelo Lapispro aceita cópias até um certo tamanho, que a página «Importar dados» indica. Uma cópia com fotografias pode passar esse limite: nesse caso, a exportação avisa logo, antes de a transferir. Essa cópia continua a abrir fora do Lapispro, num programa de ZIP (com a palavra-passe, como explica a ajuda «Cópias de segurança com palavra-passe»); para a poder repor aqui, exporte de novo sem fotografias.',
        'Atenção ao tamanho: se o histórico das pautas guardadas e dos momentos de consolidação não couber no tamanho que o restauro lê, a exportação é gerada sem ele. Isso é dito ao gerar, na lista de exportações, no ficheiro (README.txt) e, ao repor, no ecrã de importação. Esses dados continuam na sua conta, o resto restaura-se normalmente, mas esse ficheiro não deve ser guardado como cópia integral.',
    ],
    'keywords' => ['exportar', 'exportação', 'dados', 'backup', 'cópia de segurança', 'portabilidade', 'aulas', 'assiduidade', 'restaurar', 'repor', 'restauro', 'substituir', 'repor valores'],
    'related' => ['reports.view', 'data.encrypted-backup'],
    'contexts' => ['data-exports.index', 'data-imports.create'],
];

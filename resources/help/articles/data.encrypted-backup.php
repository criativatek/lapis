<?php

// resources/help/articles/data.encrypted-backup.php
//
// Confirmado em App\Support\Backup\EncryptedBackup (o formato e o LEIA-ME.txt) e em
// App\Http\Controllers\DataExportController::store (proteção por omissão na página, palavra-passe
// com pelo menos 12 caracteres, chave de recuperação mostrada uma vez, reutilizável) e
// DataImportController::store (o restauro pede a palavra-passe ou a chave, num só campo).

return [
    'title' => 'Cópias de segurança com palavra-passe',
    'summary' => 'Como proteger a cópia dos seus dados, guardar a chave de recuperação e abrir a cópia, também sem o Lapispro.',
    'category' => 'Conta e dados',
    'audience' => 'all',
    'order' => 11,
    'content' => [
        'A cópia dos seus dados leva informação sobre os seus alunos. Por isso, ao pedir a exportação, a opção «Proteger a cópia com uma palavra-passe» vem marcada. Pode desmarcá-la, mas então quem tiver o ficheiro pode ler tudo o que ele contém.',
        'Escolha uma palavra-passe com 12 a 99 caracteres, sem acentos nem «ç» (o 7-Zip para Windows não os lê da mesma forma, e a cópia deixaria de abrir sem o Lapispro); uma frase que só conheça é mais segura do que uma palavra curta. O Lapispro usa-a no momento de proteger a cópia e não a guarda em lado nenhum.',
        'Ao mesmo tempo recebe uma chave de recuperação: oito grupos de cinco letras e números. Aparece uma só vez. Guarde-a num sítio seguro, fora do computador onde guarda a cópia, por exemplo impressa. Se esquecer a palavra-passe, é a única forma de abrir a cópia: nem a equipa do Lapispro a consegue abrir sem uma das duas. Nas cópias seguintes pode usar a mesma chave de recuperação, se preferir guardar só uma; nesse caso, a palavra-passe mais fraca de todas essas cópias abre-as a todas. Uma chave mal escrita é quase sempre recusada: tem dois símbolos de controlo.',
        'Para repor a cópia no Lapispro, carregue o ficheiro em «Importar dados» e escreva a palavra-passe ou a chave de recuperação no mesmo campo.',
        'Para abrir a cópia sem o Lapispro — por exemplo, se um dia o serviço deixar de existir —, use um programa que leia ZIP com AES-256: o 7-Zip no Windows, o Keka no macOS ou o comando 7z no Linux. O explorador de ficheiros do Windows e o Arquivador do macOS não abrem este tipo de ZIP.',
        'Com a chave de recuperação: abra «copia-cifrada.zip», escreva a chave (com os hífenes, em maiúsculas) e extraia «copia-lapispro.zip». É a cópia normal, com a folha de cálculo, o backup-lapis.json, os relatórios em PDF e o README.txt.',
        'Com a palavra-passe: abra primeiro «abrir-com-palavra-passe.zip» com a palavra-passe; lá dentro está a chave de recuperação, e a partir daí segue os passos de cima. O ficheiro LEIA-ME.txt, dentro da cópia, repete estes passos.',
        'Depois de aberta, a cópia fica em claro no seu computador: apague os ficheiros extraídos quando já não precisar deles.',
        'A proteção é do ficheiro, fora do Lapispro. Para gerar a cópia e para a restaurar, o servidor do Lapispro trata os dados em claro, como sempre trata os dados da sua conta; a palavra-passe e a chave passam por ele nesse momento e não ficam guardadas. Durante um restauro por confirmar, a análise do ficheiro fica guardada cifrada no servidor até confirmar, cancelar ou expirar.',
    ],
    'keywords' => ['palavra-passe', 'cifra', 'cifrada', 'proteger', 'chave de recuperação', 'cópia de segurança', 'backup', '7-zip', 'abrir cópia', 'restaurar'],
    'related' => ['data.export'],
    'contexts' => ['data-exports.index', 'data-imports.create'],
];

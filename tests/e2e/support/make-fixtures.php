<?php

/**
 * Os ficheiros fictícios que os testes no browser carregam, gerados pelos mesmos
 * construtores que os testes PHP usam. Uso: php make-fixtures.php <pasta>
 */

use Tests\Support\DocxFixtureBuilder;
use Tests\Support\RosterFixture;

require __DIR__.'/../../../vendor/autoload.php';

$target = $argv[1] ?? __DIR__.'/../.auth';

copy((new RosterFixture)->build(), $target.'/lista.xlsx');
copy(DocxFixtureBuilder::build([
    ['name' => 'Maria Teste', 'imageBytes' => DocxFixtureBuilder::tinyJpeg()],
]), $target.'/fotos.docx');

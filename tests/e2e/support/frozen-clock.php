<?php

use Carbon\Carbon;

/**
 * Data fixa, para as imagens de referência e a acessibilidade: o pedido que traz
 * `X-E2E-Now` é atendido como se fosse esse instante, e o seeder corre nele
 * (`E2E_SEED_NOW`), para as datas gravadas não mudarem de execução para execução.
 *
 * Carregado por `auto_prepend_file` apenas pelo servidor dos testes no browser
 * (serve.mjs); a aplicação não sabe que existe.
 */
// Diz de que servidor vem a resposta: outro worktree pode ocupar a mesma porta.
$e2eInstance = getenv('E2E_INSTANCE');

if (is_string($e2eInstance) && $e2eInstance !== '') {
    header('X-E2E-Instance: '.$e2eInstance);
}

$e2eNow = $_SERVER['HTTP_X_E2E_NOW'] ?? getenv('E2E_SEED_NOW');

if (is_string($e2eNow) && $e2eNow !== '') {
    require_once __DIR__.'/../../../vendor/autoload.php';

    Carbon::setTestNow($e2eNow);
}

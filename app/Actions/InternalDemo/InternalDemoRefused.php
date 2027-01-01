<?php

namespace App\Actions\InternalDemo;

use RuntimeException;

/**
 * Uma recusa da própria `ProvisionInternalDemoAccount`, com uma frase escrita aqui e sem dados.
 * É a única mensagem que o comando imprime: qualquer outra exceção (uma `QueryException`, por
 * exemplo, que leva o SQL e os valores) só mostra a classe.
 */
final class InternalDemoRefused extends RuntimeException {}

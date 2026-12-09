<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;
use Illuminate\Support\Carbon;

/**
 * O PONTO ONDE O INÍCIO DE UM ACOMPANHAMENTO PODE SER RECUSADO (E13): o início não se
 * move para depois de registos que dependem dele (sessões do aluno antes do novo início,
 * por exemplo). Nesta versão não existe nenhum — o guarda está vazio e devolve «pode».
 *
 * O incremento seguinte liga-se aqui, sem tocar na ação nem nos controladores:
 * `StartMoveGuard::register(fn (Accompaniment $a, Carbon $newStart): ?string => …)`,
 * devolvendo a frase (fixa, sem texto de ninguém) que explica a recusa, ou null.
 */
final class StartMoveGuard
{
    /** @var array<int|string, callable(Accompaniment, Carbon): ?string> */
    private static array $checks = [];

    /**
     * Com `$key`, o registo é IDEMPOTENTE: registar outra vez a mesma chave substitui, nunca
     * acrescenta — um fornecedor de serviços que arranca em cada pedido (e em cada teste) não
     * faz a lista crescer.
     *
     * @param  callable(Accompaniment, Carbon): ?string  $check
     */
    public static function register(callable $check, ?string $key = null): void
    {
        if ($key === null) {
            self::$checks[] = $check;

            return;
        }

        self::$checks[$key] = $check;
    }

    /** Para os testes. */
    public static function flush(): void
    {
        self::$checks = [];
    }

    /**
     * A razão pela qual o início não pode passar para `$newStart`, ou null. Só se pergunta
     * quando o início anda PARA DEPOIS: antecipá-lo nunca deixa um registo sem cobertura.
     */
    public static function refusal(Accompaniment $accompaniment, Carbon $newStart): ?string
    {
        if (! $newStart->greaterThan($accompaniment->starts_on)) {
            return null;
        }

        foreach (self::$checks as $check) {
            $reason = $check($accompaniment, $newStart);

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }
}

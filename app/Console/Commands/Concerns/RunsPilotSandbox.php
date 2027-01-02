<?php

namespace App\Console\Commands\Concerns;

use App\Actions\InternalDemo\InternalDemoRefused;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/** O que os comandos da organização de ensaio têm em comum. NUNCA imprimem nomes nem emails. */
trait RunsPilotSandbox
{
    protected function userOption(): ?int
    {
        $value = $this->option('user');

        return $value === null ? null : (int) $value;
    }

    protected function operator(int $id): ?User
    {
        $operator = User::query()->whereKey($id)->first();

        return $operator?->isPlatformAdmin() === true ? $operator : null;
    }

    protected function invalidOperator(): int
    {
        $this->line('RESULTADO=ERRO motivo=operador_invalido (--operator tem de ser um administrador da plataforma)');

        return self::INVALID;
    }

    protected function refused(Throwable $exception): int
    {
        // Só as recusas do próprio código têm frase: outra exceção pode levar valores no texto.
        if (! $exception instanceof InternalDemoRefused) {
            Log::error('pilot_sandbox.failed', ['exception' => $exception::class, 'file' => basename($exception->getFile()), 'line' => $exception->getLine()]);
        }

        $this->line('RESULTADO=ERRO motivo='.($exception instanceof InternalDemoRefused ? $exception->getMessage() : $exception::class));

        return self::FAILURE;
    }
}

<?php

namespace App\Console\Commands;

use App\Actions\InternalDemo\InternalDemoRefused;
use App\Actions\InternalDemo\ProvisionInternalDemoAccount;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cria ou completa a conta de demonstração interna (docs/conta-demonstracao-interna.md).
 *
 * SEM `--apply` SÓ DESCREVE: diz, passo a passo, o que existe e o que seria
 * criado, e não escreve nada. Com `--apply`, cria o que falta numa transação e
 * audita em nome de `--operator-id` (obrigatório: um administrador da
 * plataforma). Idempotente: correr de novo não cria nada em duplicado.
 *
 * O QUE IMPRIME: linhas `chave=valor` para um guião — passos, identificadores
 * técnicos (ids e ULID) e `RESULTADO=OK`. NUNCA nomes, emails nem palavra-passe:
 * a palavra-passe da conta é aleatória e ninguém a conhece; entra-se pelo
 * acesso técnico do Backoffice.
 */
class CreateInternalDemoAccount extends Command
{
    protected $signature = 'lapis:demo-account:create
                            {--operator-id= : O id do administrador da plataforma em nome de quem fica o rasto (obrigatório com --apply)}
                            {--apply : Cria o que falta. Sem esta opção, só diz o que faria.}';

    protected $description = 'Cria ou completa a conta de demonstração interna (dados fictícios, fora dos indicadores, sem emails, isolada)';

    public function handle(ProvisionInternalDemoAccount $provision): int
    {
        $apply = (bool) $this->option('apply');
        $operator = null;

        if ($apply) {
            $operator = User::query()->whereKey((int) $this->option('operator-id'))->first();

            if ($operator === null || ! $operator->isPlatformAdmin()) {
                $this->line('RESULTADO=ERRO motivo=operador_invalido (--operator-id tem de ser um administrador da plataforma)');

                return self::INVALID;
            }
        }

        try {
            $result = $apply ? $provision->apply($operator) : $provision->describe();
        } catch (Throwable $exception) {
            // Só as recusas do próprio código têm frase; qualquer outra exceção (uma QueryException leva
            // o SQL com os valores) só diz a classe.
            $message = $exception instanceof InternalDemoRefused ? $exception->getMessage() : $exception::class;

            // Um rasto para o diagnóstico, sem a mensagem (`report()` levá-la-ia, com o SQL e os valores).
            if (! $exception instanceof InternalDemoRefused) {
                Log::error('demo_account.create_failed', ['exception' => $exception::class, 'file' => basename($exception->getFile()), 'line' => $exception->getLine()]);
            }
            $this->line('RESULTADO=ERRO motivo='.$message);

            return self::FAILURE;
        }

        $this->line('modo='.($apply ? 'aplicar' : 'descrever'));

        if (! $apply && ($result['refusal'] ?? null) !== null) {
            $this->line('impedimento='.$result['refusal']);
        }

        foreach ($result['steps'] as $step => $state) {
            $this->line('passo_'.$step.'='.$state);
        }

        foreach ($result['ids'] as $key => $value) {
            $this->line($key.'='.($value ?? '-'));
        }

        if (! $apply && ($result['refusal'] ?? null) !== null) {
            $this->line('RESULTADO=IMPEDIDO');

            return self::FAILURE;
        }

        $this->line($apply ? 'RESULTADO=OK' : 'RESULTADO=DESCRITO (nada alterado)');

        return self::SUCCESS;
    }
}

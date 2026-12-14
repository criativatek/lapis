<?php

namespace App\Support\Accounts;

use RuntimeException;

class AccountClosureException extends RuntimeException
{
    public static function alreadyRequested(): self
    {
        return new self(__('Já pediu o encerramento desta conta.'));
    }

    public static function notRequested(): self
    {
        return new self(__('Esta conta não tem nenhum pedido de encerramento em curso.'));
    }

    public static function noLongerRecoverable(): self
    {
        return new self(__('O prazo de recuperação desta conta já terminou.'));
    }

    public static function ownsInstitution(): self
    {
        return new self(__('Antes de encerrar a sua conta, transfira a responsabilidade das organizações institucionais que gere.'));
    }

    public static function taughtInInstitution(): self
    {
        return new self(__('Lecionou turmas de uma instituição, e o histórico dessas turmas conserva-se: a conta não pode ser eliminada de imediato. Peça o encerramento da conta, que retira os seus dados pessoais no fim do prazo, ou fale com a instituição.'));
    }

    public static function hasRecords(): self
    {
        return new self(__('Esta conta tem registos que se conservam e não pode ser eliminada de imediato. Peça o encerramento da conta, que retira os seus dados pessoais no fim do prazo.'));
    }
}

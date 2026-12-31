<?php

namespace App\Console\Commands;

use App\Actions\Sharing\MaterialShareInvitations;
use Illuminate\Console\Command;

/**
 * Para o CONTACTO DE PRIVACIDADE: registar (ou, com `--retirar`, retirar) o pedido de um endereço para
 * não receber convites de partilha de materiais (docs/partilha-de-materiais-entre-contas.md, §7; Política,
 * «Convites de partilha a quem não tem conta»). Guarda-se só o índice cego do endereço canónico — também
 * as variantes `+sufixo` e, no Gmail, com pontos. O endereço nunca é guardado nem escrito na saída.
 */
class MaterialShareOptOut extends Command
{
    protected $signature = 'lapis:material-share-opt-out {email : O endereço da pessoa (não é guardado)} {--retirar : Retira o pedido, a pedido da própria pessoa}';

    protected $description = 'Regista (ou retira) o pedido de um endereço para não receber convites de partilha de materiais';

    public function handle(MaterialShareInvitations $invitations): int
    {
        $argument = $this->argument('email');
        $email = is_string($argument) ? mb_strtolower(trim($argument)) : '';

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('O valor indicado não é um endereço de e-mail válido. Nada foi alterado.');

            return self::INVALID;
        }

        if ($this->option('retirar')) {
            $this->info($invitations->withdrawOptOut($email)
                ? 'Pedido retirado: este endereço pode voltar a receber convites de partilha.'
                : 'Não havia pedido registado para este endereço. Nada foi alterado.');

            return self::SUCCESS;
        }

        $this->info($invitations->optOut($email)
            ? 'Pedido registado: este endereço deixa de receber convites de partilha de materiais.'
            : 'O pedido já estava registado para este endereço. Nada foi alterado.');

        return self::SUCCESS;
    }
}

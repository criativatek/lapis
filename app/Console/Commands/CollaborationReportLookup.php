<?php

namespace App\Console\Commands;

use App\Models\CollaborationInvitation;
use App\Models\DirectCollaborationRequest;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Para o SUPORTE tratar uma denúncia da colaboração entre contas (docs/colaboracao-entre-contas-pessoais.md,
 * secção 8): a partir da referência técnica do pedido de suporte (`colaboracao-convite:<ULID>` ou
 * `colaboracao-pedido:<ULID>`), mostra o tipo, o estado, as datas e as CONTAS envolvidas — o nome e a
 * organização pessoal de cada uma, que é a chave da ficha da conta no backoffice.
 *
 * NUNCA O CONTEÚDO: nem a linha de apresentação, nem o texto do pedido, nem a identificação do aluno, nem as
 * notas, nem o endereço convidado. O que fazer com a conta denunciada é decisão do operador, pelas ferramentas
 * do backoffice que já existem (desativar a conta, por exemplo). Só leitura.
 */
class CollaborationReportLookup extends Command
{
    protected $signature = 'collaboration:report-lookup {reference : colaboracao-convite:<ULID> ou colaboracao-pedido:<ULID>}';

    protected $description = 'Mostra as contas envolvidas num convite ou pedido denunciado, sem o conteúdo';

    public function handle(): int
    {
        $reference = trim((string) $this->argument('reference'));

        if (preg_match('/^colaboracao-(convite|pedido):([0-9A-HJKMNP-TV-Z]{26})$/i', $reference, $match) !== 1) {
            $this->error('Referência inválida. Esperado: colaboracao-convite:<ULID> ou colaboracao-pedido:<ULID>.');

            return self::INVALID;
        }

        $ulid = strtolower($match[2]);

        if (strtolower($match[1]) === 'convite') {
            /** @var CollaborationInvitation|null $invitation */
            $invitation = CollaborationInvitation::query()->where('ulid', $ulid)->with(['inviter', 'invitee'])->first();

            if ($invitation === null) {
                $this->warn('Convite não encontrado (pode já ter sido eliminado pela conservação ou pelo encerramento de uma conta).');

                return self::FAILURE;
            }

            $this->table(['Campo', 'Valor'], [
                ['Tipo', 'Convite ('.($invitation->by_name ? 'pesquisa pelo nome' : $invitation->channel->value).')'],
                ['Estado', $invitation->status->value],
                ['Criado em', $invitation->created_at->toIso8601String()],
                ['Válido até', $invitation->expires_at->toIso8601String()],
                ['Quem convidou', $this->account($invitation->inviter)],
                [$invitation->by_name ? 'Quem foi convidado' : 'Quem aceitou', $this->account($invitation->invitee)],
            ]);

            return self::SUCCESS;
        }

        /** @var DirectCollaborationRequest|null $request */
        $request = DirectCollaborationRequest::query()->where('ulid', $ulid)->with(['requester', 'recipient'])->first();

        if ($request === null) {
            $this->warn('Pedido não encontrado.');

            return self::FAILURE;
        }

        $this->table(['Campo', 'Valor'], [
            ['Tipo', 'Pedido direto ('.$request->kind->value.')'],
            ['Estado', $request->status->value],
            ['Criado em', $request->created_at->toIso8601String()],
            ['Quem pediu', $this->account($request->requester)],
            ['Destinatário', $this->account($request->recipient)],
        ]);

        return self::SUCCESS;
    }

    private function account(?User $user): string
    {
        if ($user === null) {
            return '—';
        }

        if ($user->anonymized_at !== null) {
            return 'Conta encerrada';
        }

        $organization = $user->personalOrganization();

        return $user->name.' · organização pessoal '.($organization->ulid ?? '—');
    }
}

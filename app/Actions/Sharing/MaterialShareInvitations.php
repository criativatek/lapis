<?php

namespace App\Actions\Sharing;

use App\Mail\MaterialShareInvitationMail;
use App\Models\CollaborationInvitationStatus;
use App\Models\CrossAccountShare;
use App\Models\MaterialShareOptOut;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Collaboration\ContactDetails;
use App\Support\Sharing\MaterialSharing;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * CONVITES DE PARTILHA A QUEM NÃO TEM CONTA (docs/partilha-de-materiais-entre-contas.md, «Convites a
 * quem não tem conta»; Política, secção com o mesmo nome). Só com MaterialSharing::invitationsEnabled().
 *
 * O ENVIO é o da partilha (CrossAccountShares::send). Depois da resposta, se o endereço não for de
 * nenhuma conta, `deliver` manda UM ÚNICO email transacional por partilha: o nome da conta de quem
 * partilha, quem trata os dados, porque recebe, como recusar e opor-se, e a Política — nunca a
 * mensagem, o título ou o conteúdo, nunca conteúdo comercial.
 *
 * NADA DISTO SE VÊ DE FORA, NEM PELOS LIMITES. O endereço optou por não receber, um limite foi atingido
 * ou a conta está suspensa por recusas: o convite simplesmente não sai, e a resposta a quem enviou foi a
 * mesma. Os limites de quem convida (por dia, à espera, suspensão) contam TODAS as partilhas que fez —
 * a contas existentes, a endereços sem conta, com convite ou sem ele —, para que quem envia não possa
 * saber, pelos convites que os seus próprios endereços recebem, se um outro endereço tinha conta. Só o
 * limite por endereço conta os convites que saíram de facto (`invited_at`), pelo endereço canónico.
 *
 * O TOKEN tem 40 carateres aleatórios e só o hash fica na base de dados (`token_hash`). Serve enquanto a
 * partilha espera resposta; depois de recusada, continua a servir, até ao fim da validade, só para pedir
 * que não se volte a escrever ao endereço. Aceitar, retirar, expirar, opor-se ou o encerramento de quem
 * enviou apagam-no. O token NÃO ACEITA NADA SOZINHO: a partilha só aparece na conta criada e confirmada
 * com o mesmo endereço (o índice cego), como a qualquer outra conta.
 */
final class MaterialShareInvitations
{
    public function __construct(private readonly AuditLog $audit) {}

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function validToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1;
    }

    /**
     * Entrega o convite da partilha `$shareId` ao endereço `$email` — já depois da resposta a quem
     * enviou (dentro de um `defer`). Não faz nada se o endereço já for de uma conta, se a partilha deixou
     * de esperar resposta, se já houve convite para ela, ou se uma regra trava. Uma falha de entrega fica
     * no registo técnico e não interrompe nada.
     *
     * O limite por endereço conta convites de TODAS as contas: dois envios ao mesmo endereço ao mesmo
     * tempo serializam-se num bloqueio pelo endereço canónico (`Cache::lock`, na base de dados em
     * produção), tomado fora da transação.
     */
    public function deliver(int $shareId, int $senderId, string $email): void
    {
        $email = mb_strtolower(trim($email));

        if (! MaterialSharing::invitationsEnabled()) {
            return;
        }

        $addressHash = MaterialSharing::invitationAddressHash($email);

        try {
            if (self::addressHasAccount($email)) {
                return;
            }

            /** @var array{token: string, sender_name: string, expires_at: CarbonInterface}|null $delivery */
            $delivery = Cache::lock('material-share-invitation:'.$addressHash, 30)
                ->block(10, fn (): ?array => DB::transaction(fn (): ?array => $this->reserve($shareId, $senderId, $email, $addressHash)));
        } catch (LockTimeoutException $exception) {
            Log::warning('Convite de partilha não entregue: bloqueio do endereço ocupado.', ['share_id' => $shareId, 'exception' => $exception::class]);

            return;
        } catch (Throwable $exception) {
            // Só ids e a classe: a mensagem de um erro da base de dados pode trazer o endereço.
            Log::warning('Convite de partilha não entregue: erro ao preparar o convite.', ['share_id' => $shareId, 'exception' => $exception::class]);

            return;
        }

        if ($delivery === null) {
            return;
        }

        try {
            Mail::to($email)->send(new MaterialShareInvitationMail($delivery['sender_name'], $delivery['token'], $delivery['expires_at']));
        } catch (Throwable $exception) {
            // Só ids e a classe: a mensagem de um erro de envio pode trazer o endereço.
            Log::warning('Convite de partilha não entregue: falha no envio do email.', ['share_id' => $shareId, 'exception' => $exception::class]);
            $this->release($shareId, $delivery['token']);
        }
    }

    /**
     * O convite não chegou a sair: a partilha volta a não ter convite, para não contar no limite do
     * endereço nem travar, por repetição, um convite seguinte. A mensagem de auditoria fica.
     */
    private function release(int $shareId, string $token): void
    {
        try {
            CrossAccountShare::query()
                ->whereKey($shareId)
                ->where('token_hash', self::tokenHash($token))
                ->update(['token_hash' => null, 'invited_at' => null, 'invitation_address_hash' => null]);
        } catch (Throwable $exception) {
            Log::warning('Convite de partilha: não foi possível anular o convite que não saiu.', ['share_id' => $shareId, 'exception' => $exception::class]);
        }
    }

    /**
     * A partilha deste token, enquanto o token serve: com convite, dentro da validade, à espera de
     * resposta ou recusada (então só para se opor). Nulo em qualquer outro caso.
     */
    public function forTokenHash(string $tokenHash): ?CrossAccountShare
    {
        return CrossAccountShare::query()
            ->ofInstruments()
            ->where('token_hash', $tokenHash)
            ->whereNotNull('invited_at')
            ->where('expires_at', '>', now())
            ->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value])
            ->first();
    }

    /** À espera de resposta, dentro da validade, de quem tem a conta ativa: o convite ainda se pode aceitar. */
    public function isOpen(CrossAccountShare $share): bool
    {
        return $share->isOpen()
            && CrossAccountShare::query()->whereKey($share->getKey())->fromActiveSenders()->exists();
    }

    /** O endereço do convite já pediu para não receber convites de partilha. */
    public function optedOut(CrossAccountShare $share): bool
    {
        return is_string($share->invitation_address_hash)
            && MaterialShareOptOut::query()->where('address_hash', $share->invitation_address_hash)->exists();
    }

    /**
     * Responder pelo convite, sem conta: recusar a partilha (se ainda espera resposta) e, com `$optOut`,
     * pedir para não voltar a receber convites (também depois de a ter recusado, até ao fim da validade).
     * Para quem enviou nada muda até ao fim da validade, como numa recusa dentro da aplicação. Só responde
     * se o token for o da partilha que a página mostrou (`$shareUlid`).
     *
     * @return 'declined'|'opted_out'|'invalid'
     */
    public function respond(string $tokenHash, string $shareUlid, bool $optOut): string
    {
        return DB::transaction(function () use ($tokenHash, $shareUlid, $optOut): string {
            $found = $this->forTokenHash($tokenHash);
            // A partilha que a página mostrou: com dois convites abertos, nunca se responde ao outro.
            $found = $found !== null && hash_equals($found->ulid, $shareUlid) ? $found : null;
            /** @var CrossAccountShare|null $share */
            $share = $found === null ? null : CrossAccountShare::query()->whereKey($found->getKey())->lockForUpdate()->first();

            if ($share === null
                || $share->token_hash !== $tokenHash
                || ! $share->expires_at->isFuture()
                || ! in_array($share->status, [CollaborationInvitationStatus::Pending, CollaborationInvitationStatus::Declined], true)) {
                return 'invalid';
            }

            $declining = $share->status === CollaborationInvitationStatus::Pending;

            if (! $declining && ! $optOut) {
                return 'declined';
            }

            if ($declining) {
                $share->forceFill([
                    'status' => CollaborationInvitationStatus::Declined,
                    'responded_at' => now(),
                ]);
            }

            if ($optOut) {
                MaterialShareOptOut::query()->insertOrIgnore([
                    'address_hash' => $share->invitation_address_hash ?? MaterialSharing::invitationAddressHash((string) $share->email),
                    'created_at' => now(),
                ]);
                // Com a oposição, o token já não serve para mais nada.
                $share->token_hash = null;
            }

            $share->save();

            $this->audit->recordPlatformWithoutCauser('cross_account_share.declined', (string) __('Convite de partilha recusado por quem não tem conta.'), [
                'share_id' => $share->getKey(),
                'via' => 'invitation',
                'declined' => $declining,
                'opted_out' => $optOut,
            ]);

            return $optOut ? 'opted_out' : 'declined';
        });
    }

    /**
     * O contacto de privacidade regista o pedido de um endereço para não receber convites de partilha
     * (`lapis:material-share-opt-out`). Só o índice cego do endereço canónico; nunca o endereço.
     */
    public function optOut(string $email): bool
    {
        $inserted = MaterialShareOptOut::query()->insertOrIgnore([
            'address_hash' => MaterialSharing::invitationAddressHash($email),
            'created_at' => now(),
        ]) > 0;

        if ($inserted) {
            $this->audit->recordPlatformWithoutCauser('material_share_opt_out.recorded', (string) __('Pedido para não receber convites de partilha registado pelo contacto de privacidade.'));
        }

        return $inserted;
    }

    /** O mesmo, retirado a pedido da pessoa. */
    public function withdrawOptOut(string $email): bool
    {
        $deleted = MaterialShareOptOut::query()->where('address_hash', MaterialSharing::invitationAddressHash($email))->delete() > 0;

        if ($deleted) {
            $this->audit->recordPlatformWithoutCauser('material_share_opt_out.withdrawn', (string) __('Pedido para não receber convites de partilha retirado pelo contacto de privacidade.'));
        }

        return $deleted;
    }

    /** O endereço é de alguma conta (confirmada ou não): então não se convida — a conta vê a partilha. */
    public static function addressHasAccount(string $email): bool
    {
        return User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->exists();
    }

    /**
     * O nome de quem convida, como o convite o diz: o nome da conta se for só um nome de pessoa
     * (ContactDetails::plainName: letras, espaços, apóstrofo, hífen e pontos de abreviatura, até 80
     * carateres); senão, «Um utilizador do Lapispro» — o convite não pode servir para fazer chegar um
     * contacto, uma ligação ou outro texto escolhido por terceiros.
     */
    public static function displayName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return ContactDetails::plainName($name) ? $name : (string) __('Um utilizador do Lapispro');
    }

    /**
     * @return array{token: string, sender_name: string, expires_at: CarbonInterface}|null
     */
    private function reserve(int $shareId, int $senderId, string $email, string $addressHash): ?array
    {
        // A conta de quem envia primeiro (como no envio): dois convites ao mesmo tempo não passam os limites.
        $sender = User::query()->whereKey($senderId)->lockForUpdate()->first();
        /** @var CrossAccountShare|null $share */
        $share = CrossAccountShare::query()->whereKey($shareId)->lockForUpdate()->first();

        if ($sender === null || $share === null
            || (int) $share->sender_id !== $senderId
            || ! $share->isOpen()
            || $share->token_hash !== null
            || $share->invited_at !== null
            || ! is_string($share->email_hash)
            || ! hash_equals($share->email_hash, MaterialSharing::emailHash($email))
            || $sender->deactivated_at !== null
            || $sender->anonymized_at !== null
            || $sender->closure_requested_at !== null
        ) {
            return null;
        }

        $withheld = $this->withheldReason($sender, $share, $addressHash);

        if ($withheld !== null) {
            // Para o suporte perceber porque não saiu: só ids e um código, nunca o endereço.
            $this->audit->recordPlatform('cross_account_share.invitation_withheld', $sender, (string) __('Convite de partilha a quem não tem conta não enviado (limite ou pedido para não receber).'), [
                'share_id' => $share->getKey(),
                'reason' => $withheld,
            ]);

            return null;
        }

        $token = Str::random(40);

        $share->forceFill([
            'token_hash' => self::tokenHash($token),
            'invited_at' => now(),
            'invitation_address_hash' => $addressHash,
        ])->save();

        $this->audit->recordPlatform('cross_account_share.invited', $sender, (string) __('Convite de partilha enviado a quem não tem conta.'), [
            'share_id' => $share->getKey(),
        ]);

        return [
            'token' => $token,
            'sender_name' => self::displayName((string) $sender->name),
            'expires_at' => $share->expires_at->toImmutable(),
        ];
    }

    /**
     * Porque é que o convite não sai, ou nulo se pode sair. Os códigos ficam só na auditoria da plataforma.
     *
     * @return 'opted_out'|'repeat'|'per_day'|'pending'|'suspended'|'per_address'|null
     */
    private function withheldReason(User $sender, CrossAccountShare $share, string $addressHash): ?string
    {
        $limits = MaterialSharing::invitationLimits();
        $window = now()->subDays($limits['window_days']);

        if (MaterialShareOptOut::query()->where('address_hash', $addressHash)->exists()) {
            return 'opted_out';
        }

        // Um convite de quem envia ao mesmo endereço, há pouco: não se escreve outra vez. Um envio cujo
        // convite não chegou a sair não conta.
        if (CrossAccountShare::query()
            ->where('sender_id', $sender->getKey())
            ->whereKeyNot($share->getKey())
            ->where('invitation_address_hash', $addressHash)
            ->where('invited_at', '>=', now()->subDays(MaterialSharing::limits()['repeat_after_days']))
            ->exists()) {
            return 'repeat';
        }

        // TODAS as partilhas de quem envia, exceto esta: com conta, sem conta, com convite ou retido.
        $others = fn (): Builder => CrossAccountShare::query()
            ->where('sender_id', $sender->getKey())
            ->whereKeyNot($share->getKey());

        if ($others()->where('created_at', '>=', Carbon::now('Europe/Lisbon')->startOfDay()->utc())->count() >= $limits['per_day']) {
            return 'per_day';
        }

        // À espera de resposta, como quem enviou as vê: as recusadas contam como pendentes até ao fim da
        // validade (CrossAccountShares::ensureWithinLimits) — uma recusa nunca liberta uma vaga mais cedo.
        if ($others()
            ->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value])
            ->where('expires_at', '>', now())
            ->count() >= $limits['pending']) {
            return 'pending';
        }

        // «Recusas» na janela, sem revelar uma recusa antes do tempo: as que terminaram sem aceitação no fim
        // da validade (sem resposta ou recusadas: para quem enviou são iguais até lá) e as retiradas por quem
        // enviou antes de serem aceites (retirar não apaga uma recusa nem liberta a conta). As terminadas
        // pela saída de uma instituição não contam: não dependem de quem envia.
        $refusals = $others()
            ->where(fn (Builder $refused) => $refused
                ->where(fn (Builder $unanswered) => $unanswered
                    ->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value, CollaborationInvitationStatus::Expired->value])
                    ->where('expires_at', '<=', now())
                    ->where('expires_at', '>=', $window))
                ->orWhere(fn (Builder $withdrawn) => $withdrawn
                    ->where('status', CollaborationInvitationStatus::Revoked->value)
                    ->whereNull('recipient_id')
                    ->where('ended_on_departure', false)
                    ->where('revoked_at', '>=', $window)))
            ->count();

        if ($refusals >= $limits['refusals']) {
            return 'suspended';
        }

        if (CrossAccountShare::query()->where('invitation_address_hash', $addressHash)->where('invited_at', '>=', $window)->count() >= $limits['per_address']) {
            return 'per_address';
        }

        return null;
    }
}

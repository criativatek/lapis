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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
 * NADA DISTO SE VÊ DE FORA. O endereço optou por não receber, um limite foi atingido ou a conta está
 * suspensa por recusas: o convite simplesmente não sai, e a resposta a quem enviou foi a mesma (já tinha
 * sido dada). Quem enviou nunca sabe se saiu convite.
 *
 * O TOKEN tem 40 carateres aleatórios, só o hash fica na base de dados (`token_hash`), vale enquanto a
 * partilha espera resposta e dentro da validade, e é de uso único: aceitar, recusar, retirar, expirar ou
 * o encerramento de quem enviou apagam-no. O token NÃO ACEITA NADA SOZINHO: a partilha só aparece na
 * conta criada e confirmada com o mesmo endereço (o índice cego), como a qualquer outra conta.
 */
final class MaterialShareInvitations
{
    public function __construct(private readonly AuditLog $audit) {}

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Entrega o convite da partilha `$shareId` ao endereço `$email` — já depois da resposta a quem
     * enviou (dentro de um `defer`). Não faz nada se o endereço já for de uma conta, se a partilha deixou
     * de esperar resposta, se já houve convite para ela, se o endereço pediu para não receber, ou se um
     * limite trava. Uma falha de entrega fica no registo técnico e não interrompe nada.
     */
    public function deliver(int $shareId, int $senderId, string $email): void
    {
        $email = mb_strtolower(trim($email));

        if (! MaterialSharing::invitationsEnabled() || self::addressHasAccount($email)) {
            return;
        }

        $delivery = DB::transaction(function () use ($shareId, $senderId, $email): ?array {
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

            $withheld = $this->withheldReason($sender, $share->email_hash);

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
            ])->save();

            $this->audit->recordPlatform('cross_account_share.invited', $sender, (string) __('Convite de partilha enviado a quem não tem conta.'), [
                'share_id' => $share->getKey(),
            ]);

            return [
                'token' => $token,
                'sender_name' => self::displayName((string) $sender->name),
                'expires_at' => $share->expires_at->toImmutable(),
            ];
        });

        if ($delivery === null) {
            return;
        }

        try {
            Mail::to($email)->send(new MaterialShareInvitationMail($delivery['sender_name'], $delivery['token'], $delivery['expires_at']));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * A partilha que este token convida a ver, enquanto espera resposta: dentro da validade, de quem tem
     * a conta ativa. Nulo em qualquer outro caso — um token desconhecido, usado, expirado ou retirado dá
     * a mesma resposta.
     */
    public function find(string $token): ?CrossAccountShare
    {
        if (preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }

        return $this->open(CrossAccountShare::query())->where('token_hash', self::tokenHash($token))->first();
    }

    /**
     * Recusar a partilha pelo próprio convite, sem conta. Com `$optOut`, o endereço deixa também de
     * receber convites de partilha (fica só o índice cego). Para quem enviou nada muda até ao fim da
     * validade, como numa recusa dentro da aplicação. Falso se o token já não servia.
     */
    public function decline(string $token, bool $optOut): bool
    {
        if (preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return false;
        }

        return DB::transaction(function () use ($token, $optOut): bool {
            /** @var CrossAccountShare|null $share */
            $share = $this->open(CrossAccountShare::query())->where('token_hash', self::tokenHash($token))->lockForUpdate()->first();

            if ($share === null) {
                return false;
            }

            $share->forceFill([
                'status' => CollaborationInvitationStatus::Declined,
                'responded_at' => now(),
                // De uso único. O endereço e a fotografia ficam até ao fim da validade (`sweep`): é o
                // que quem enviou lê na sua lista, e vê-los desaparecer diria que foi recusada.
                'token_hash' => null,
            ])->save();

            if ($optOut && is_string($share->email_hash)) {
                MaterialShareOptOut::query()->insertOrIgnore([
                    'email_hash' => $share->email_hash,
                    'created_at' => now(),
                ]);
            }

            $this->audit->recordPlatformWithoutCauser('cross_account_share.declined', (string) __('Convite de partilha recusado por quem não tem conta.'), [
                'share_id' => $share->getKey(),
                'via' => 'invitation',
                'opted_out' => $optOut,
            ]);

            return true;
        });
    }

    /** O endereço é de alguma conta (confirmada ou não): então não se convida — a conta vê a partilha. */
    public static function addressHasAccount(string $email): bool
    {
        return User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->exists();
    }

    /**
     * O nome de quem convida, como o convite o diz: o nome da conta, sem contactos nem ligações (um nome
     * que os tenha passa a «Um utilizador do Lapispro»: o convite não pode servir para fazer chegar um
     * contacto ou uma ligação escolhidos por terceiros).
     */
    public static function displayName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name === '' || mb_strlen($name) > 80 || ContactDetails::in($name)) {
            return (string) __('Um utilizador do Lapispro');
        }

        return $name;
    }

    /**
     * @param  Builder<CrossAccountShare>  $query
     * @return Builder<CrossAccountShare>
     */
    private function open(Builder $query): Builder
    {
        return $query->ofInstruments()
            ->where('status', CollaborationInvitationStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->whereNotNull('invited_at')
            ->fromActiveSenders();
    }

    /**
     * Porque é que o convite não sai, ou nulo se pode sair. Os códigos ficam só na auditoria da plataforma.
     *
     * @return 'opted_out'|'per_day'|'pending'|'per_address'|'suspended'|null
     */
    private function withheldReason(User $sender, string $emailHash): ?string
    {
        $limits = MaterialSharing::invitationLimits();
        $window = now()->subDays($limits['window_days']);

        if (MaterialShareOptOut::query()->where('email_hash', $emailHash)->exists()) {
            return 'opted_out';
        }

        $invitedBySender = fn (): Builder => CrossAccountShare::query()
            ->where('sender_id', $sender->getKey())
            ->whereNotNull('invited_at');

        if ($invitedBySender()->where('invited_at', '>=', Carbon::now('Europe/Lisbon')->startOfDay()->utc())->count() >= $limits['per_day']) {
            return 'per_day';
        }

        if ($invitedBySender()->where('status', CollaborationInvitationStatus::Pending->value)->where('expires_at', '>', now())->count() >= $limits['pending']) {
            return 'pending';
        }

        // Recusados (também com pedido para não receber) e sem resposta até ao fim da validade, na janela.
        $refusals = $invitedBySender()
            ->where(fn (Builder $refused) => $refused
                ->where(fn (Builder $declined) => $declined
                    ->where('status', CollaborationInvitationStatus::Declined->value)
                    ->where('responded_at', '>=', $window))
                ->orWhere(fn (Builder $unanswered) => $unanswered
                    ->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Expired->value])
                    ->where('expires_at', '<=', now())
                    ->where('expires_at', '>=', $window)))
            ->count();

        if ($refusals >= $limits['refusals']) {
            return 'suspended';
        }

        if (CrossAccountShare::query()->where('email_hash', $emailHash)->where('invited_at', '>=', $window)->count() >= $limits['per_address']) {
            return 'per_address';
        }

        return null;
    }
}

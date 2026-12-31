<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * A partilha de um material pedagógico com OUTRO UTILIZADOR do Lapispro, de qualquer escola
 * (docs/partilha-de-materiais-entre-contas.md). FORA DO ISOLAMENTO POR ORGANIZAÇÃO: é um envelope
 * entre duas pessoas, como os convites da colaboração entre contas pessoais.
 *
 * O destinatário lê só a FOTOGRAFIA (`snapshot`) tirada no envio — nunca o material vivo, nunca a
 * organização de quem enviou. `source_organization_id` e `source_material_id` são do lado de quem
 * envia e nunca saem para o destinatário (CrossAccountSharePresenter).
 *
 * Os estados são os dos convites (CollaborationInvitationStatus). Uma RECUSA NÃO SE COMUNICA: para
 * quem enviou, a partilha recusada lê-se como «à espera de resposta» até à validade e depois como
 * expirada. Nenhuma atribuição em massa: só CrossAccountShares a escreve (`forceFill`).
 *
 * @property int $id
 * @property string $ulid
 * @property SharedMaterialType $material_type
 * @property CollaborationInvitationChannel $channel
 * @property int $sender_id
 * @property int $source_organization_id
 * @property int $source_material_id
 * @property string|null $email_hash
 * @property string|null $email
 * @property int|null $recipient_id
 * @property string|null $message
 * @property array<string, mixed>|null $snapshot
 * @property int $snapshot_version
 * @property string $snapshot_hash
 * @property CollaborationInvitationStatus $status
 * @property string|null $token_hash
 * @property Carbon|null $invited_at
 * @property string|null $invitation_address_hash
 * @property bool $ended_on_departure
 * @property Carbon $expires_at
 * @property Carbon|null $responded_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $dismissed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CrossAccountShare extends Model
{
    use HasUlids;

    /**
     * Nada disto sai num toArray()/toJson() por engano: o que cada parte lê é montado à mão pelo
     * apresentador, campo a campo.
     *
     * @var list<string>
     */
    protected $hidden = ['email_hash', 'email', 'message', 'snapshot', 'source_organization_id', 'source_material_id', 'token_hash', 'invited_at', 'invitation_address_hash', 'ended_on_departure'];

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return [
            'material_type' => SharedMaterialType::class,
            'channel' => CollaborationInvitationChannel::class,
            'status' => CollaborationInvitationStatus::class,
            'email' => 'encrypted',
            'message' => 'encrypted',
            'snapshot' => 'encrypted:array',
            'snapshot_version' => 'integer',
            'invited_at' => 'datetime',
            'ended_on_departure' => 'boolean',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
            'revoked_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /** À espera de resposta e dentro da validade. */
    public function isOpen(): bool
    {
        return $this->status === CollaborationInvitationStatus::Pending && $this->expires_at->isFuture();
    }

    /** Aceite e não retirada: o destinatário tem-na em «Partilhados comigo». */
    public function isAccepted(): bool
    {
        return $this->status === CollaborationInvitationStatus::Accepted;
    }

    /**
     * O que quem enviou lê do estado. A recusa não se distingue de «à espera de resposta».
     */
    public function labelForSender(): string
    {
        return match ($this->status) {
            CollaborationInvitationStatus::Accepted => __('Aceite'),
            CollaborationInvitationStatus::Revoked => __('Retirada'),
            CollaborationInvitationStatus::Expired => __('Expirada'),
            CollaborationInvitationStatus::Pending, CollaborationInvitationStatus::Declined => $this->expires_at->isPast() ? __('Expirada') : __('À espera de resposta'),
        };
    }

    /**
     * As que ainda contam para quem enviou: à espera de resposta (ou recusadas, que se leem assim)
     * dentro da validade, e as aceites.
     *
     * @param  Builder<CrossAccountShare>  $query
     */
    public function scopeAlive(Builder $query): void
    {
        $query->where(fn (Builder $alive) => $alive
            ->where('status', CollaborationInvitationStatus::Accepted->value)
            ->orWhere(fn (Builder $waiting) => $waiting
                ->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value])
                ->where('expires_at', '>', now())));
    }

    /**
     * Só as de quem tem a conta ativa: nem desativada, nem anonimizada, nem com o encerramento pedido.
     *
     * @param  Builder<CrossAccountShare>  $query
     */
    public function scopeFromActiveSenders(Builder $query): void
    {
        $query->whereExists(fn (QueryBuilder $senders) => $senders
            ->selectRaw('1')
            ->from('users')
            ->whereColumn('users.id', 'cross_account_shares.sender_id')
            ->whereNull('users.deactivated_at')
            ->whereNull('users.anonymized_at')
            ->whereNull('users.closure_requested_at'));
    }

    /**
     * @param  Builder<CrossAccountShare>  $query
     */
    public function scopeOfInstruments(Builder $query): void
    {
        $query->where('material_type', SharedMaterialType::Instrument->value);
    }
}

<?php

namespace App\Models;

use App\Support\Collaboration\PersonalCollaboration;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um convite de colaboração entre contas pessoais (docs/colaboracao-entre-contas-pessoais.md,
 * secções 2 e 8). FORA DO ISOLAMENTO POR ORGANIZAÇÃO: liga pessoas, não organizações.
 *
 * Dirigido a um ENDEREÇO (índice cego `email_hash`; o endereço cifrado só enquanto é preciso
 * para entregar o aviso) ou a um CÓDIGO (só o hash). Nunca confirma a quem convida se o
 * endereço tem conta.
 *
 * Um convite feito a partir da PESQUISA PELO NOME (`by_name`, secção 16) é do mesmo canal, mas
 * dirige-se a uma pessoa: `invitee_id` fica preenchido desde o início, `email_hash` é um índice da
 * pessoa e não do endereço (os dois nunca se ligam um ao outro) e `email` fica sempre vazio — quem
 * convida não conhece o endereço. Nenhuma atribuição em massa: só as ações o escrevem (`forceFill`).
 *
 * @property int $id
 * @property string $ulid
 * @property int $inviter_id
 * @property CollaborationInvitationChannel $channel
 * @property string|null $email_hash
 * @property string|null $email
 * @property string|null $code_hash
 * @property string|null $introduction
 * @property bool $by_name
 * @property CollaborationInvitationStatus $status
 * @property int|null $invitee_id
 * @property Carbon $expires_at
 * @property Carbon|null $responded_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CollaborationInvitation extends Model
{
    use HasUlids;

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
            'channel' => CollaborationInvitationChannel::class,
            'status' => CollaborationInvitationStatus::class,
            'by_name' => 'boolean',
            'email' => 'encrypted',
            'introduction' => 'encrypted',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inviter_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function invitee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invitee_id');
    }

    /**
     * Os convites que contam para o intervalo antes de repetir: à espera, recusados ou expirados.
     *
     * @param  Builder<CollaborationInvitation>  $query
     * @return Builder<CollaborationInvitation>
     */
    public function scopeRepeatable(Builder $query): Builder
    {
        return $query->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value, CollaborationInvitationStatus::Expired->value]);
    }

    /**
     * Quando se pode repetir este convite. Conta-se do fim da VALIDADE — também se tiver sido
     * recusado —, para que a data dita a quem convida nunca revele uma recusa.
     */
    public function repeatableFrom(): CarbonInterface
    {
        return $this->expires_at->copy()->addDays(PersonalCollaboration::limits()['repeat_after_days']);
    }

    /** Ainda à espera de resposta e dentro da validade. */
    public function isOpen(): bool
    {
        return $this->status === CollaborationInvitationStatus::Pending && $this->expires_at->isFuture();
    }
}

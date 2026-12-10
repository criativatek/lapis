<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um evento de um pedido de colaboração (E14): cada transição — e cada nota de
 * seguimento — com o autor, a hora e uma nota opcional CIFRADA. Nunca se edita nem se
 * apaga: é a história do pedido. Nenhuma atribuição em massa: só
 * TransitionCollaborationRequest e o restauro de um backup o escrevem (`forceFill`).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $collaboration_request_id
 * @property CollaborationRequestEventType $type
 * @property CollaborationRequestStatus|null $from_status
 * @property CollaborationRequestStatus|null $to_status
 * @property int|null $actor_id
 * @property string|null $note
 * @property Carbon $occurred_at
 */
class CollaborationRequestEvent extends Model
{
    use BelongsToOrganization, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected function casts(): array
    {
        return [
            'type' => CollaborationRequestEventType::class,
            'from_status' => CollaborationRequestStatus::class,
            'to_status' => CollaborationRequestStatus::class,
            'note' => 'encrypted',
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CollaborationRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(CollaborationRequest::class, 'collaboration_request_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

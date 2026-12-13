<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um evento de um pedido direto entre contas pessoais: cada transição, nota de seguimento,
 * alteração do prazo ou da identificação do aluno, com o autor, a hora e uma nota opcional
 * CIFRADA. Nunca se edita nem se apaga (salvo o texto, no encerramento da conta do autor).
 *
 * @property int $id
 * @property string $ulid
 * @property int $direct_collaboration_request_id
 * @property CollaborationRequestEventType $type
 * @property CollaborationRequestStatus|null $from_status
 * @property CollaborationRequestStatus|null $to_status
 * @property int|null $actor_id
 * @property string|null $note
 * @property Carbon $occurred_at
 */
class DirectCollaborationRequestEvent extends Model
{
    use HasUlids;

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
     * @return BelongsTo<DirectCollaborationRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(DirectCollaborationRequest::class, 'direct_collaboration_request_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

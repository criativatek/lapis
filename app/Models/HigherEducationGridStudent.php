<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * O estado de um estudante numa grelha (faltou, dispensado) e o que a confirmação já transferiu.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $grid_id
 * @property int $enrollment_id
 * @property string $status
 * @property string|null $comment Comentário privado do docente, cifrado; nunca entra em cálculos.
 * @property int $comment_version
 * @property int $version
 * @property int|null $transferred_event_id
 * @property int|null $transferred_attempt_id
 * @property int|null $updated_by
 */
#[Fillable(['grid_id', 'enrollment_id', 'status', 'comment', 'comment_version', 'version', 'transferred_event_id', 'transferred_attempt_id', 'updated_by'])]
class HigherEducationGridStudent extends Model
{
    use BelongsToOrganization;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_EXCUSED = 'excused';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_ABSENT, self::STATUS_EXCUSED];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['comment' => 'encrypted', 'comment_version' => 'integer', 'version' => 'integer', 'transferred_event_id' => 'integer', 'transferred_attempt_id' => 'integer'];
    }
}

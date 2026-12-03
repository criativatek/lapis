<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O lembrete pessoal de UM professor numa aula (issue #76). Privado do titular:
 * nenhuma leitura chega aqui senão através de `App\Services\Lessons\LessonReminders`,
 * que é a única que decide quem recebe o quê.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $lesson_id
 * @property int|null $user_id o titular; NULL = lembrete legado sem titular determinável (preservado, nunca servido)
 * @property string $body
 */
#[Fillable(['lesson_id', 'user_id', 'body'])]
class LessonReminder extends Model
{
    use BelongsToOrganization, HasUlids;

    /** O mesmo limite do formulário («max:16000» em LessonSummaryRequest). */
    public const int BODY_MAX_LENGTH = 16000;

    /** A coluna é TEXT (65 535 bytes). */
    public const int BODY_MAX_BYTES = 65535;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

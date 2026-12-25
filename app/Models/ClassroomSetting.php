<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * As preferências da Sala de Aula de UMA pessoa (opção C): uma linha por conta, em todas as
 * organizações — segue a pessoa como `users`, sem `organization_id` nem âmbito global.
 * Configuração pessoal, sem dados de alunos: fica fora das cópias da organização e sai com a
 * conta (AnonymiseClosedAccount).
 *
 * `preferences` é a lista fechada de chaves validada por UpdateClassroomSettingsRequest;
 * `revision` sobe a cada gravação e deteta a de outra janela ou dispositivo (409).
 *
 * Nenhum campo é atribuível em massa: ClassroomSettingsController define tudo com `forceFill`.
 *
 * @property int $id
 * @property int $user_id
 * @property array<string, mixed> $preferences
 * @property int $revision
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ClassroomSetting extends Model
{
    protected function casts(): array
    {
        return [
            'preferences' => 'array',
            'revision' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

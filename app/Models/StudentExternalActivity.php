<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma ATIVIDADE EXTERNA do perfil pedagógico de um aluno (E13, contributo 1, decisão 5;
 * docs/domain-model.md §10.20): uma atividade extraescolar pedagogicamente relevante, com
 * dia da semana e horas opcionais. Com dia e horas aparece no horário do aluno como
 * «Atividade externa» e entra nos avisos de sobreposição (StudentWeekSchedule).
 *
 * `kind` é hoje sempre `extracurricular` (ExternalActivityKind): o tipo reservado
 * `technical_intervention` não se aceita. O rótulo e a nota são cifrados em repouso.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_pedagogical_profile_id
 * @property ExternalActivityKind $kind
 * @property string $label
 * @property int|null $weekday
 * @property string|null $starts_at
 * @property string|null $ends_at
 * @property string|null $note
 * @property int $position
 * @property int $created_by
 * @property int|null $updated_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
// Sem atributos preenchíveis em massa: só a ação (SavePedagogicalProfile) escreve, com `forceFill`.
class StudentExternalActivity extends Model
{
    use BelongsToOrganization, HasUlids;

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
            'kind' => ExternalActivityKind::class,
            'label' => 'encrypted',
            'note' => 'encrypted',
            'weekday' => 'integer',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<StudentPedagogicalProfile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(StudentPedagogicalProfile::class, 'student_pedagogical_profile_id');
    }

    /**
     * Tem lugar no horário: dia da semana e as duas horas.
     */
    public function isScheduled(): bool
    {
        return $this->weekday !== null && $this->starts_at !== null && $this->ends_at !== null;
    }
}

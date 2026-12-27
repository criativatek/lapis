<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Uma alteração de uma classificação, de um acréscimo de melhoria ou de uma tentativa
 * de exame no Ensino Superior. Só se acrescenta: nunca se edita nem se apaga, porque é
 * a prova do que estava registado antes. O `id` da última linha de uma célula é a
 * revisão dessa célula.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property int $enrollment_id
 * @property string $subject
 * @property int|null $component_id
 * @property int|null $exam_attempt_id
 * @property string $action
 * @property string|null $previous_status
 * @property numeric-string|null $previous_value
 * @property numeric-string|null $previous_portfolio_points
 * @property string|null $new_status
 * @property numeric-string|null $new_value
 * @property numeric-string|null $new_portfolio_points
 * @property numeric-string|null $max_score
 * @property string|null $justification
 * @property string|null $reason
 * @property string|null $operation_ulid
 * @property int|null $recorded_by
 * @property Carbon $created_at
 * @property-read User|null $recorder
 */
#[Fillable([
    'class_id', 'enrollment_id', 'subject', 'component_id', 'exam_attempt_id', 'action',
    'previous_status', 'previous_value', 'previous_portfolio_points',
    'new_status', 'new_value', 'new_portfolio_points', 'max_score',
    'justification', 'reason', 'operation_ulid', 'recorded_by',
])]
class HigherEducationScoreEvent extends Model
{
    use BelongsToOrganization, HasUlids;

    public const SUBJECT_SCORE = 'score';

    public const SUBJECT_IMPROVEMENT = 'improvement';

    public const SUBJECT_EXAM = 'exam';

    /** A tentativa de exame que o docente decidiu considerar, com o motivo (exam_attempt_id). */
    public const SUBJECT_EXAM_DECISION = 'exam_decision';

    public const UPDATED_AT = null;

    public const ACTION_IMPROVEMENT_BULK_ZERO = 'improvement_bulk_zero';

    /**
     * Todas as ações que o histórico conhece. A coluna `action` tem 24 caracteres: um teste garante que
     * nenhuma passa disso (em MySQL estrito seria um erro 1406, em SQLite passaria sem se ver).
     *
     * @var list<string>
     */
    public const ACTIONS = [
        'recorded', 'corrected', 'cleared', 'marked_absent', 'absence_cancelled',
        'improvement_recorded', 'improvement_corrected', 'improvement_cleared', self::ACTION_IMPROVEMENT_BULK_ZERO,
        'exam_recorded', 'exam_corrected', 'exam_considered', 'exam_annulled', 'exam_restored',
        // A linha que o restauro de uma cópia ≤55 grava para uma célula sem histórico (não altera valores).
        'imported',
    ];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('O histórico das classificações não se altera.'));
        static::deleting(fn (): never => throw new LogicException('O histórico das classificações não se apaga.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'previous_value' => 'decimal:2',
            'previous_portfolio_points' => 'decimal:2',
            'new_value' => 'decimal:2',
            'new_portfolio_points' => 'decimal:2',
            'max_score' => 'decimal:2',
            // Texto livre sobre um estudante: cifrado em repouso, como no resto da aplicação.
            'justification' => 'encrypted',
            'reason' => 'encrypted',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

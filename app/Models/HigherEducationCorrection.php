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
 * Uma retificação no Ensino Superior, com o valor anterior. Só se acrescenta: nunca se edita nem se
 * apaga (o encerramento de conta esvazia os textos diretamente na base de dados).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $class_id
 * @property int|null $enrollment_id
 * @property string $kind
 * @property array<string, string|null>|null $previous
 * @property array<string, string|null>|null $new
 * @property string|null $reason
 * @property int|null $recorded_by
 * @property Carbon $created_at
 * @property-read User|null $recorder
 */
#[Fillable(['class_id', 'enrollment_id', 'kind', 'previous', 'new', 'reason', 'recorded_by'])]
class HigherEducationCorrection extends Model
{
    use BelongsToOrganization, HasUlids;

    public const KIND_STUDENT = 'student';

    public const KIND_ENROLLMENT = 'enrollment';

    public const KIND_UNIT = 'unit';

    public const UPDATED_AT = null;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('O histórico das retificações não se altera.'));
        static::deleting(fn (): never => throw new LogicException('O histórico das retificações não se apaga.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'previous' => 'encrypted:array',
            'new' => 'encrypted:array',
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

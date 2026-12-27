<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A aceitação de uma versão das condições do Ensino Superior. Só se acrescenta.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $user_id
 * @property string $mode
 * @property string $version
 * @property bool $declared_legitimacy
 * @property Carbon $accepted_at
 */
#[Fillable(['user_id', 'mode', 'version', 'declared_legitimacy', 'accepted_at'])]
class HigherEducationConditionAcceptance extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('O registo das aceitações não se altera.'));
        static::deleting(fn (): never => throw new LogicException('O registo das aceitações não se apaga.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['declared_legitimacy' => 'boolean', 'accepted_at' => 'datetime'];
    }
}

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
 * @property string $terms_version
 * @property string $processing_version
 * @property string $privacy_version
 * @property Carbon $accepted_at
 */
#[Fillable(['user_id', 'mode', 'version', 'terms_version', 'processing_version', 'privacy_version', 'accepted_at'])]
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
        return ['accepted_at' => 'datetime'];
    }
}

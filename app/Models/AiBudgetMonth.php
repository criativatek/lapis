<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The global AI ledger of one calendar month (Europe/Lisbon). The row every
 * reservation locks, so that two requests can never spend the same balance.
 *
 * Platform-wide on purpose, hence not `BelongsToOrganization`.
 *
 * @property int $id
 * @property string $month
 * @property int $reserved_micros
 * @property int $settled_micros
 * @property int $alert_level
 * @property Carbon|null $exhausted_at
 */
#[Fillable(['month', 'reserved_micros', 'settled_micros', 'alert_level', 'exhausted_at'])]
class AiBudgetMonth extends Model
{
    protected function casts(): array
    {
        return [
            'reserved_micros' => 'integer',
            'settled_micros' => 'integer',
            'alert_level' => 'integer',
            'exhausted_at' => 'datetime',
        ];
    }
}

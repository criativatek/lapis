<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One billable attempt against the global AI budget: reserved before anything is
 * sent, then settled or released.
 *
 * A LEDGER, NOT A TRANSCRIPT. There is no column for a prompt or an answer.
 *
 * Platform-wide on purpose, hence not `BelongsToOrganization`; only the
 * platform administrator's screen reads it.
 *
 * @property int $id
 * @property string $operation_id
 * @property string $month
 * @property string $day
 * @property string $funding_source
 * @property string $provider
 * @property string $model
 * @property string|null $settled_model
 * @property string $capability
 * @property string $use_case
 * @property int|null $organization_id
 * @property int|null $user_id
 * @property string $status
 * @property string|null $basis
 * @property int $reserved_micros
 * @property int|null $settled_micros
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property array<string, mixed> $pricing
 * @property Carbon $created_at
 * @property Carbon|null $settled_at
 */
#[Fillable([
    'operation_id', 'month', 'day', 'funding_source', 'provider', 'model', 'settled_model',
    'capability', 'use_case', 'organization_id', 'user_id', 'status', 'basis',
    'reserved_micros', 'settled_micros', 'input_tokens', 'output_tokens', 'pricing',
    'created_at', 'settled_at',
])]
class AiBudgetOperation extends Model
{
    /** Sent, or about to be; the maximum is committed. */
    public const RESERVED = 'reserved';

    public const SETTLED = 'settled';

    /** The vendor charged nothing. */
    public const RELEASED = 'released';

    public const BASIS_USAGE = 'usage';

    public const BASIS_MAXIMUM = 'maximum';

    public const BASIS_NOT_BILLED = 'not_billed';

    /** Closed or corrected by an operator after checking the vendor's console. */
    public const BASIS_MANUAL_MAXIMUM = 'manual_maximum';

    public const BASIS_MANUAL_USAGE = 'manual_usage';

    public const BASIS_MANUAL_RELEASE = 'manual_release';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'reserved_micros' => 'integer',
            'settled_micros' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'pricing' => 'array',
            'created_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }
}

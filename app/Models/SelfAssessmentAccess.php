<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A student's access to the self-assessment of one period: the short code on their card.
 * A credential, never pedagogical data: it is left out of exports and backups.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $enrollment_id
 * @property int $academic_period_id
 * @property string|null $code_encrypted the code itself, decrypted on read
 * @property string|null $code_hash
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $reopened_at
 * @property int|null $created_by
 */
#[Fillable([
    'enrollment_id', 'academic_period_id', 'code_encrypted', 'code_hash',
    'expires_at', 'revoked_at', 'reopened_at', 'created_by',
])]
#[Hidden(['code_encrypted', 'code_hash'])]
class SelfAssessmentAccess extends Model
{
    use BelongsToOrganization;

    protected function casts(): array
    {
        return [
            'code_encrypted' => 'encrypted',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    /** A code that exists, was not revoked and has not run out. */
    public function isUsable(): bool
    {
        return $this->code_hash !== null
            && $this->revoked_at === null
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    /**
     * Whether the teacher reopened it and nobody has saved since. `$submittedAt` is when the
     * current self-assessment was last saved: a later save closes the reopening.
     */
    public function isReopenedAfter(?CarbonInterface $submittedAt): bool
    {
        return $this->reopened_at !== null
            && ($submittedAt === null || $submittedAt->lte($this->reopened_at));
    }

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * @return BelongsTo<AcademicPeriod, $this>
     */
    public function period(): BelongsTo
    {
        return $this->belongsTo(AcademicPeriod::class, 'academic_period_id');
    }
}

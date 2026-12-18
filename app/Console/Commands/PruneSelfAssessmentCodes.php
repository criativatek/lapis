<?php

namespace App\Console\Commands;

use App\Models\SelfAssessmentAccess;
use App\Services\Assessment\SelfAssessmentAccesses;
use App\Services\Audit\AuditLog;
use Illuminate\Console\Command;

/**
 * Erases the codes of the self-assessment cards that expired more than a day ago.
 *
 * ONLY THE CODE GOES. `code_encrypted` and `code_hash` become NULL; the row stays, with its
 * `expires_at`, `revoked_at` and `reopened_at`. The row is what makes a signed link handed out
 * before the cards existed stay dead, and it is what says that a card was ever made. A card
 * without a code already refuses everything (`isUsable()`), so this is housekeeping, not access
 * control: a credential nobody can use any more is simply not kept.
 *
 * Idempotent, and it never touches a card that still works or expired less than a day ago (the
 * teacher can still read what was printed). `withoutGlobalScope('organization')` because the
 * scheduler has no tenant and the sweep is across all of them.
 *
 * The audit trail records how many, never which and never a code.
 */
class PruneSelfAssessmentCodes extends Command
{
    protected $signature = 'self-assessment-codes:prune';

    protected $description = 'Apaga os códigos dos cartões de autoavaliação expirados há mais de um dia';

    public function handle(AuditLog $audit): int
    {
        $cleared = SelfAssessmentAccess::withoutGlobalScope('organization')
            ->where(fn ($query) => $query->whereNotNull('code_encrypted')->orWhereNotNull('code_hash'))
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now()->subDays(SelfAssessmentAccesses::EXPIRED_CODE_RETENTION_DAYS))
            ->update(['code_encrypted' => null, 'code_hash' => null]);

        if ($cleared > 0) {
            $audit->recordPlatformWithoutCauser(
                'self_assessment.expired_codes_erased',
                'Códigos de cartões de autoavaliação expirados apagados.',
                ['cards' => $cleared, 'retention_days' => SelfAssessmentAccesses::EXPIRED_CODE_RETENTION_DAYS],
            );
        }

        $this->info("{$cleared} código(s) expirado(s) apagado(s).");

        return self::SUCCESS;
    }
}

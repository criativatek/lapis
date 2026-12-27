<?php

namespace App\Support\Ai;

use App\Http\Controllers\Admin\AdminUsageController;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\Audit\AuditLog;

/**
 * The platform audit trail of somebody looking at AI consumption per user
 * (ADR-0019). One row per administrator, month and dedup window, whichever
 * screen showed the figures.
 */
class AiUsageViewAudit
{
    public function __construct(protected AuditLog $audit) {}

    public function record(?User $admin, string $month): void
    {
        if ($admin === null) {
            return;
        }

        // Without the organization scope: a platform event has none.
        $alreadyRecorded = AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->where('event', 'admin.ai_usage_viewed')
            ->where('causer_id', $admin->getKey())
            ->where('properties->month', $month)
            ->where('created_at', '>=', now()->subMinutes(AdminUsageController::VIEW_DEDUP_MINUTES))
            ->exists();

        if (! $alreadyRecorded) {
            $this->audit->recordPlatform(
                'admin.ai_usage_viewed',
                $admin,
                'Consultou o consumo de IA por utilizador.',
                ['month' => $month],
            );
        }
    }
}

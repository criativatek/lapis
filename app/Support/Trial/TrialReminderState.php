<?php

namespace App\Support\Trial;

use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\TrialReminderStage;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Onde está, agora, o período experimental Pro de uma conta — a resposta de
 * App\Support\Trial\TrialNotices::assess(), lida pela aplicação, pelo
 * comando dos emails e pelo Backoffice.
 *
 * `stage` é null quando não há aviso em vigor, e SEMPRE null quando há
 * `exclusion`: uma conta excluída não recebe nada, em canal nenhum.
 */
final class TrialReminderState
{
    public const EXCLUDED_NOT_PERSONAL = 'not_personal';

    public const EXCLUDED_TEST_ACCOUNT = 'test_account';

    public const EXCLUDED_CLOSING = 'closing';

    public const EXCLUDED_SUSPENDED = 'suspended';

    public const EXCLUDED_PAID = 'paid';

    /** Aderiu ao Pro (ou tem direitos equivalentes) — o mesmo que pago, para os avisos. */
    public const EXCLUDED_CONVERTED = 'converted';

    public function __construct(
        public readonly Organization $organization,
        public readonly OrganizationSubscription $trial,
        public readonly ?User $owner,
        public readonly string $timezone,
        public readonly bool $inForce,
        public readonly bool $naturallyEnded,
        public readonly int $daysLeft,
        public readonly ?TrialReminderStage $stage,
        public readonly ?string $exclusion,
        public readonly CarbonImmutable $now,
    ) {}

    public function endsAt(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->trial->ends_at);
    }
}

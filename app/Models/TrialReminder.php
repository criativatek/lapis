<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um aviso de fim do período experimental Pro: uma etapa (7, 3, 1 dia antes,
 * ou o fim) de UM período experimental.
 *
 * O aviso na aplicação não depende desta linha para aparecer — calcula-se no
 * momento a partir das datas (App\Support\Trial\TrialNotices) —, mas é ela que
 * diz que a etapa foi comunicada, se foi dispensada, e o que aconteceu ao
 * email. A unicidade (subscrição, etapa) é o que impede comunicar duas vezes.
 *
 * Sem `#[Fillable]`: só App\Support\Trial\TrialReminderRecorder escreve aqui,
 * sempre com `forceFill`, e um pedido nunca chega a esta tabela com os seus
 * próprios campos.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $organization_subscription_id
 * @property TrialReminderStage $stage
 * @property Carbon $trial_ends_at
 * @property Carbon $notified_at
 * @property Carbon|null $dismissed_at
 * @property Carbon|null $strip_dismissed_at
 * @property TrialReminderEmailStatus|null $email_status
 * @property int $email_attempts
 * @property Carbon|null $email_sent_at
 * @property Carbon|null $email_failed_at
 * @property string|null $email_failure
 */
class TrialReminder extends Model
{
    use BelongsToOrganization;

    protected function casts(): array
    {
        return [
            'stage' => TrialReminderStage::class,
            'email_status' => TrialReminderEmailStatus::class,
            'email_attempts' => 'integer',
            'trial_ends_at' => 'datetime',
            'notified_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'strip_dismissed_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'email_failed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<OrganizationSubscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(OrganizationSubscription::class, 'organization_subscription_id');
    }
}

<?php

namespace App\Actions\Admin;

use App\Models\FeatureFollowup;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Grava o acompanhamento manual e deixa no trilho da plataforma quem mudou o quê: o antes e o
 * depois de cada campo alterado. Gravar sem alterar nada confirma o acompanhamento (a data
 * avança) e também fica registado.
 */
class RecordFeatureFollowup
{
    public function __construct(private AuditLog $audit) {}

    /** @param  array<string, string|null>  $values */
    public function handle(string $featureId, array $values, ?User $author): FeatureFollowup
    {
        return DB::transaction(function () use ($featureId, $values, $author): FeatureFollowup {
            $followup = FeatureFollowup::query()->where('feature_id', $featureId)->lockForUpdate()->first();

            if ($followup === null) {
                $followup = new FeatureFollowup(['decision_state' => 'none']);
                $followup->feature_id = $featureId;
            }

            $before = $this->snapshot($followup);
            $followup->fill($values);
            $after = $this->snapshot($followup);
            $changed = array_filter(array_keys($after), fn (string $field): bool => $after[$field] !== $before[$field]);

            $followup->updated_by = $author?->getKey();
            $followup->updated_at = now();
            $followup->save();

            $this->audit->recordPlatform(
                'admin.feature_followup_updated',
                $author,
                $changed === [] ? "Confirmou o acompanhamento de «{$featureId}»." : "Atualizou o acompanhamento de «{$featureId}».",
                [
                    'feature' => $featureId,
                    'version' => (string) config('app.version'),
                    // As notas são texto livre e o trilho não se apaga: fica só que mudaram.
                    'before' => array_diff_key(array_intersect_key($before, array_flip($changed)), ['notes' => true]),
                    'after' => array_diff_key(array_intersect_key($after, array_flip($changed)), ['notes' => true]),
                    'notes_changed' => in_array('notes', $changed, true),
                ],
            );

            return $followup;
        });
    }

    /** @return array<string, string|null> */
    private function snapshot(FeatureFollowup $followup): array
    {
        return [
            'name' => $followup->name,
            'area' => $followup->area,
            'description' => $followup->description,
            'development' => $followup->development,
            'decision_state' => $followup->decision_state,
            'reason_category' => $followup->reason_category,
            'reason' => $followup->reason,
            'owner_label' => $followup->owner_label,
            'priority' => $followup->priority,
            'next_step' => $followup->next_step,
            'review_on' => $followup->review_on?->toDateString(),
            'notes' => $followup->notes,
        ];
    }
}

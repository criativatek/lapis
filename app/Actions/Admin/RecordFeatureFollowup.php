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
    private const NOT_COPIED = ['notes' => true, 'owner_label' => true];

    public function __construct(private AuditLog $audit) {}

    /** @param  array<string, string|null>  $values */
    public function handle(string $featureId, array $values, ?User $author): FeatureFollowup
    {
        return DB::transaction(function () use ($featureId, $values, $author): FeatureFollowup {
            $this->claim($featureId);
            $followup = FeatureFollowup::query()->where('feature_id', $featureId)->lockForUpdate()->firstOrFail();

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
                    // O trilho não se apaga: do texto das notas e do responsável fica só que mudaram.
                    'before' => array_diff_key(array_intersect_key($before, array_flip($changed)), self::NOT_COPIED),
                    'after' => array_diff_key(array_intersect_key($after, array_flip($changed)), self::NOT_COPIED),
                    'notes_changed' => in_array('notes', $changed, true),
                    'owner_changed' => in_array('owner_label', $changed, true),
                    ...($author === null ? ['by_command' => true] : []),
                ],
            );

            return $followup;
        }, 3);
    }

    /**
     * Garante que a linha existe, sem rebentar se outra gravação a criar ao mesmo tempo. Devolve se
     * foi esta chamada que a criou.
     */
    public function claim(string $featureId): bool
    {
        return FeatureFollowup::query()->insertOrIgnore([
            'feature_id' => $featureId, 'decision_state' => 'none', 'created_at' => now(), 'updated_at' => now(),
        ]) === 1;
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

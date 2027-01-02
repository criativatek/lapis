<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O acompanhamento manual de uma funcionalidade do catálogo. É da PLATAFORMA (sem organização) e
 * nunca decide acessos: só regista quem trata, o que falta e o que se decidiu.
 *
 * @property int $id
 * @property string $feature_id
 * @property string|null $name Só nas linhas fora do catálogo do repositório, como as três seguintes.
 * @property string|null $area
 * @property string|null $description
 * @property string|null $development
 * @property string $decision_state
 * @property string|null $reason_category
 * @property string|null $reason
 * @property string|null $owner_label
 * @property string|null $priority
 * @property string|null $next_step
 * @property CarbonInterface|null $review_on
 * @property string|null $notes
 * @property int|null $updated_by
 * @property CarbonInterface $updated_at
 */
#[Fillable(['name', 'area', 'description', 'development', 'decision_state', 'reason_category', 'reason', 'owner_label', 'priority', 'next_step', 'review_on', 'notes'])]
class FeatureFollowup extends Model
{
    public const DECISIONS = [
        'none' => 'Sem decisão registada',
        'awaiting_decision' => 'A aguardar decisão sobre o produto',
        'suspended' => 'Suspensa',
        'abandoned' => 'Abandonada',
    ];

    public const REASONS = [
        'legal' => 'Legal ou textos',
        'technical' => 'Técnico',
        'commercial' => 'Comercial',
        'product' => 'Opção de produto',
        'other' => 'Outro',
    ];

    public const PRIORITIES = ['high' => 'Alta', 'normal' => 'Normal', 'low' => 'Baixa'];

    protected function casts(): array
    {
        return ['review_on' => 'date'];
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

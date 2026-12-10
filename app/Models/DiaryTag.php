<?php

namespace App\Models;

use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Uma etiqueta do diário (E13, contributo 1, decisão 4; docs/domain-model.md §10.16): uma
 * atividade ou estratégia frequente — «Reeducação da leitura», «Exercícios com dinheiro» —
 * que se marca numa sessão em vez de a escrever.
 *
 * DUAS ORIGENS, como as escalas e a biblioteca pedagógica:
 *
 *  - DO SISTEMA (`organization_id` e `user_id` NULL, `code` estável): global, só leitura. Pode
 *    ser favorita ou escondida por cada pessoa (DiaryTagPreference), nunca editada.
 *  - PESSOAL (`organization_id` e `user_id` preenchidos): PRIVADA do seu dono — nem o
 *    responsável da organização nem os colegas a leem. Cria-se, edita-se e arquiva-se.
 *
 * O âmbito global deixa ver «as do sistema OU as desta organização»; quem é o dono decide-o
 * `visibleTo()` (e a política responde 404 a quem não o é). Organizada por área e
 * necessidade (a lista dos objetivos, GoalArea) — nunca por diagnóstico. Sem anexos.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $organization_id
 * @property int|null $user_id
 * @property string|null $code
 * @property string|null $label
 * @property GoalArea|null $area
 * @property string|null $default_sentence
 * @property int $sort_order
 * @property Carbon|null $archived_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['label', 'area', 'default_sentence'])]
class DiaryTag extends Model
{
    use HasUlids;

    public const LABEL_MAX = 80;

    public const SENTENCE_MAX = 300;

    /** O máximo de etiquetas pessoais por pessoa e organização (um vocabulário, não um arquivo). */
    public const PERSONAL_MAX = 200;

    protected static function booted(): void
    {
        // As do sistema mais as desta organização. Nunca as de outra; sem organização
        // resolvida, falha em vez de ver tudo (como o resto da aplicação).
        static::addGlobalScope('organization', function (Builder $query): void {
            $tenant = app(CurrentOrganization::class);
            $column = $query->getModel()->qualifyColumn('organization_id');

            $query->where(function (Builder $inner) use ($tenant, $column): void {
                $inner->whereNull($column)->orWhere($column, $tenant->id());
            });
        });
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return [
            'area' => GoalArea::class,
            'sort_order' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function isSystem(): bool
    {
        return $this->user_id === null;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id !== null && (int) $this->user_id === (int) $user->getKey();
    }

    /**
     * As que esta pessoa pode ler: as do sistema e as suas.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $inner) => $inner
            ->whereNull($this->qualifyColumn('user_id'))
            ->orWhere($this->qualifyColumn('user_id'), $user->getKey()));
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeNotArchived(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('archived_at'));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<DiaryTagPreference, $this>
     */
    public function preferences(): HasMany
    {
        return $this->hasMany(DiaryTagPreference::class);
    }
}

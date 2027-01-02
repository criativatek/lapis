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
 * The pedagogical library (§16): difficulties, the strategies that answer them,
 * and the objective each strategy serves.
 *
 * THE RELATION IS THE POINT (§14). A flat list of strategies is what makes
 * reports read like a template — «diferenciação pedagógica; reforço positivo;
 * trabalho de pares» under every difficulty ever recorded. Here a strategy
 * carries `related_code`, so «guiões de planificação e revisão orientada»
 * appears because the teacher validated «planificação da escrita» and not
 * because it was next in a list.
 *
 * MIXED OWNERSHIP, SHAPED LIKE `scales`. organization_id NULL is a shared
 * system entry that every school sees; a row with one belongs to a school —
 * personal entries under Pro, an approved institutional library under
 * Institucional. The global scope is «mine OR the system's», exactly as Scale's
 * is, because that is the precedent this codebase already set for the pattern.
 *
 * IT IS NOT LEGISLATION (§17). Entries are pedagogical formulations. Nothing
 * here encodes a statute, cites an article or claims legal effect: law changes,
 * and a library of sentences that has a law baked into it is wrong the day it
 * does. Legal framing lives where it already lives — InterventionLegalFramework.
 *
 * PERSONAL DESCRIPTORS (P8.2, D2). A row of one of the three `DescriptorDimension` kinds has an
 * OWNER (`user_id`): the teacher's own library of descriptors — consolidated learning,
 * difficulties, guidance — used by the quick picker where comments are written. They are read
 * through `descriptorsVisibleTo()` only (the owner's, plus the ones a colleague of the same
 * institution shared), never through `ofKind()`, whose callers ask for the old kinds and so never
 * see them. A descriptor never carries student data, so its text is not encrypted; archiving
 * never deletes, and what a comment already copied stays as it was written.
 *
 * LEARNINGS (`LearningKind`: conteúdos, competências, aprendizagens essenciais). A identidade estável
 * de uma aprendizagem é o ulid de uma destas linhas, nunca o texto: duas com a mesma designação são
 * duas, e nada as junta sem um gesto do professor. As do professor têm dono e são privadas (o âmbito
 * `learningsVisibleTo()`, como os descritores); só uma entrada do SISTEMA (`organization_id` NULL),
 * vinda de uma fonte curricular registada, tem `curriculum_source_id` e `official_reference`. O texto
 * integral vai em `body`; `label` é a designação curta. `descriptor_key` fica NULL.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $organization_id
 * @property int|null $user_id
 * @property string $kind
 * @property string|null $code
 * @property string $label
 * @property string|null $descriptor_key
 * @property string|null $objective
 * @property string|null $body
 * @property string|null $related_code
 * @property int|null $subject_id
 * @property int|null $parent_id
 * @property int|null $domain_id
 * @property string|null $grade_level
 * @property int|null $curriculum_source_id
 * @property string|null $official_reference
 * @property int|null $merged_into_id
 * @property int $revision
 * @property string|null $restored_from_ulid
 * @property array<int, string>|null $tags
 * @property int $sort_order
 * @property bool $active
 * @property Carbon|null $shared_at
 * @property Carbon|null $archived_at
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'organization_id', 'kind', 'code', 'label', 'objective', 'body',
    'related_code', 'subject_id', 'tags', 'sort_order', 'active', 'created_by',
])]
class ReportLibraryEntry extends Model
{
    use HasUlids;

    public const KIND_DIFFICULTY = 'difficulty';

    public const KIND_STRATEGY = 'strategy';

    public const KIND_OBJECTIVE = 'objective';

    public const KIND_PHRASE = 'phrase';

    /** The text of a descriptor (`label`, VARCHAR 200). */
    public const DESCRIPTOR_TEXT_MAX = 200;

    /** At most this many descriptors per person and organization: a working library, not an archive. */
    public const DESCRIPTORS_PERSONAL_MAX = 500;

    /** The short name of a learning (`label`, VARCHAR 200). */
    public const LEARNING_LABEL_MAX = 200;

    /** The full text of a learning (`body`, TEXT). */
    public const LEARNING_BODY_MAX = 5000;

    /** The school year of a learning (`grade_level`, VARCHAR 16). */
    public const LEARNING_GRADE_MAX = 16;

    /** At most this many active learnings per person and organization. */
    public const LEARNINGS_PERSONAL_MAX = 1000;

    protected static function booted(): void
    {
        // Visible: this organization's entries plus the shared system ones.
        // Another school's are never in scope, and — as everywhere else — a
        // request with no tenant resolved throws rather than seeing everything.
        static::addGlobalScope('organization', function (Builder $query): void {
            $tenant = app(CurrentOrganization::class);
            $column = $query->getModel()->qualifyColumn('organization_id');

            $query->where(function (Builder $query) use ($tenant, $column): void {
                $query->whereNull($column);

                if ($tenant->isResolved()) {
                    $query->orWhere($column, $tenant->id());
                }
            });
        });

        // A chave do índice único dos descritores: preenchida aqui, sempre, para nenhum caminho
        // (controlador, restauro) a esquecer. Nas outras entradas fica NULL.
        static::saving(function (self $entry): void {
            $entry->descriptor_key = $entry->isDescriptor() ? self::descriptorKey((string) $entry->label) : null;

            // Uma aprendizagem que passa a dizer outra coisa é uma revisão nova: as associações guardaram a
            // que viram. Arquivar, reativar ou mudar só a disciplina/ano não muda o que ela diz.
            if ($entry->exists && $entry->isLearning() && $entry->isDirty(['kind', 'label', 'body'])) {
                $entry->revision = (int) $entry->getOriginal('revision', 1) + 1;
            }
        });

        static::creating(function (self $entry): void {
            // Stamp the tenant only when organization_id was not set at all. A
            // system entry created explicitly with null (the seeder) stays null.
            if (! array_key_exists('organization_id', $entry->getAttributes())) {
                $entry->organization_id = app(CurrentOrganization::class)->id();
            }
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
            'tags' => 'array',
            'sort_order' => 'integer',
            'revision' => 'integer',
            'active' => 'boolean',
            'shared_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function isSystem(): bool
    {
        return $this->organization_id === null;
    }

    /**
     * O texto de um descritor como o índice único o compara: NFC, espaços colapsados, minúsculas.
     */
    public static function descriptorKey(string $text): string
    {
        $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);
        $clean = trim(preg_replace('/\s+/u', ' ', is_string($normalized) ? $normalized : $text) ?? '');

        return mb_substr(mb_strtolower($clean), 0, self::DESCRIPTOR_TEXT_MAX);
    }

    public function isDescriptor(): bool
    {
        return in_array($this->kind, DescriptorDimension::kinds(), true);
    }

    public function isLearning(): bool
    {
        return in_array($this->kind, LearningKind::kinds(), true);
    }

    public function learningKind(): ?LearningKind
    {
        return LearningKind::tryFrom($this->kind);
    }

    /**
     * The learnings one person may read and choose, in the current organization (the global scope):
     * their own, and the system's (from a registered curriculum source). A colleague's learnings are
     * never in scope — sharing them is not offered. Archived ones included — callers that offer
     * learnings to pick add `notArchived()`.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeLearningsVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn($this->qualifyColumn('kind'), LearningKind::kinds())
            ->where(fn (Builder $visible) => $visible
                ->where(fn (Builder $own) => $own
                    ->whereNotNull($this->qualifyColumn('organization_id'))
                    ->where($this->qualifyColumn('user_id'), $user->getKey()))
                ->orWhere(fn (Builder $system) => $system
                    ->whereNull($this->qualifyColumn('organization_id'))
                    ->whereNull($this->qualifyColumn('user_id'))
                    ->where($this->qualifyColumn('active'), true)));
    }

    /**
     * The key two other names of one learning compare by: NFC, spaces collapsed, lower case and without
     * accents — so «frações» and «fracoes» are the same name, as the database collation sees them.
     */
    public static function aliasKey(string $text): string
    {
        $decomposed = \Normalizer::normalize(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), \Normalizer::FORM_D);
        $plain = preg_replace('/\p{Mn}+/u', '', is_string($decomposed) ? $decomposed : $text) ?? $text;

        return mb_strtolower($plain);
    }

    /**
     * The key two learnings of one person compare by to refuse a repeated one: the same type, the same
     * short name (as `descriptorKey()` normalises it), the same subject and the same school year.
     * Used only to stop a repeat while writing — never to join two existing entries.
     */
    public static function learningKey(string $kind, string $label, ?int $subjectId, ?string $gradeLevel): string
    {
        return $kind.'|'.self::descriptorKey($label).'|'.($subjectId ?? '').'|'.mb_strtolower(trim((string) $gradeLevel));
    }

    public function dimension(): ?DescriptorDimension
    {
        return DescriptorDimension::tryFrom($this->kind);
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id !== null && (int) $this->user_id === (int) $user->getKey();
    }

    public function isShared(): bool
    {
        return $this->shared_at !== null;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * The descriptors one person may read, in the current organization (the global scope): their
     * own and the ones a colleague shared with the school — while that colleague still belongs to
     * the organization and the account is active (a shared descriptor of someone who left, or of
     * an anonymised account, is no longer offered). Archived ones included — callers that offer
     * descriptors to pick add `notArchived()`.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeDescriptorsVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn($this->qualifyColumn('kind'), DescriptorDimension::kinds())
            ->whereNotNull($this->qualifyColumn('organization_id'))
            ->where(fn (Builder $visible) => $visible
                ->where($this->qualifyColumn('user_id'), $user->getKey())
                ->orWhere(fn (Builder $shared) => $shared
                    ->whereNotNull($this->qualifyColumn('user_id'))
                    ->whereNotNull($this->qualifyColumn('shared_at'))
                    ->whereExists(fn ($membership) => $membership->selectRaw('1')
                        ->from('organization_memberships')
                        ->whereColumn('organization_memberships.user_id', $this->qualifyColumn('user_id'))
                        ->whereColumn('organization_memberships.organization_id', $this->qualifyColumn('organization_id')))
                    ->whereExists(fn ($owner) => $owner->selectRaw('1')
                        ->from('users')
                        ->whereColumn('users.id', $this->qualifyColumn('user_id'))
                        ->whereNull('users.deactivated_at'))));
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeNotArchived(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('archived_at'));
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeOfKind(Builder $query, string $kind): void
    {
        $query->where('kind', $kind)->where('active', true);
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeAnsweringDifficulty(Builder $query, string $code): void
    {
        $query->where('kind', self::KIND_STRATEGY)
            ->where('related_code', $code)
            ->where('active', true);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Subject, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /**
     * @return BelongsTo<CurriculumSource, $this>
     */
    public function curriculumSource(): BelongsTo
    {
        return $this->belongsTo(CurriculumSource::class);
    }

    /**
     * @return HasMany<LibraryEntryAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(LibraryEntryAlias::class, 'entry_id');
    }

    /**
     * The questions (or groups, or whole elements) this learning was associated with, removed ones included.
     *
     * @return HasMany<LearningLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(LearningLink::class, 'entry_id');
    }
}

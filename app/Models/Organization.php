<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A workspace. Every teacher gets a personal one on registration; an institution
 * gets an institutional one that can hold many members.
 *
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property OrganizationType $type
 * @property int $owner_id
 * @property string $timezone
 * @property string $locale
 * @property string|null $jurisdiction ISO 3166-1 alpha-2; NULL = never stated, not "Portugal"
 * @property int|null $default_scale_id A escala da organização: os perfis novos abrem com ela.
 *                                      Fora do `#[Fillable]`; só `SetOrganizationDefaultScale` a escreve.
 * @property bool $is_test_account An account that exists to try the product out, and
 *                                 to which nothing was ever promised. Says nothing
 *                                 about what it may do — see `SetTestAccount`.
 * @property bool $is_internal_demo The platform's own demonstration account, with fictitious
 *                                  data only: out of the commercial indicators, the usage
 *                                  metrics and the automatic communications, and isolated from
 *                                  every cross-account feature (`InternalDemo`). Written only
 *                                  by `ProvisionInternalDemoAccount`.
 * @property int|null $sandbox_of_user_id Set only on a pilot sandbox organization: whose it
 *                                        is (`PilotSandbox`). Never a trait of the person.
 * @property string $usage_classification Para as métricas de utilização (`UsageClassification`);
 *                                        nasce `real` e só `SetUsageClassification` a escreve.
 * @property Carbon|null $usage_classified_at
 * @property Carbon|null $closure_requested_at
 * @property Carbon|null $scheduled_deletion_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
// `is_test_account` is DELIBERATELY ABSENT from this list. A public signup must
// never be able to declare itself a test account — not through a stray
// `$request->all()`, not by a caller copying another organization's attributes.
// It is written in exactly one place, `SetTestAccount`, which demands an
// operator and leaves an audit trail. `usage_classification` and
// `usage_classified_at` are absent for the same reason (`SetUsageClassification`),
// and so is `is_internal_demo` (`ProvisionInternalDemoAccount`).
#[Fillable(['name', 'type', 'owner_id', 'timezone', 'locale', 'jurisdiction'])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, HasUlids;

    /**
     * O valor de origem de toda a conta é «utilização real» até prova em contrário
     * (decisão de 2026-11-03, docs/usage-insights-decisions.md). Fica aqui, e não só
     * no DEFAULT da coluna, para que `Organization::create()` o devolva sem `fresh()`.
     * A coluna continua fora do `#[Fillable]`: só `SetUsageClassification` a muda.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'usage_classification' => 'real',
    ];

    /**
     * Keep the auto-increment id as the primary key for foreign keys and joins,
     * but expose the ULID in URLs so record ids are not guessable or countable.
     *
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
            'type' => OrganizationType::class,
            'is_test_account' => 'boolean',
            'is_internal_demo' => 'boolean',
            'sandbox_of_user_id' => 'integer',
            'usage_classified_at' => 'datetime',
            'closure_requested_at' => 'datetime',
            'scheduled_deletion_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Who this school is on a document — absent until somebody fills it in.
     *
     * @return HasOne<OrganizationIdentity, $this>
     */
    public function identity(): HasOne
    {
        return $this->hasOne(OrganizationIdentity::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_memberships')
            ->withPivot('joined_at')
            ->withTimestamps();
    }

    /**
     * «Hoje» NA ORGANIZAÇÃO: o dia civil do relógio dela (`timezone`), à meia-noite local.
     * É a convenção do ensino (sessões e horário leem `CarbonImmutable::now($organization->timezone)`)
     * e a ÚNICA fonte de «hoje» dos acompanhamentos: a vigência abre e fecha à meia-noite local
     * da organização, não à do relógio da aplicação.
     */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone)->startOfDay();
    }

    public function isPersonal(): bool
    {
        return $this->type === OrganizationType::Personal;
    }

    /**
     * @return HasMany<OrganizationInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class);
    }

    /**
     * The platform's own demonstration account (fictitious data only). Read
     * through `InternalDemo` everywhere a decision depends on it, so the rule
     * stays the same for a model and for a query. Never inferred from the name.
     */
    public function isInternalDemo(): bool
    {
        return (bool) ($this->is_internal_demo ?? false);
    }

    /**
     * The sandbox organization of one pilot person (fictitious data only), read
     * through `PilotSandbox`. Written only by `ProvisionPilotSandbox`.
     */
    public function isPilotSandbox(): bool
    {
        return ($this->sandbox_of_user_id ?? null) !== null;
    }

    /**
     * A voluntary, recoverable closure request against the whole workspace —
     * never a substitute for removing one member. See docs/account-closure.md.
     */
    public function isClosureRequested(): bool
    {
        return $this->closure_requested_at !== null;
    }

    /**
     * `scheduled_deletion_at` is stamped once, at request time, from the
     * policy days in force that moment
     * (App\Actions\Organizations\RequestOrganizationClosure). It does not
     * move if the policy changes later.
     */
    public function isEligibleForDeletion(): bool
    {
        return $this->closure_requested_at !== null
            && $this->scheduled_deletion_at !== null
            && $this->scheduled_deletion_at->isPast();
    }

    /**
     * @param  Builder<Organization>  $query
     * @return Builder<Organization>
     */
    public function scopeClosureRequested($query)
    {
        return $query->whereNotNull('closure_requested_at');
    }

    /**
     * @param  Builder<Organization>  $query
     * @return Builder<Organization>
     */
    public function scopeEligibleForDeletion($query)
    {
        return $query->whereNotNull('closure_requested_at')
            ->where('scheduled_deletion_at', '<=', now());
    }
}

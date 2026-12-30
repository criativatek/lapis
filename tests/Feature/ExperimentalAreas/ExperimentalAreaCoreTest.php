<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Actions\Entitlements\RenewCapabilityGrant;
use App\Actions\Entitlements\RevokeCapabilityGrant;
use App\Actions\ExperimentalAreas\AcceptExperimentalAreaConditions;
use App\Actions\ExperimentalAreas\GrantExperimentalAreaAccess;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\CapabilityGrantSource;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\Trial\TrialEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * O núcleo «área experimental» (desligado por omissão), usado primeiro pela Educação Especial e
 * Inclusão (módulo `accompaniment`). A adesão é uma concessão datada com o motivo fixo da área;
 * não consome o período experimental do Pro, não toca em subscrições nem noutras concessões.
 *
 * SÓ DADOS FICTÍCIOS. As datas são fictícias e servem só o teste.
 */
class ExperimentalAreaCoreTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const UNTIL = '2027-06-30';

    /**
     * O dia fictício dos testes: depois da data legal da Educação Especial (que não pode ser anterior a
     * `PrivacyVersion::SPECIAL_EDUCATION_FIRST_DATE`). Sem essa data alcançada a área está fechada —
     * ver `ExperimentalAreaLegalDateTest`.
     */
    private const TODAY = '2027-01-04';

    private const LEGAL_DATE = '2027-01-01';

    private User $teacher;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday(self::TODAY);
        $this->withoutVite();
        config([
            'lapis.experimental_areas.accompaniment' => ['activation' => 'off', 'until' => null],
            'lapis.legal.special_education_effective_from' => self::LEGAL_DATE,
        ]);

        // Uma conta pessoal SEM override: o acesso, quando houver, vem só da concessão.
        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia da Área']);
        $this->organization = $this->teacher->personalOrganization();

        $this->admin = User::factory()->create(['name' => 'Operadora Fictícia']);
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    private function area(): ExperimentalArea
    {
        return ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
    }

    private function open(string $activation = ExperimentalArea::SELF_SERVICE, ?string $until = self::UNTIL): void
    {
        config(['lapis.experimental_areas.accompaniment' => ['activation' => $activation, 'until' => $until]]);
    }

    private function state(?Organization $organization = null): AccessState
    {
        app(Entitlements::class)->flush();

        return app(Entitlements::class)->accessStateFor($organization ?? $this->organization, 'accompaniment');
    }

    private function activationStatus(?Organization $organization = null, ?User $user = null): string
    {
        app(Entitlements::class)->flush();

        return app(ExperimentalAreaActivation::class)->status($organization ?? $this->organization, $user ?? $this->teacher, $this->area());
    }

    /**
     * A concessão por quem a pede. Pelo próprio, como na ativação autónoma, a aceitação das condições
     * em vigor grava-se antes (`GrantExperimentalAreaAccess` exige-a) — só com a área aberta em
     * `self_service`, como no percurso real.
     */
    private function grantFor(?Organization $organization = null, ?User $by = null): CapabilityGrant
    {
        $organization ??= $this->organization;
        $by ??= $this->teacher;

        // Só onde a ativação autónoma o permitiria: com a área fechada não se aceita nada.
        if (! $by->is_platform_admin && $this->area()->activation() === ExperimentalArea::SELF_SERVICE && $this->area()->isOpen($organization->timezone)) {
            app(AcceptExperimentalAreaConditions::class)->handle($organization, $by, $this->area());
        }

        return app(GrantExperimentalAreaAccess::class)->handle($organization, $this->area(), $by);
    }

    private function grantsOf(Organization $organization): int
    {
        return CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->count();
    }

    private function assertRefused(callable $callback): void
    {
        try {
            $callback();
            $this->fail('A adesão devia ter sido recusada.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('area', $exception->errors());
        }
    }

    #[Test]
    public function with_no_configuration_the_area_is_off_and_nothing_changes(): void
    {
        $this->assertSame(ExperimentalArea::OFF, $this->area()->activation());
        $this->assertNull($this->area()->endsAt('Europe/Lisbon'));
        $this->assertFalse($this->area()->isOpen('Europe/Lisbon'));

        $this->assertSame(AccessState::Locked, $this->state());
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn ($page) => $page->component('ModuleUnavailable')->where('experimental', true));

        $this->assertRefused(fn () => $this->grantFor());
        $this->assertRefused(fn () => $this->grantFor(by: $this->admin));

        // Uma data sem modo ligado também não abre a área (nem o modo sem data).
        $this->open(ExperimentalArea::OFF);
        $this->assertFalse($this->area()->isOpen('Europe/Lisbon'));
        $this->assertRefused(fn () => $this->grantFor(by: $this->admin));
        $this->open(ExperimentalArea::SELF_SERVICE, null);
        $this->assertFalse($this->area()->isOpen('Europe/Lisbon'));
        $this->assertRefused(fn () => $this->grantFor());

        $this->assertSame(0, $this->grantsOf($this->organization));
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScopes()->where('event', 'like', 'experimental_area.%')->count());
    }

    #[Test]
    public function the_end_is_the_end_of_the_last_day_in_the_organization_timezone(): void
    {
        $this->open();

        $end = $this->area()->endsAt('Europe/Lisbon');
        $this->assertNotNull($end);
        $this->assertSame('2027-06-30 23:59:59', $end->setTimezone('Europe/Lisbon')->format('Y-m-d H:i:s'));
        // Hora de verão em Lisboa: o fim do dia local é 22:59:59 UTC.
        $this->assertSame('2027-06-30 22:59:59', $end->setTimezone('UTC')->format('Y-m-d H:i:s'));
    }

    /**
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function closedConfigurations(): array
    {
        return [
            'data passada' => ['self_service', '2026-10-14'],
            'data ilegível' => ['self_service', '2027-02-30'],
            'formato errado' => ['self_service', '30/06/2027'],
            'vazio' => ['self_service', ''],
            'modo desconhecido' => ['on', self::UNTIL],
            'modo ausente' => [null, self::UNTIL],
        ];
    }

    #[Test]
    #[DataProvider('closedConfigurations')]
    public function an_unusable_configuration_keeps_the_area_closed(mixed $activation, mixed $until): void
    {
        config(['lapis.experimental_areas.accompaniment' => ['activation' => $activation, 'until' => $until]]);

        $this->assertFalse($this->area()->isOpen('Europe/Lisbon'));
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());
        $this->assertRefused(fn () => $this->grantFor(by: $this->admin));
    }

    #[Test]
    public function the_activation_status_follows_the_account(): void
    {
        $this->open();
        $this->assertSame(ExperimentalAreaActivation::AVAILABLE, $this->activationStatus());

        // Quem não é dono da conta não adere por ela.
        $stranger = User::factory()->create();
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus(user: $stranger));

        // Numa instituição decide a administração.
        $head = User::factory()->create();
        $institution = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $institution->members()->attach($head->id, ['joined_at' => now()]);
        $this->subscribeOrganizationTo($institution, 'institutional');
        $this->assertSame(ExperimentalAreaActivation::INSTITUTION, $this->activationStatus($institution, $head));

        // Um bloqueio da administração não se contorna.
        $this->grantAccompaniment($this->organization, enabled: false);
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());
        $this->assertRefused(fn () => $this->grantFor());
        $this->assertRefused(fn () => $this->grantFor(by: $this->admin));
    }

    #[Test]
    public function a_suspended_or_closing_account_does_not_join(): void
    {
        $this->open();

        OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())
            ->update(['status' => SubscriptionStatus::Suspended->value]);
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());
        $this->assertRefused(fn () => $this->grantFor());

        $this->subscribeOrganizationTo($this->organization, 'base');
        $this->assertSame(ExperimentalAreaActivation::AVAILABLE, $this->activationStatus());

        $this->organization->forceFill(['closure_requested_at' => now()])->save();
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());
        $this->assertRefused(fn () => $this->grantFor(by: $this->admin));
    }

    #[Test]
    public function joining_gives_the_area_until_the_common_end_and_only_consultation_after(): void
    {
        $this->open();

        $grant = $this->grantFor();

        $this->assertSame(CapabilityGrantSource::Direct, $grant->source);
        $this->assertSame($this->area()->grantReason(), $grant->reason);
        $this->assertSame($this->teacher->id, $grant->granted_by);
        $this->assertSame(['accompaniment'], $grant->modules()->pluck('key')->all());
        $this->assertSame('2027-06-30 23:59:59', $grant->fresh()?->expires_at->setTimezone('Europe/Lisbon')->format('Y-m-d H:i:s'));
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('organization_id', $this->organization->id)->where('event', 'experimental_area.activated')->count());

        $this->assertSame(AccessState::Allowed, $this->state());
        $this->assertSame(ExperimentalAreaActivation::ACTIVE, $this->activationStatus());
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk();

        // A data é comum: aderir mais tarde dá o mesmo fim.
        $this->travelTo(Carbon::parse('2027-06-30 23:59:58', 'Europe/Lisbon'));
        $this->assertSame(AccessState::Allowed, $this->state());

        $this->travelTo(Carbon::parse('2027-07-01 00:00:00', 'Europe/Lisbon'));
        $this->assertSame(AccessState::ReadOnly, $this->state());
        $this->assertSame(ExperimentalAreaActivation::ENDED, $this->activationStatus());
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk();
        $this->actAs($this->teacher, $this->organization)->postJson('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'direct_support',
        ])->assertForbidden()->assertJsonPath('message', 'A experimentação desta área terminou: pode consultar e exportar, mas não alterar.');
        $this->assertSame(0, $this->inTenant($this->organization, fn () => Accompaniment::count()));

        // Nada se apaga: a concessão fica, apenas expirada.
        $this->assertSame(1, $this->grantsOf($this->organization));
    }

    #[Test]
    public function joining_later_gives_the_same_end(): void
    {
        $this->open();
        $this->travelTo(Carbon::parse('2027-05-02 16:20:00', 'Europe/Lisbon'));

        $grant = $this->grantFor();

        $this->assertSame('2027-06-30 23:59:59', $grant->fresh()?->expires_at->setTimezone('Europe/Lisbon')->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function in_request_mode_only_the_platform_grants(): void
    {
        $this->open(ExperimentalArea::REQUEST);

        $this->assertRefused(fn () => $this->grantFor());
        $this->assertSame(0, $this->grantsOf($this->organization));

        $grant = $this->grantFor(by: $this->admin);

        $this->assertSame($this->admin->id, $grant->granted_by);
        $this->assertSame(AccessState::Allowed, $this->state());
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->whereNull('organization_id')->where('event', 'experimental_area.granted')->count());
    }

    #[Test]
    public function joining_twice_keeps_a_single_grant(): void
    {
        $this->open();

        $first = $this->grantFor();
        $second = $this->grantFor();
        $third = $this->grantFor(by: $this->admin);

        $this->assertTrue($first->is($second));
        $this->assertTrue($first->is($third));
        $this->assertSame(1, $this->grantsOf($this->organization));
    }

    #[Test]
    public function joining_consumes_no_pro_trial_and_touches_no_subscription_nor_other_grant(): void
    {
        $this->open();
        $trial = app(TrialEligibility::class);
        $pilot = app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->admin, ['accompaniment'], 90, 'Piloto fictício');
        $subscriptionsBefore = OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())->get()->toArray();
        $usedBefore = $trial->usedBefore($this->organization);
        $canActivateBefore = $trial->canActivate($this->organization, $this->teacher);

        // Uma concessão manual em vigor não impede a adesão: a da área soma-se.
        $this->assertSame(ExperimentalAreaActivation::AVAILABLE, $this->activationStatus());
        $this->grantFor();

        $this->assertFalse($usedBefore);
        $this->assertSame($usedBefore, $trial->usedBefore($this->organization));
        $this->assertSame($canActivateBefore, $trial->canActivate($this->organization, $this->teacher));
        $this->assertSame($subscriptionsBefore, OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())->get()->toArray());

        $pilotAfter = CapabilityGrant::query()->withoutGlobalScope('organization')->findOrFail($pilot->id);
        $this->assertNull($pilotAfter->revoked_at);
        $this->assertTrue($pilot->expires_at->equalTo($pilotAfter->expires_at));
        $this->assertSame('Piloto fictício', $pilotAfter->reason);
        $this->assertSame(2, $this->grantsOf($this->organization));
    }

    #[Test]
    public function one_organization_joining_changes_nothing_for_another(): void
    {
        $this->open();
        $other = User::factory()->create(['name' => 'Outra Professora Fictícia']);
        $otherOrganization = $other->personalOrganization();

        $this->grantFor();

        $this->assertSame(AccessState::Allowed, $this->state());
        $this->assertSame(AccessState::Locked, $this->state($otherOrganization));
        $this->assertSame(ExperimentalAreaActivation::AVAILABLE, $this->activationStatus($otherOrganization, $other));
        $this->actAs($other, $otherOrganization)->get('/acompanhamento')->assertForbidden();
        // Nem o dono de outra conta adere por esta, nem esta pela outra.
        $this->assertRefused(fn () => $this->grantFor($otherOrganization, $this->teacher));
        $this->assertSame(0, $this->grantsOf($otherOrganization));

        // E revogar a de uma não toca na da outra.
        $otherGrant = $this->grantFor($otherOrganization, $other);
        app(RevokeCapabilityGrant::class)->handle(CapabilityGrant::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->id)->sole(), $this->admin);
        $this->assertNull($otherGrant->fresh()?->revoked_at);
        $this->assertSame(AccessState::Allowed, $this->state($otherOrganization));
        $this->assertSame(AccessState::Locked, $this->state());
    }

    #[Test]
    public function a_personal_account_works_without_a_class_after_joining(): void
    {
        $this->open();
        $this->grantFor();

        $this->actAs($this->teacher, $this->organization)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'direct_support',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->inTenant($this->organization, function (): void {
            $student = Accompaniment::query()->sole()->student;
            $this->assertSame(0, $student->enrollments()->count());
            $this->assertSame(0, SchoolClass::count());
        });
    }

    #[Test]
    public function a_revoked_campaign_closes_the_area_and_does_not_come_back_by_itself(): void
    {
        $this->open();
        $grant = $this->grantFor();

        app(RevokeCapabilityGrant::class)->handle($grant, $this->admin);

        $this->assertSame(AccessState::Locked, $this->state());
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());
        $this->assertRefused(fn () => $this->grantFor());

        // Nem depois do fim a revogação se transforma em consulta.
        $this->travelTo(Carbon::parse('2027-07-02 10:00:00', 'Europe/Lisbon'));
        $this->assertSame(AccessState::Locked, $this->state());
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());
    }

    #[Test]
    public function an_administration_block_beats_an_ended_campaign(): void
    {
        $this->open();
        $this->grantFor();
        $this->travelTo(Carbon::parse('2027-07-02 10:00:00', 'Europe/Lisbon'));
        $this->assertSame(AccessState::ReadOnly, $this->state());

        $this->grantAccompaniment($this->organization, enabled: false);

        $this->assertSame(AccessState::Locked, $this->state());
    }

    #[Test]
    public function a_manual_pilot_grant_still_closes_at_its_end(): void
    {
        // Comportamento atual: o fim de uma concessão manual fecha a área. A área experimental não
        // muda isto, nem ligada.
        $this->open();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->admin, ['accompaniment'], 30, 'Piloto fictício');
        $this->assertSame(AccessState::Allowed, $this->state());

        $this->travel(31)->days();

        $this->assertSame(AccessState::Locked, $this->state());
    }

    #[Test]
    public function a_renewal_keeps_the_area_and_revoking_the_renewal_ends_both(): void
    {
        $this->open();
        $original = $this->grantFor();

        $renewal = app(RenewCapabilityGrant::class)->handle($original, $this->admin, 30);

        $this->assertSame($this->area()->grantReason(), $renewal->reason);
        $this->assertTrue($renewal->starts_at->equalTo($original->fresh()?->expires_at));

        app(RevokeCapabilityGrant::class)->handle($renewal, $this->admin);

        $this->assertNotNull($original->fresh()?->revoked_at);
        $this->assertSame(AccessState::Locked, $this->state());
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());

        // Nem depois do fim de ambas fica em consulta.
        $this->travelTo(Carbon::parse('2027-08-15 10:00:00', 'Europe/Lisbon'));
        $this->assertSame(AccessState::Locked, $this->state());
    }

    #[Test]
    public function during_a_renewal_the_status_is_active_and_revoking_the_original_ends_both(): void
    {
        $this->open();
        $original = $this->grantFor();
        $renewal = app(RenewCapabilityGrant::class)->handle($original, $this->admin, 30);

        // Já na renovação: o acesso e o estado da adesão dizem o mesmo.
        $this->travelTo(Carbon::parse('2027-07-05 10:00:00', 'Europe/Lisbon'));
        $this->assertSame(AccessState::Allowed, $this->state());
        $this->assertSame(ExperimentalAreaActivation::ACTIVE, $this->activationStatus());

        // Terminada também a renovação: consulta, e a adesão diz «terminada».
        $this->travelTo(Carbon::parse('2027-08-01 10:00:00', 'Europe/Lisbon'));
        $this->assertSame(AccessState::ReadOnly, $this->state());
        $this->assertSame(ExperimentalAreaActivation::ENDED, $this->activationStatus());

        // Revogar a original (já terminada) fecha tudo.
        app(RevokeCapabilityGrant::class)->handle($original, $this->admin);
        $this->assertNotNull($renewal->fresh()?->revoked_at);
        $this->assertSame(AccessState::Locked, $this->state());
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $this->activationStatus());
    }

    #[Test]
    public function revoking_the_original_while_the_renewal_is_in_force_closes_the_area(): void
    {
        $this->open();
        $original = $this->grantFor();
        $renewal = app(RenewCapabilityGrant::class)->handle($original, $this->admin, 30);
        $this->travelTo(Carbon::parse('2027-07-05 10:00:00', 'Europe/Lisbon'));

        app(RevokeCapabilityGrant::class)->handle($original, $this->admin);

        $this->assertNotNull($renewal->fresh()?->revoked_at);
        $this->assertSame(AccessState::Locked, $this->state());
    }

    #[Test]
    public function nobody_but_the_owner_or_the_platform_gets_even_the_existing_grant(): void
    {
        $this->open();
        $this->grantFor();
        $stranger = User::factory()->create();

        $this->assertRefused(fn () => $this->grantFor(by: $stranger));
        $this->assertSame(1, $this->grantsOf($this->organization));
    }

    #[Test]
    public function the_area_reason_is_recognised_as_the_database_compares_it(): void
    {
        $reason = $this->area()->grantReason();

        $this->assertSame('accompaniment', ExperimentalAreas::forGrantReason($reason)?->key());
        $this->assertSame('accompaniment', ExperimentalAreas::forGrantReason(' EXPERIMENTACAO DA AREA — educacao especial e inclusao ')?->key());
        $this->assertNull(ExperimentalAreas::forGrantReason('Piloto fictício'));
        $this->assertNull(ExperimentalAreas::forGrantReason(null));
    }

    #[Test]
    public function a_manual_grant_cannot_use_the_reserved_reason(): void
    {
        $url = "/admin/accounts/{$this->organization->ulid}/capability-grants";

        foreach ([$this->area()->grantReason(), 'experimentação DA ÁREA — Educação Especial e Inclusão', 'Experimentacao da area — educacao especial e inclusao'] as $reason) {
            $this->actingAs($this->admin)->post($url, ['module_keys' => ['accompaniment'], 'duration_days' => 30, 'reason' => $reason])
                ->assertSessionHasErrors('reason');
        }
        $this->actingAs($this->admin)->postJson($url, ['module_keys' => ['accompaniment'], 'duration_days' => 30, 'reason' => $this->area()->grantReason()])
            ->assertUnprocessable();
        $this->assertSame(0, $this->grantsOf($this->organization));

        $this->actingAs($this->admin)->post($url, ['module_keys' => ['accompaniment'], 'duration_days' => 30, 'reason' => 'Piloto fictício'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->grantsOf($this->organization));
    }

    #[Test]
    public function the_area_reason_on_another_module_is_not_an_area_grant(): void
    {
        $this->open();
        $grant = new CapabilityGrant;
        $grant->forceFill([
            'organization_id' => $this->organization->id, 'source' => CapabilityGrantSource::Direct, 'capability_voucher_id' => null,
            'granted_by' => null, 'reason' => $this->area()->grantReason(),
            'starts_at' => now()->subMonth(), 'expires_at' => now()->subDay(),
        ])->save();
        $grant->modules()->attach(Module::query()->where('key', 'calendar_import')->firstOrFail()->getKey());

        $this->assertFalse($this->area()->hasExpiredGrant($this->organization));
        $this->assertSame(AccessState::Locked, $this->state());
        $this->assertSame(ExperimentalAreaActivation::AVAILABLE, $this->activationStatus());
    }

    #[Test]
    public function the_backoffice_offers_to_revoke_an_ended_area_grant(): void
    {
        $this->open();
        $this->grantFor();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->admin, ['accompaniment'], 30, 'Piloto fictício');
        $this->travelTo(Carbon::parse('2027-07-02 10:00:00', 'Europe/Lisbon'));

        $this->actingAs($this->admin)->get("/admin/commercial/{$this->organization->ulid}")->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('capabilityGrants', fn (Collection $grants) => $grants->pluck('areaGrant', 'reason')->all() == [
                    $this->area()->grantReason() => true,
                    'Piloto fictício' => false,
                ])
                ->where('capabilityDefaults.experimentalDaysByKey.accompaniment', 90));

        // E revogá-la depois do fim fecha a consulta.
        $this->actingAs($this->admin)->post("/admin/accounts/{$this->organization->ulid}/capability-grants/".CapabilityGrant::query()->withoutGlobalScope('organization')
            ->where('reason', $this->area()->grantReason())->sole()->ulid.'/revoke')->assertRedirect();
        $this->assertSame(AccessState::Locked, $this->state());
    }
}

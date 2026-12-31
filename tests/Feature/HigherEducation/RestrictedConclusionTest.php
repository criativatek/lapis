<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Actions\Entitlements\RevokeCapabilityGrant;
use App\Models\AcademicYear;
use App\Models\CapabilityGrant;
use App\Models\DataExport;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\HigherEducationGrid;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/** Depois do fim do acesso: o período de conclusão configurado e, depois, consulta e exportação. */
class RestrictedConclusionTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $unit;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2027-05-03 10:00:00');
        config([
            'lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true,
            'lapis.higher_education.experimental_until' => '2027-08-31',
            // Valor arbitrário, só para o teste.
            'lapis.higher_education.conclusion_days' => 7,
        ]);
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictícia Conclusão');
        $this->teacher->forceFill(['teaching_levels' => TeachingLevels::Higher])->save();
        $this->actAs($this->teacher, $this->organization);
    }

    /** @return array<string, array{bool}> */
    public static function origins(): array
    {
        return ['ativação autónoma' => [true], 'concessão administrativa' => [false]];
    }

    private function open(bool $selfService): void
    {
        if ($selfService) {
            $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertSessionHasNoErrors();
        } else {
            $admin = User::factory()->create();
            $admin->forceFill(['is_platform_admin' => true])->save();
            // Até ao fim de 31/08/2027.
            app(GrantCapabilitiesDirectly::class)->handle($this->organization, $admin, ['higher_education'], 120, 'Concessão fictícia');
            CapabilityGrant::query()->withoutGlobalScope('organization')->toBase()
                ->where('organization_id', $this->organization->getKey())->update(['expires_at' => '2027-08-31 23:59:59']);
            app(Entitlements::class)->flush();
            $this->post('/superior/condicoes', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertSessionHasNoErrors();
        }

        $this->send('post', '/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'])->assertSessionHasNoErrors();
        $year = app(CurrentOrganization::class)->runFor($this->organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $this->send('post', '/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => 'Turma Fictícia'])->assertSessionHasNoErrors();
        $this->unit = app(CurrentOrganization::class)->runFor($this->organization, fn () => SchoolClass::query()->sole());
        $this->send('post', "/superior/unidades/{$this->unit->ulid}/estudantes", ['name' => 'Estudante Fictício A'])->assertSessionHasNoErrors();
    }

    private function send(string $method, string $url, array $data = [])
    {
        app(Entitlements::class)->flush();

        return $this->{$method}($url, $data);
    }

    private function state(): AccessState
    {
        app(Entitlements::class)->flush();

        return app(Entitlements::class)->accessStateFor($this->organization, 'higher_education');
    }

    private function enrollment(): Enrollment
    {
        return app(CurrentOrganization::class)->runFor($this->organization, fn () => Enrollment::query()->sole());
    }

    #[DataProvider('origins')]
    public function test_the_conclusion_period_allows_finishing_but_not_creating(bool $selfService): void
    {
        $this->open($selfService);
        $this->assertSame(AccessState::Allowed, $this->state());

        $this->travelTo('2027-09-01 09:00:00');
        $this->assertSame(AccessState::Concluding, $this->state());

        $year = app(CurrentOrganization::class)->runFor($this->organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());

        $this->send('post', '/superior/anos', ['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-07-31'])->assertForbidden();
        $this->send('post', '/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Outra', 'code' => 'UF02', 'label' => 'T2'])->assertForbidden();
        $this->send('post', "/superior/unidades/{$this->unit->ulid}/estudantes", ['name' => 'Estudante Fictício B'])->assertForbidden();
        $this->send('postJson', "/superior/unidades/{$this->unit->ulid}/estudantes/lista/pre-visualizar", ['text' => 'F02;Bruno Fictício'])
            ->assertForbidden()->assertJsonPath('reason', 'higher_education_conclusion');
        $this->send('post', "/superior/unidades/{$this->unit->ulid}/grelhas", ['season' => 'normal'])->assertForbidden();

        app(CurrentOrganization::class)->runFor($this->organization, function (): void {
            $this->assertSame(1, AcademicYear::query()->where('education_level', EducationLevel::Higher)->count());
            $this->assertSame(1, SchoolClass::query()->count());
            $this->assertSame(1, Enrollment::query()->count());
            $this->assertSame(0, HigherEducationGrid::query()->count());
        });

        // Um pedido do Inertia volta atrás com a mensagem, sem perder o que estava escrito.
        $this->send('post', '/superior/anos', [])->assertForbidden();
        app(Entitlements::class)->flush();
        $this->withHeader('X-Inertia', 'true')->from('/superior')->post('/superior/anos', ['label' => 'x'])
            ->assertRedirect('/superior')->assertSessionHasErrors('conclusion');
        $this->flushHeaders();

        // Terminar o trabalho em curso: corrigir o estudante e a identificação da unidade continua.
        $this->send('put', "/superior/unidades/{$this->unit->ulid}/estudantes/{$this->enrollment()->ulid}", ['name' => 'Estudante Fictício Corrigido', 'seen_name' => 'Estudante Fictício A', 'seen_number' => null])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->send('get', '/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canCreate', false)
            ->where('higherExperiment.ended', false)
            ->where('higherExperiment.concludingUntil', '07/09/2027'));
        $this->send('get', "/superior/unidades/{$this->unit->ulid}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canEdit', true)->where('creationClosed', true));
        $this->send('get', "/superior/unidades/{$this->unit->ulid}/exportar")->assertOk();

        // A cópia pessoal pede-se durante a conclusão e depois dela.
        $this->send('post', '/data-exports')->assertSessionHasNoErrors()->assertRedirect();

        // O último dia ainda conta; no dia seguinte fica só consulta e exportação.
        $this->travelTo('2027-09-07 23:00:00');
        $this->assertSame(AccessState::Concluding, $this->state());
        $this->travelTo('2027-09-08 00:30:00');
        $this->assertSame(AccessState::ReadOnly, $this->state());
        $this->send('put', "/superior/unidades/{$this->unit->ulid}/estudantes/{$this->enrollment()->ulid}", ['name' => 'Outro'])->assertForbidden();
        $this->send('get', "/superior/unidades/{$this->unit->ulid}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canEdit', false)->where('higherExperiment.ended', true)->where('higherExperiment.concludingUntil', null));
        $this->send('get', "/superior/unidades/{$this->unit->ulid}/exportar")->assertOk();
        $this->send('post', '/data-exports')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, DataExport::query()->withoutGlobalScope('organization')->where('status', 'ready')->count());
        $this->assertSame(1, app(CurrentOrganization::class)->runFor($this->organization, fn () => Enrollment::query()->count()));
    }

    public function test_the_prior_warning_announces_the_conclusion(): void
    {
        $this->open(true);
        $this->travelTo('2027-08-02 09:00:00');
        $this->send('get', '/superior')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.endsOn', '31/08/2027')
            ->where('higherExperiment.conclusionEndsOn', '07/09/2027')
            ->where('higherExperiment.concludingUntil', null)
            ->where('canCreate', true));
    }

    public function test_without_configuration_there_is_no_conclusion(): void
    {
        $this->assertSame(0, (require base_path('config/lapis.php'))['higher_education']['conclusion_days']);
        config(['lapis.higher_education.conclusion_days' => 0]);
        $this->open(false);
        $this->travelTo('2027-09-01 09:00:00');
        $this->assertSame(AccessState::ReadOnly, $this->state());
    }

    public function test_a_suspended_account_has_no_conclusion_but_keeps_reading(): void
    {
        $this->open(true);
        OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())
            ->update(['status' => SubscriptionStatus::Suspended->value]);
        $this->travelTo('2027-09-01 09:00:00');
        $this->assertSame(AccessState::ReadOnly, $this->state());
    }

    public function test_a_revocation_by_the_administration_opens_no_conclusion(): void
    {
        $this->open(false);
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $grant = CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->getKey())->sole();
        app(RevokeCapabilityGrant::class)->handle($grant, $admin);
        $this->assertSame(AccessState::Locked, $this->state());
    }

    private function extraGrant(string $startsAt, string $expiresAt, ?string $revokedAt): void
    {
        $original = CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->getKey())->sole();
        $grant = $original->replicate(['ulid']);
        $grant->forceFill(['starts_at' => $startsAt, 'expires_at' => $expiresAt, 'revoked_at' => $revokedAt])->save();
        $grant->modules()->attach($original->modules()->pluck('modules.id')->all());
    }

    public function test_a_scheduled_renewal_revoked_before_starting_does_not_lock_the_end(): void
    {
        $this->open(false);
        $this->extraGrant('2027-09-01 00:00:00', '2027-12-31 23:59:59', '2027-06-01 00:00:00');

        $this->travelTo('2027-09-02 09:00:00');

        $this->assertSame(AccessState::Concluding, $this->state());
    }

    public function test_a_longer_grant_revoked_before_the_end_does_not_count(): void
    {
        $this->open(false);
        $this->extraGrant('2027-05-01 00:00:00', '2027-12-31 23:59:59', '2027-06-01 00:00:00');

        $this->travelTo('2027-09-02 09:00:00');

        $this->assertSame(AccessState::Concluding, $this->state());
    }

    public function test_a_teacher_closing_the_account_has_no_conclusion(): void
    {
        $this->open(true);
        $this->teacher->forceFill(['closure_requested_at' => '2027-08-01 00:00:00'])->save();

        $this->travelTo('2027-09-01 09:00:00');

        $this->assertSame(AccessState::ReadOnly, $this->state());
    }

    public function test_an_account_that_never_had_access_stays_locked(): void
    {
        $this->assertSame(AccessState::Locked, $this->state());
    }
}

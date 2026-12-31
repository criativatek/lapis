<?php

namespace Tests\Feature\TeachingLevels;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Actions\Entitlements\RenewCapabilityGrant;
use App\Actions\Entitlements\RevokeCapabilityGrant;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Activation;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/** O ciclo de uma ativação autónoma: limite, suspensão, bloqueio, fim do período. */
class SelfActivationLifecycleTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $unit;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true,
            'lapis.higher_education.experimental_until' => now()->addDays(100)->toDateString(),
        ]);
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictícia Ciclo');
        $this->teacher->forceFill(['teaching_levels' => TeachingLevels::Higher])->save();
        $this->actAs($this->teacher, $this->organization);
    }

    private function activate(): void
    {
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertSessionHasNoErrors();
        app(Entitlements::class)->flush();
    }

    private function createUnit(): void
    {
        $this->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'])->assertSessionHasNoErrors();
        $year = app(CurrentOrganization::class)->runFor($this->organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $this->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => 'Turma Fictícia'])->assertSessionHasNoErrors();
        $this->unit = app(CurrentOrganization::class)->runFor($this->organization, fn () => SchoolClass::query()->sole());
    }

    private function addStudent(string $name)
    {
        app(Entitlements::class)->flush();

        return $this->post("/superior/unidades/{$this->unit->ulid}/estudantes", ['name' => $name]);
    }

    private function state(): AccessState
    {
        app(Entitlements::class)->flush();

        return app(Entitlements::class)->accessStateFor($this->organization, 'higher_education');
    }

    private function grants(): int
    {
        return CapabilityGrant::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())->count();
    }

    private function suspend(): void
    {
        OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())
            ->update(['status' => SubscriptionStatus::Suspended->value]);
        app(Entitlements::class)->flush();
    }

    private function laterDate(): void
    {
        config(['lapis.higher_education.experimental_until' => now()->addDays(400)->toDateString()]);
    }

    public function test_the_experimental_limit_does_not_apply_to_an_administration_grant(): void
    {
        config(['lapis.higher_education.experimental_student_limit' => 1]);
        $this->activate();
        $this->createUnit();
        $this->addStudent('Estudante A')->assertSessionHasNoErrors();
        $this->addStudent('Estudante B')->assertSessionHasErrors('limit');

        // A mesma organização, mas com o acesso dado pela administração: sem limite novo.
        CapabilityGrant::query()->withoutGlobalScope('organization')->toBase()
            ->where('organization_id', $this->organization->getKey())->update(['reason' => 'Piloto fictício']);
        $this->addStudent('Estudante B')->assertSessionHasNoErrors();
    }

    public function test_a_suspended_account_neither_activates_nor_is_extended(): void
    {
        $this->suspend();
        $this->assertNotSame(Activation::AVAILABLE, app(Activation::class)->status($this->organization, $this->teacher));
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->grants());

        OrganizationSubscription::query()->withoutGlobalScope('organization')->update(['status' => SubscriptionStatus::Active->value]);
        app(Entitlements::class)->flush();
        $this->activate();
        $this->suspend();
        $this->laterDate();
        $this->artisan('lapis:higher-education-extend')->assertSuccessful();
        $this->assertSame(1, $this->grants());
    }

    public function test_an_administration_block_stops_the_extension(): void
    {
        $this->activate();
        (new OrganizationModuleOverride)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'module_id' => Module::query()->where('key', 'higher_education')->firstOrFail()->getKey(),
            'enabled' => false,
        ])->save();
        $this->laterDate();

        $this->artisan('lapis:higher-education-extend')->assertSuccessful();

        $this->assertSame(1, $this->grants());
    }

    public function test_after_the_period_the_work_stays_readable_and_exportable_but_not_writable(): void
    {
        $this->activate();
        $this->createUnit();
        $this->addStudent('Estudante A')->assertSessionHasNoErrors();

        $this->travel(150)->days();

        $this->assertSame(AccessState::ReadOnly, $this->state());
        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.ended', true)
            ->where('higherExperiment.endsOn', null)
            ->where('canCreate', false));
        app(Entitlements::class)->flush();
        $this->get("/superior/unidades/{$this->unit->ulid}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canEdit', false));
        app(Entitlements::class)->flush();
        $this->get("/superior/unidades/{$this->unit->ulid}/exportar")->assertOk();
        $this->addStudent('Estudante B')->assertForbidden();
        $this->get('/settings/education-levels')->assertInertia(fn (AssertableInertia $page) => $page->where('higherAccess', 'ended'));

        // A data avança: o acesso volta logo, sem esperar pelo comando e sem duplicar.
        $this->laterDate();
        $this->assertSame(AccessState::Allowed, $this->state());
        $this->addStudent('Estudante B')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->grants());

        $this->artisan('lapis:higher-education-extend')->assertSuccessful();
        $this->artisan('lapis:higher-education-extend')->assertSuccessful();
        $this->assertSame(2, $this->grants());
        $extended = AuditEvent::query()->withoutGlobalScopes()->where('event', 'higher_education.experiment_extended')->sole();
        $this->assertArrayNotHasKey('conditions_version', $extended->properties);
    }

    public function test_the_conflict_answer_of_a_pasted_list_also_carries_the_limit(): void
    {
        config(['lapis.higher_education.experimental_student_limit' => 1]);
        $this->activate();
        $this->createUnit();
        app(Entitlements::class)->flush();

        $this->postJson("/superior/unidades/{$this->unit->ulid}/estudantes/lista", [
            'text' => "Número;Nome\nF01;Ana Fictícia\nF02;Bruno Fictício",
            'operation' => (string) Str::ulid(),
            'fingerprint' => str_repeat('0', 64),
        ])->assertStatus(409)
            ->assertJsonPath('preview.can_confirm', false)
            ->assertJsonPath('preview.limit_message', fn (?string $message) => $message !== null);
    }

    public function test_an_empty_limit_variable_is_not_read_as_unlimited(): void
    {
        $name = 'LAPIS_HIGHER_EDUCATION_EXPERIMENTAL_STUDENT_LIMIT';
        $previous = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        $_ENV[$name] = $_SERVER[$name] = '';

        $config = require base_path('config/lapis.php');

        [$_ENV[$name], $_SERVER[$name]] = $previous;
        if ($previous[0] === null) {
            unset($_ENV[$name], $_SERVER[$name]);
        }
        $this->assertSame(500, $config['higher_education']['experimental_student_limit']);
    }

    public function test_a_revoked_renewal_keeps_the_expired_activation_read_only_even_if_the_date_moves(): void
    {
        $this->activate();
        $this->travel(150)->days();
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $original = CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->getKey())->sole();
        $renewal = app(RenewCapabilityGrant::class)->handle($original, $admin);
        app(RevokeCapabilityGrant::class)->handle($renewal, $admin);

        $this->laterDate();

        $this->assertSame(AccessState::ReadOnly, $this->state());
        $this->post('/superior/anos', ['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-07-31'])->assertForbidden();
        app(Entitlements::class)->flush();
        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('higherExperiment.ended', true));
    }

    public function test_the_end_is_not_announced_while_the_access_is_still_open(): void
    {
        $this->activate();
        $this->travel(150)->days();
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $admin, ['higher_education'], 90, 'Acesso dado pela administração');
        app(Entitlements::class)->flush();

        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.ended', false)
            ->where('higherExperiment.endsOn', null));
    }

    public function test_an_administration_override_brings_no_experimental_limit(): void
    {
        config(['lapis.higher_education.experimental_student_limit' => 1]);
        $this->activate();
        $this->createUnit();
        $this->addStudent('Estudante A')->assertSessionHasNoErrors();
        (new OrganizationModuleOverride)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'module_id' => Module::query()->where('key', 'higher_education')->firstOrFail()->getKey(),
            'enabled' => true,
        ])->save();

        $this->addStudent('Estudante B')->assertSessionHasNoErrors();
    }

    public function test_an_expired_activation_changes_no_other_module(): void
    {
        $this->activate();
        $map = function (): array {
            app(Entitlements::class)->flush();
            $states = app(Entitlements::class)->accessStatesFor($this->organization);
            ksort($states);

            return array_map(fn (AccessState $state): string => $state->value, $states);
        };
        $before = $map();

        $this->travel(150)->days();
        $after = $map();

        $this->assertSame('allowed', $before['higher_education']);
        $this->assertSame('read_only', $after['higher_education']);
        unset($before['higher_education'], $after['higher_education']);
        $this->assertNotSame([], $before);
        $this->assertSame($before, $after);
    }

    public function test_the_organization_is_locked_before_any_other_read_of_a_reactivation_or_a_new_enrolment(): void
    {
        $this->activate();
        $this->createUnit();
        $this->addStudent('Estudante A')->assertSessionHasNoErrors();

        app(CurrentOrganization::class)->runFor($this->organization, function (): void {
            $service = app(StudentEnrollmentService::class);
            $first = function (Closure $operation): string {
                $tables = [];
                DB::listen(function (QueryExecuted $query) use (&$tables): void {
                    if (preg_match('/^select .*? from ["`]?(\w+)/i', $query->sql, $match) === 1) {
                        $tables[] = $match[1];
                    }
                });
                DB::transaction($operation);

                return $tables[0] ?? '';
            };

            $enrollment = Enrollment::query()->sole();
            $this->assertSame('organizations', $first(fn () => $service->assertRoomToReactivate($enrollment)));
        });
        app(CurrentOrganization::class)->runFor($this->organization, function (): void {
            $tables = [];
            $class = SchoolClass::query()->sole();
            DB::listen(function (QueryExecuted $query) use (&$tables): void {
                if (preg_match('/^select .*? from ["`]?(\w+)/i', $query->sql, $match) === 1) {
                    $tables[] = $match[1];
                }
            });
            app(StudentEnrollmentService::class)->enrollNew($class, ['name' => 'Estudante B']);
            $this->assertSame('organizations', $tables[0]);
        });
    }
}

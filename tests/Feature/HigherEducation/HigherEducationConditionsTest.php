<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\HigherEducationConditionAcceptance;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationType;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Legal\HigherEducationLegalTexts;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/** As condições versionadas: sem aceitar a versão em vigor, o superior é só de consulta e exportação. */
class HigherEducationConditionsTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private const YEAR = ['label' => '2026/2027 Fictício', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictícia Condições');
        $this->grant($this->teacher, $this->organization);
        $this->actAs($this->teacher, $this->organization);
    }

    private function grant(User $teacher, Organization $organization): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $admin, ['higher_education'], 90, 'Piloto fictício');
        app(Entitlements::class)->flush();
    }

    private function accept(array $overrides = [])
    {
        return $this->post('/superior/condicoes', ['version' => config('higher_education_conditions.synthetic.version'), 'accept' => true, ...$overrides]);
    }

    private function years(): int
    {
        return AcademicYear::query()->withoutGlobalScopes()->count();
    }

    private function acceptances(): int
    {
        return HigherEducationConditionAcceptance::query()->withoutGlobalScopes()->count();
    }

    private function enableRealData(): void
    {
        $texts = new class extends HigherEducationLegalTexts
        {
            public function privacySection(): array
            {
                return ['Parágrafo fictício de ensaio.'];
            }
        };
        $this->app->instance(HigherEducationLegalTexts::class, $texts);
        config(['lapis.legal.higher_education_effective_from' => now()->subDay()->toDateString(), 'lapis.higher_education.real_data_enabled' => true]);
    }

    public function test_an_administrative_grant_reads_but_does_not_write_until_the_conditions_are_accepted(): void
    {
        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.conditionsPending', true)
            ->where('higherExperiment.syntheticDataOnly', true));

        $this->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        $this->postJson('/superior/anos', self::YEAR)->assertForbidden();
        $this->assertSame(0, $this->years());

        $this->get('/superior/condicoes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/HigherEducationConditions')
            ->where('conditions.mode', 'synthetic')
            ->where('conditions.declaration', null));
        $this->accept(['accept' => false])->assertSessionHasErrors('accept');
        $this->accept(['version' => 'outra'])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->acceptances());

        $this->accept()->assertRedirect(route('higher-education.index'));

        $row = DB::table('higher_education_condition_acceptances')->sole();
        $this->assertSame([$this->organization->id, $this->teacher->id, 'synthetic', config('higher_education_conditions.synthetic.version')], [(int) $row->organization_id, (int) $row->user_id, $row->mode, $row->version]);
        $this->assertFalse((bool) $row->declared_legitimacy);
        $this->assertNotNull($row->accepted_at);
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'higher_education.conditions_accepted')->sole();
        $this->assertSame($this->teacher->id, $event->causer_id);
        $this->assertSame($row->version, $event->properties['conditions_version']);
        $this->assertSame('synthetic', $event->properties['conditions_mode']);

        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->years());
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page->where('higherExperiment.conditionsPending', false));
        $this->get('/superior/condicoes')->assertRedirect(route('higher-education.index'));
    }

    public function test_a_new_version_asks_again_and_leaves_reading_export_and_data_as_they_were(): void
    {
        $this->accept();
        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
        $year = AcademicYear::query()->withoutGlobalScopes()->sole();

        config(['higher_education_conditions.synthetic.version' => 'ficticios-seguinte']);

        $this->put("/superior/anos/{$year->ulid}", [...self::YEAR, 'label' => 'Outro'])->assertRedirect(route('higher-education.conditions'));
        $this->assertSame('2026/2027 Fictício', $year->refresh()->label);
        $this->get('/superior')->assertOk();
        $this->get("/superior/anos/{$year->ulid}/exportar")->assertStatus(200);

        $this->accept()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->acceptances());
        $this->assertSame(1, $this->years());
    }

    public function test_nobody_accepts_under_technical_access(): void
    {
        $this->withSession(['impersonator_id' => User::factory()->create()->id]);

        $this->accept()->assertForbidden();
        $this->assertSame(0, $this->acceptances());
    }

    public function test_an_institution_and_a_module_override_ask_each_person_too(): void
    {
        $this->accept();
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague->id, ['joined_at' => now()]);
        $this->organization->forceFill(['type' => OrganizationType::Institutional])->save();

        $this->actAs($colleague, $this->organization)->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        $this->assertSame(0, $this->years());

        [$other, $overridden] = $this->personalAccount('Docente Fictícia Exceção');
        (new OrganizationModuleOverride)->forceFill([
            'organization_id' => $overridden->getKey(),
            'module_id' => Module::query()->where('key', 'higher_education')->firstOrFail()->getKey(),
            'enabled' => true,
        ])->save();
        app(Entitlements::class)->flush();

        $this->actAs($other, $overridden)->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        $this->assertSame(0, $this->years());
    }

    public function test_one_organization_acceptance_never_counts_in_another(): void
    {
        [$other, $otherOrganization] = $this->personalAccount('Outra Docente Fictícia');
        $this->grant($other, $otherOrganization);
        $this->actAs($this->teacher, $this->organization);
        $this->accept();
        // A mesma pessoa, noutra organização.
        $otherOrganization->members()->attach($this->teacher->id, ['joined_at' => now()]);

        foreach ([$other, $this->teacher] as $person) {
            $this->actAs($person, $otherOrganization)->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        }
        $this->assertSame(0, $this->years());
    }

    public function test_real_data_stays_out_of_reach_without_the_key_or_the_texts(): void
    {
        $this->enableRealData();
        config(['lapis.higher_education.real_data_enabled' => false]);
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'synthetic'));

        // Chave ligada mas textos ainda não em vigor (data futura, ou data sem textos).
        config(['lapis.higher_education.real_data_enabled' => true, 'lapis.legal.higher_education_effective_from' => now()->addDays(3)->toDateString()]);
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'synthetic'));
        $this->app->instance(HigherEducationLegalTexts::class, new HigherEducationLegalTexts);
        config(['lapis.legal.higher_education_effective_from' => now()->subDay()->toDateString()]);
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'synthetic'));

        $this->accept(['version' => config('higher_education_conditions.real_data.version'), 'declare' => true])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->acceptances());
    }

    public function test_real_data_needs_its_own_acceptance_with_the_declaration(): void
    {
        $this->accept();
        $this->enableRealData();
        $version = config('higher_education_conditions.real_data.version');

        $this->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('conditions.mode', 'real_data')
            ->where('conditions.declaration', config('higher_education_conditions.real_data.declaration')));
        $this->accept(['version' => $version])->assertSessionHasErrors('declare');
        $this->accept(['version' => $version, 'declare' => true])->assertSessionHasNoErrors();

        $row = DB::table('higher_education_condition_acceptances')->where('mode', 'real_data')->sole();
        $this->assertTrue((bool) $row->declared_legitimacy);
        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.syntheticDataOnly', false)
            ->where('higherExperiment.experimentalUntil', now()->addDays(90)->setTimezone('Europe/Lisbon')->format('d/m/Y')));
    }

    public function test_the_end_of_an_administrative_grant_is_announced_in_its_last_days(): void
    {
        $this->travel(70)->days();
        app(Entitlements::class)->flush();

        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.endsOn', now()->addDays(20)->setTimezone('Europe/Lisbon')->format('d/m/Y')));
    }

    public function test_the_acceptance_record_only_grows_and_blocks_a_destructive_rollback(): void
    {
        $this->accept();
        $migration = require database_path('migrations/2027_03_14_000500_create_higher_education_condition_acceptances_table.php');

        try {
            $migration->down();
            $this->fail('A reversão apagava registos.');
        } catch (\RuntimeException) {
            $this->assertSame(1, $this->acceptances());
        }

        $this->expectException(LogicException::class);
        HigherEducationConditionAcceptance::query()->withoutGlobalScopes()->sole()->delete();
    }
}

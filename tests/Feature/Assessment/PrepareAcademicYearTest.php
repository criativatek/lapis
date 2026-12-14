<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\ProfileVersionStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\TestCase;

/**
 * «Preparar o ano letivo» (9.4): reutilizar, de uma só vez e de forma opcional,
 * perfis de outros anos no ano de destino, pelo mecanismo da reutilização de um
 * perfil. Nunca copia turmas, alunos, classificações, pontuações, registos,
 * medidas nem intervenções.
 */
class PrepareAcademicYearTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase;

    private User $teacher;

    private AcademicYear $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // O relógio ANTES de qualquer dado.
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        $this->target = $this->inTenant(fn (): AcademicYear => AcademicYear::factory()
            ->recycle($this->teacher->personalOrganization())
            ->create(['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-08-31']));
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function source(): AssessmentProfile
    {
        return $this->inTenant(fn (): AssessmentProfile => AssessmentProfile::where('name', 'Português – 7.º Ano')->firstOrFail());
    }

    private function asTeacher(): static
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return collect([
            'classes', 'students', 'enrollments', 'student_item_scores', 'classifications', 'instruments',
            'assessment_moments', 'class_profile_migrations', 'interventions', 'student_records',
        ])->filter(fn (string $table): bool => DB::getSchemaBuilder()->hasTable($table))
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
            ->all();
    }

    #[Test]
    public function the_page_lists_available_profiles_of_other_years_grouped_by_year_and_says_what_is_not_carried_over(): void
    {
        $source = $this->source();

        $this->asTeacher()->get("/academic-years/{$this->target->ulid}/prepare")->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->component('academic-years/Prepare')
                ->where('targetYear.label', '2027/2028')
                ->where('groups.0.year.label', '2026/2027')
                ->where('groups.0.profiles.0.ulid', $source->ulid)
                ->where('groups.0.profiles.0.exists', false),
        );
    }

    #[Test]
    public function reusing_creates_an_independent_draft_copy_and_audits_it_without_copying_anything_else(): void
    {
        $source = $this->source();
        $countsBefore = $this->counts();
        $this->assertGreaterThan(0, $countsBefore['students']);

        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$source->ulid]])
            ->assertRedirect('/assessment-profiles')
            ->assertSessionHasNoErrors();

        $copy = $this->inTenant(fn (): AssessmentProfile => AssessmentProfile::where('academic_year_id', $this->target->id)->firstOrFail());
        $copyVersion = $this->inTenant(fn () => $copy->versions()->with('domains.domain')->firstOrFail());
        $sourceVersion = $this->inTenant(fn () => $source->currentVersion()->with('domains.domain')->firstOrFail());

        $this->assertSame($source->name, $copy->name);
        $this->assertSame(ProfileVersionStatus::Draft, $copyVersion->status);
        $this->assertNull($copy->current_version_id);
        $this->assertSame($sourceVersion->scale_id, $copyVersion->scale_id);
        $this->assertSame(
            $sourceVersion->domains->map(fn ($row): array => [$row->domain->name, (string) $row->weight_percent])->all(),
            $copyVersion->domains->map(fn ($row): array => [$row->domain->name, (string) $row->weight_percent])->all(),
        );

        // Nada mais foi copiado: nem turmas, nem alunos, nem classificações, nem pontuações.
        $this->assertSame($countsBefore, $this->counts());
        $this->assertSame(0, $this->inTenant(fn () => SchoolClass::where('academic_year_id', $this->target->id)->count()));

        // A origem ficou como estava.
        $this->assertNotNull($this->source()->current_version_id);

        $event = $this->auditEvent('configuration_package.reused');
        $this->assertSame($this->teacher->id, $event->causer_id);
        $this->assertSame('2027/2028', $event->properties['target_academic_year']);
    }

    #[Test]
    public function a_profile_that_already_exists_in_the_target_year_is_shown_as_such_and_cannot_be_chosen_again(): void
    {
        $source = $this->source();
        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$source->ulid]]);

        $this->asTeacher()->get("/academic-years/{$this->target->ulid}/prepare")->assertInertia(
            fn (Assert $page) => $page->where('groups.0.profiles.0.exists', true),
        );

        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$source->ulid]])
            ->assertSessionHasErrors('profiles');

        $this->assertSame(1, $this->inTenant(fn () => AssessmentProfile::where('academic_year_id', $this->target->id)->count()));
    }

    #[Test]
    public function the_choice_is_atomic_and_needs_at_least_one_profile(): void
    {
        $source = $this->source();

        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => []])->assertSessionHasErrors('profiles');
        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare")->assertSessionHasErrors('profiles');

        // Uma escolha com um perfil inexistente não cria nenhum dos outros.
        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$source->ulid, '01HZZZZZZZZZZZZZZZZZZZZZZZ']])
            ->assertNotFound();

        $this->assertSame(0, $this->inTenant(fn () => AssessmentProfile::where('academic_year_id', $this->target->id)->count()));
    }

    #[Test]
    public function archived_profiles_and_profiles_without_an_available_version_are_not_offered_nor_accepted(): void
    {
        $source = $this->source();
        $this->asTeacher()->post("/assessment-profiles/{$source->ulid}/archive");

        $this->asTeacher()->get("/academic-years/{$this->target->ulid}/prepare")->assertInertia(
            fn (Assert $page) => $page->where('groups', []),
        );
        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$source->ulid]])->assertNotFound();

        $this->asTeacher()->post("/assessment-profiles/{$source->ulid}/restore");
        $this->asTeacher()->post("/assessment-profiles/{$source->ulid}/versions/archive");

        $this->asTeacher()->get("/academic-years/{$this->target->ulid}/prepare")->assertInertia(
            fn (Assert $page) => $page->where('groups', []),
        );
        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$source->ulid]])->assertNotFound();

        $this->assertSame(0, $this->inTenant(fn () => AssessmentProfile::where('academic_year_id', $this->target->id)->count()));
    }

    #[Test]
    public function a_profile_of_the_target_year_itself_is_not_a_source(): void
    {
        $source = $this->source();
        $sourceYear = $this->inTenant(fn () => $source->academicYear);

        $this->asTeacher()->post("/academic-years/{$sourceYear->ulid}/prepare", ['profiles' => [$source->ulid]])->assertNotFound();
    }

    #[Test]
    public function members_who_do_not_own_the_organization_are_refused(): void
    {
        $source = $this->source();
        $colleague = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($colleague, ['joined_at' => now()]);

        // A página mostra-se pelo que a pessoa pode fazer: sem a gestão dos perfis, o bloco dos
        // perfis não existe (os outros blocos, se os tiver, sim), e pedir perfis é recusado.
        $this->actingAs($colleague)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->get("/academic-years/{$this->target->ulid}/prepare")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.profiles', false)->where('groups', []));
        $this->actingAs($colleague)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$source->ulid]])->assertForbidden();

        $this->assertSame(0, $this->inTenant(fn () => AssessmentProfile::where('academic_year_id', $this->target->id)->count()));
    }

    #[Test]
    public function another_organizations_years_and_profiles_are_not_found(): void
    {
        $source = $this->source();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get("/academic-years/{$this->target->ulid}/prepare")->assertNotFound();
        $this->actingAs($stranger)->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$source->ulid]])->assertNotFound();

        // E um perfil de outra organização não se reutiliza no ano da minha.
        $strangerYear = app(CurrentOrganization::class)->runFor(
            $stranger->personalOrganization(),
            fn (): AcademicYear => AcademicYear::factory()->recycle($stranger->personalOrganization())->create(['label' => '2030/2031', 'starts_on' => '2030-09-01', 'ends_on' => '2031-08-31']),
        );
        $this->actingAs($stranger)->post("/academic-years/{$strangerYear->ulid}/prepare", ['profiles' => [$source->ulid]])->assertNotFound();

        $this->assertSame(0, $this->inTenant(fn () => AssessmentProfile::where('academic_year_id', $this->target->id)->count()));
    }

    #[Test]
    public function the_profiles_list_offers_the_preparation_when_the_latest_year_has_none(): void
    {
        $this->asTeacher()->get('/assessment-profiles')->assertInertia(
            fn (Assert $page) => $page->where('prepareYear.ulid', $this->target->ulid)->where('prepareYear.label', '2027/2028'),
        );

        $this->asTeacher()->post("/academic-years/{$this->target->ulid}/prepare", ['profiles' => [$this->source()->ulid]]);

        $this->asTeacher()->get('/assessment-profiles')->assertInertia(
            fn (Assert $page) => $page->where('prepareYear', null),
        );
    }

    #[Test]
    public function the_profiles_list_does_not_offer_the_preparation_to_members_who_cannot_create_profiles(): void
    {
        $colleague = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($colleague, ['joined_at' => now()]);

        $this->actingAs($colleague)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->get('/assessment-profiles')->assertInertia(fn (Assert $page) => $page->where('prepareYear', null));
    }
}

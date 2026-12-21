<?php

namespace Tests\Feature\Lessons;

use App\Models\AcademicYear;
use App\Models\ClassStatus;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «Horário do Professor» (timetable.index) — the teacher's whole week read in
 * one place, plus the two existing, unmodified ways of filling it in.
 *
 * THE PAGE IS A READING AND NOTHING ELSE. The hardest assertion here is the
 * one that nothing appears in the database when it is opened: unlike the
 * weekly «Aulas e Sumários» view, which deliberately materializes the
 * occurrences of the week it shows, a horário is the RULE and not its
 * occurrences, so opening it must create no Lesson and no RecurringLessonSlot.
 *
 * Every assertion about «whose turmas» is really an assertion about
 * SchoolClass::scopeTaughtBy — the same scoping classes.index and
 * classes.schedule-setup have always used, called here rather than reproduced.
 */
class TeacherTimetableTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private AcademicYear $academicYear;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->subscribeToPro($this->organization);

        $this->academicYear = $this->inTenant(
            fn (): AcademicYear => AcademicYear::factory()->recycle($this->organization)->create(),
        );
    }

    #[Test]
    public function an_authorized_teacher_reaches_the_page(): void
    {
        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('timetable/Index'));
    }

    #[Test]
    public function a_teacher_without_the_lessons_module_cannot_reach_it(): void
    {
        $base = User::factory()->create();
        $baseOrganization = $base->personalOrganization();

        $this->actingAs($base)
            ->withSession(['organization_id' => $baseOrganization->id])
            ->get('/timetable')
            ->assertForbidden();
    }

    #[Test]
    public function a_guest_is_sent_to_log_in(): void
    {
        $this->get('/timetable')->assertRedirect('/login');
    }

    #[Test]
    public function the_week_shows_every_slot_of_every_turma_ordered_by_day_then_time(): void
    {
        $mathematics = $this->schoolClassFor($this->teacher, '7.º C');
        $physics = $this->schoolClassFor($this->teacher, '8.º A');

        // Created out of order on purpose: the page's ordering must come from
        // the query, never from the order rows happened to be written in.
        $this->slot($physics, 3, '11:00', '11:50');
        $this->slot($mathematics, 1, '10:30', '11:20');
        $this->slot($mathematics, 1, '08:30', '09:20');

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('timetable/Index')
                ->has('slots', 3)
                ->where('slots.0.day_of_week', 1)
                ->where('slots.0.starts_at', '08:30')
                ->where('slots.0.ends_at', '09:20')
                ->where('slots.0.school_class.label', '7.º C')
                ->where('slots.0.subject', 'Matemática')
                ->where('slots.1.day_of_week', 1)
                ->where('slots.1.starts_at', '10:30')
                ->where('slots.2.day_of_week', 3)
                ->where('slots.2.starts_at', '11:00')
                ->where('slots.2.school_class.label', '8.º A')
                ->etc());
    }

    /**
     * The column is a `time`, so Eloquent hands back «08:30:00». The turma's
     * own editor already trims it to «08:30» (ClassController::show) and this
     * page reads the same slots, so it must not read them differently.
     */
    #[Test]
    public function the_times_lose_the_seconds_the_time_column_carries(): void
    {
        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');
        $this->slot($schoolClass, 2, '09:05', '09:55');

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('slots.0.starts_at', '09:05')
                ->where('slots.0.ends_at', '09:55')
                ->etc());
    }

    #[Test]
    public function the_optional_validity_window_travels_with_the_slot(): void
    {
        // Dentro da vigência: o horário mostra os tempos em vigor hoje, e a data real da suite não
        // pode decidir o resultado (bomba de relógio a 2026-12-19).
        $this->travelTo('2026-10-15 10:00:00');

        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');
        $this->slot($schoolClass, 4, '14:00', '14:50', [
            'starts_on' => '2026-09-14',
            'ends_on' => '2026-12-18',
        ]);

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('slots.0.starts_on', '2026-09-14')
                ->where('slots.0.ends_on', '2026-12-18')
                ->etc());
    }

    #[Test]
    public function another_organizations_slots_never_appear(): void
    {
        $own = $this->schoolClassFor($this->teacher, 'Minha turma');
        $this->slot($own, 1, '08:30', '09:20');

        $stranger = User::factory()->create();
        $strangerOrganization = $stranger->personalOrganization();
        $this->subscribeToPro($strangerOrganization);
        $strangerClass = $this->schoolClassFor($stranger, 'Turma de outra organização', $strangerOrganization);
        $this->slot($strangerClass, 2, '10:00', '10:50', [], $strangerOrganization);

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.school_class.label', 'Minha turma')
                ->has('classes', 1)
                ->where('classes.0.ulid', $own->ulid)
                ->etc());
    }

    #[Test]
    public function a_colleagues_slots_in_the_same_organization_never_appear(): void
    {
        $own = $this->schoolClassFor($this->teacher, 'Minha turma');
        $this->slot($own, 1, '08:30', '09:20');

        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);
        $colleagueClass = $this->schoolClassFor($colleague, 'Turma do colega');
        $this->slot($colleagueClass, 5, '15:00', '15:50');

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.school_class.label', 'Minha turma')
                ->has('classes', 1)
                ->where('classes.0.ulid', $own->ulid)
                ->etc());
    }

    #[Test]
    public function a_teacher_with_no_slots_at_all_gets_an_empty_reading_not_a_broken_page(): void
    {
        $this->schoolClassFor($this->teacher, '7.º C');

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('timetable/Index')
                ->where('slots', [])
                // The manual path is still offered: having no horário yet is
                // precisely when a teacher needs the two ways of making one.
                ->has('classes', 1));
    }

    #[Test]
    public function a_brand_new_teacher_with_neither_turmas_nor_slots_still_gets_the_page(): void
    {
        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('timetable/Index')
                ->where('slots', [])
                ->where('classes', []));
    }

    /**
     * THE HARD REQUIREMENT: reading a horário writes nothing. Counted before
     * and after, over both tables, because the failure this guards against —
     * a read that quietly materializes aulas — is exactly what the weekly
     * view deliberately does and this page deliberately does not.
     */
    #[Test]
    public function opening_the_page_creates_no_slot_and_no_lesson(): void
    {
        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');
        $this->slot($schoolClass, 1, '08:30', '09:20');

        $this->assertDatabaseCount('recurring_lesson_slots', 1);
        $this->assertDatabaseCount('lessons', 0);

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable')
            ->assertOk();

        $this->assertDatabaseCount('recurring_lesson_slots', 1);
        $this->assertDatabaseCount('lessons', 0);
    }

    /**
     * A support session may LOOK at the week it is being asked about, because
     * looking changes nothing — and the assertion that follows the request is
     * the proof of it, not the absence of a refusal.
     */
    #[Test]
    public function reading_the_page_during_impersonation_writes_nothing_either(): void
    {
        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');
        $this->slot($schoolClass, 1, '08:30', '09:20');

        $this->actingAs($this->teacher)
            ->withSession([...$this->tenantSession(), 'impersonator_id' => 999])
            ->get('/timetable')
            ->assertOk();

        $this->assertDatabaseCount('recurring_lesson_slots', 1);
        $this->assertDatabaseCount('lessons', 0);
    }

    /**
     * The "Importar PDF" entry point points at the real, existing, unmodified
     * import route — its internals are covered by TimetableImportTest and are
     * not re-tested here.
     */
    #[Test]
    public function the_import_entry_point_is_the_real_unmodified_import_route(): void
    {
        $this->assertTrue(Route::has('timetable-imports.create'));
        $this->assertSame('/timetable-imports/create', route('timetable-imports.create', [], false));

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable-imports/create')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('timetable-imports/Create'));
    }

    /**
     * The manual entry point is scoped by SchoolClass::scopeTaughtBy, like
     * classes.schedule-setup — whose turmas. It no longer has to EQUAL the
     * week's turmas: the week is a temporal projection, this list is the
     * current operational configuration (see the archived case below).
     */
    #[Test]
    public function the_manual_entry_point_offers_only_the_teachers_own_turmas(): void
    {
        $this->schoolClassFor($this->teacher, '8.º A');
        $this->schoolClassFor($this->teacher, '7.º C');

        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);
        $this->schoolClassFor($colleague, 'Turma do colega');

        $this->assertSame(['7.º C', '8.º A'], $this->manualLabels());
    }

    #[Test]
    public function the_manual_list_is_current_configuration_and_never_offers_an_archived_turma(): void
    {
        $this->freezeOnWednesday();
        $this->schoolClassFor($this->teacher, '7.º C');
        $support = $this->schoolClassFor($this->teacher, 'Apoio 8.º F');
        $this->inTenant(fn () => $support->forceFill(['is_support_class' => true])->save());

        $archived = $this->schoolClassFor($this->teacher, '9.º B');
        $archivedSlot = $this->slot($archived, 1, '08:30', '09:20');
        $this->archive($archived, '2026-10-01 18:00:00');

        $this->assertSame(['7.º C', 'Apoio 8.º F'], $this->manualLabels());

        // O histórico não é escondido: na semana em que ainda vivia, o bloco
        // aparece — mas nem aí a turma volta a ser configurável.
        $historical = $this->timetable('2026-09-28')->viewData('page')['props'];
        $this->assertSame([$archivedSlot->ulid], array_column($historical['slots'], 'ulid'));
        $this->assertSame(['7.º C', 'Apoio 8.º F'], array_column($historical['classes'], 'label'));
    }

    #[Test]
    public function the_production_label_leaves_both_the_current_week_and_the_manual_list_once_archived(): void
    {
        $this->freezeOnWednesday();
        $archived = $this->schoolClassFor($this->teacher, 'AE 8.º F Experiência para arquivo');
        $this->slot($archived, 5, '12:20', '13:10');
        $this->archive($archived, '2026-09-14 10:00:00');

        $props = $this->timetable()->viewData('page')['props'];
        $this->assertSame([], $props['slots']);
        $this->assertSame([], $props['classes']);

        // Desarquivada (mesmo rótulo, mesma turma), volta a ser configurável:
        // decide o dado `archived_at`, não o rótulo.
        $this->inTenant(fn () => $archived->forceFill(['status' => ClassStatus::Active, 'archived_at' => null])->save());
        $this->assertSame(['AE 8.º F Experiência para arquivo'], $this->manualLabels());
    }

    #[Test]
    public function validity_boundaries_are_inclusive_and_archiving_hides_that_same_day(): void
    {
        $this->freezeOnWednesday();
        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');
        // Quarta 2026-10-14 é a ocorrência de day_of_week 3 nesta semana.
        $startsThatDay = $this->slot($schoolClass, 3, '08:30', '09:20', ['starts_on' => '2026-10-14']);
        $endsThatDay = $this->slot($schoolClass, 3, '09:30', '10:20', ['ends_on' => '2026-10-14']);
        $this->slot($schoolClass, 3, '10:30', '11:20', ['ends_on' => '2026-10-13']);

        $this->assertSame(
            [$startsThatDay->ulid, $endsThatDay->ulid],
            array_column($this->timetable()->viewData('page')['props']['slots'], 'ulid'),
        );

        // Dia seguinte a ends_on (quarta 21/10 > 14/10): já não aparece.
        $this->assertSame(
            [$startsThatDay->ulid],
            array_column($this->timetable('2026-10-21')->viewData('page')['props']['slots'], 'ulid'),
        );

        // Arquivada na terça 06/10 às 00:30 locais: a ocorrência de terça já
        // não aparece; a de segunda (véspera) aparece.
        $archived = $this->schoolClassFor($this->teacher, '9.º B');
        $monday = $this->slot($archived, 1, '08:30', '09:20');
        $this->slot($archived, 2, '08:30', '09:20');
        $this->archive($archived, '2026-10-06 00:30:00');

        $ninthB = array_filter(
            $this->timetable('2026-10-05')->viewData('page')['props']['slots'],
            fn (array $slot): bool => $slot['school_class']['label'] === '9.º B',
        );
        $this->assertSame([$monday->ulid], array_values(array_column($ninthB, 'ulid')));
    }

    /**
     * @return list<string>
     */
    private function manualLabels(): array
    {
        return array_column($this->timetable()->viewData('page')['props']['classes'], 'label');
    }

    /**
     * The turma's own contextual shortcut is untouched by this phase: the
     * picker still answers at its own address and still renders its own page.
     */
    #[Test]
    public function the_existing_schedule_setup_picker_is_still_reachable_and_unchanged(): void
    {
        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/classes/schedule-setup')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('classes/ScheduleSetup'));
    }

    /**
     * A linha fechada por uma revisão (ReviseRecurringLessonSlot) fica na
     * tabela — os Lesson já materializados a partir dela continuam a
     * apontar para a sua FK — mas deixa de aparecer aqui: sem este filtro, o
     * horário voltaria a mostrar a versão antiga a par da que a substituiu.
     */
    #[Test]
    public function a_closed_slot_from_an_earlier_revision_never_appears_while_its_replacement_does(): void
    {
        $this->freezeOnWednesday();
        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');

        $previous = $this->slot($schoolClass, 1, '08:30', '09:20', [
            'starts_on' => null,
            'ends_on' => '2026-10-11',
        ]);
        $replacement = $this->slot($schoolClass, 1, '09:30', '10:20', [
            'starts_on' => '2026-10-12',
            'ends_on' => null,
        ]);

        $this->timetable()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.ulid', $replacement->ulid)
                ->where('slots.0.occurs_on', '2026-10-12')
                ->where('slots.0.already_in_vigor', true)
                ->where('slots.0.requires_versioning', false)
                ->etc());

        // A semana anterior à revisão mostra a versão que vigorava então.
        $this->timetable('2026-10-05')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.ulid', $previous->ulid)
                ->etc());
    }

    #[Test]
    public function a_not_yet_started_slot_only_appears_from_the_week_it_enters_into_force(): void
    {
        $this->freezeOnWednesday();
        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');
        $future = $this->slot($schoolClass, 2, '10:00', '10:50', ['starts_on' => '2026-11-10']);

        $this->timetable()->assertInertia(fn (AssertableInertia $page) => $page->has('slots', 0)->etc());
        $this->timetable('2026-11-03')->assertInertia(fn (AssertableInertia $page) => $page->has('slots', 0)->etc());

        $this->timetable('2026-11-12')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.ulid', $future->ulid)
                ->where('slots.0.occurs_on', '2026-11-10')
                ->where('slots.0.already_in_vigor', false)
                ->etc());
    }

    #[Test]
    public function an_expired_slot_disappears_after_its_end_but_stays_in_the_weeks_it_covered(): void
    {
        $this->freezeOnWednesday();
        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');
        $expired = $this->slot($schoolClass, 3, '11:00', '11:50', ['ends_on' => '2026-10-01']);

        $this->timetable()->assertInertia(fn (AssertableInertia $page) => $page->has('slots', 0)->etc());

        $this->timetable('2026-09-28')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.ulid', $expired->ulid)
                ->etc());
    }

    #[Test]
    public function an_archived_turma_leaves_the_current_week_but_not_the_weeks_before_it_was_archived(): void
    {
        $this->freezeOnWednesday();
        $archived = $this->schoolClassFor($this->teacher, '9.º B');
        $monday = $this->slot($archived, 1, '08:30', '09:20');
        $this->slot($archived, 5, '12:20', '13:10');
        $this->archive($archived, '2026-10-01 18:00:00');

        $this->timetable()->assertInertia(fn (AssertableInertia $page) => $page->has('slots', 0)->etc());

        // Semana de 28/09: a segunda (28/09) ainda era antes do arquivamento;
        // a sexta (02/10) já não.
        $this->timetable('2026-09-28')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.ulid', $monday->ulid)
                ->etc());
    }

    /**
     * O caso visto em produção: «AE 8.º F Experiência para arquivo», sexta
     * 12:20–13:10, um bloco sem vigência numa turma arquivada. O que o esconde
     * é o arquivamento — nunca o rótulo nem a cor —, e uma turma com o mesmo
     * rótulo mas viva continua a aparecer.
     */
    #[Test]
    public function the_production_case_is_decided_by_the_data_and_not_by_the_label(): void
    {
        $this->freezeOnWednesday();
        $archived = $this->schoolClassFor($this->teacher, 'AE 8.º F Experiência para arquivo');
        $this->slot($archived, 5, '12:20', '13:10');
        $this->archive($archived, '2026-09-14 10:00:00');

        $alive = $this->schoolClassFor($this->teacher, 'AE 8.º F Experiência para arquivo (ativa)');
        $aliveSlot = $this->slot($alive, 5, '12:20', '13:10');

        $this->timetable()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.ulid', $aliveSlot->ulid)
                ->etc());
    }

    #[Test]
    public function a_valid_support_class_appears_like_any_other_turma(): void
    {
        $this->freezeOnWednesday();
        $support = $this->schoolClassFor($this->teacher, 'Apoio 8.º F');
        $this->inTenant(fn () => $support->forceFill(['is_support_class' => true])->save());
        $slot = $this->slot($support, 4, '14:00', '14:50', ['starts_on' => '2026-09-14']);

        $this->timetable()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('slots', 1)
                ->where('slots.0.ulid', $slot->ulid)
                ->etc());
    }

    #[Test]
    public function the_consulted_week_is_normalized_to_monday_and_says_whether_it_is_the_current_one(): void
    {
        $this->freezeOnWednesday();

        $this->timetable()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('week.start', '2026-10-12')
                ->where('week.end', '2026-10-18')
                ->where('week.is_current', true)
                ->where('today', '2026-10-14')
                ->etc());

        $this->timetable('2026-10-23')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('week.start', '2026-10-19')
                ->where('week.is_current', false)
                ->etc());

        $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get('/timetable?week=ontem')
            ->assertSessionHasErrors('week');
    }

    #[Test]
    public function consulting_a_week_creates_nothing_and_changes_no_turma(): void
    {
        $this->freezeOnWednesday();
        $schoolClass = $this->schoolClassFor($this->teacher, '7.º C');
        $this->slot($schoolClass, 1, '08:30', '09:20');
        $this->archive($schoolClass, '2026-10-01 18:00:00');

        $this->timetable('2026-09-28')->assertOk();

        $this->assertSame(1, RecurringLessonSlot::withoutGlobalScopes()->count());
        $this->assertDatabaseCount('lessons', 0);
        $this->assertNotNull(SchoolClass::withoutGlobalScopes()->find($schoolClass->id)?->archived_at);
    }

    // --------------------------------------------------------------- helpers

    /** Quarta-feira, 14/10/2026 — a meio de uma semana, para as regras por dia terem com que se medir. */
    private function freezeOnWednesday(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'Europe/Lisbon'));
    }

    private function timetable(?string $week = null): TestResponse
    {
        return $this->actingAs($this->teacher)
            ->withSession($this->tenantSession())
            ->get($week === null ? '/timetable' : '/timetable?week='.$week)
            ->assertOk();
    }

    private function archive(SchoolClass $schoolClass, string $archivedAt): void
    {
        $this->inTenant(fn () => $schoolClass->forceFill([
            'status' => ClassStatus::Archived,
            'archived_at' => CarbonImmutable::parse($archivedAt, 'Europe/Lisbon'),
        ])->save());
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantSession(): array
    {
        return [
            'organization_id' => $this->organization->id,
            'academic_year_id' => $this->academicYear->id,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function slot(
        SchoolClass $schoolClass,
        int $dayOfWeek,
        string $startsAt,
        string $endsAt,
        array $attributes = [],
        ?Organization $organization = null,
    ): RecurringLessonSlot {
        $organization ??= $this->organization;

        return app(CurrentOrganization::class)->runFor(
            $organization,
            fn (): RecurringLessonSlot => RecurringLessonSlot::create([
                'class_id' => $schoolClass->id,
                'day_of_week' => $dayOfWeek,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                ...$attributes,
            ]),
        );
    }

    private function schoolClassFor(User $teacher, string $label, ?Organization $organization = null): SchoolClass
    {
        $organization ??= $this->organization;

        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher, $label): SchoolClass {
            $academicYear = $organization->is($this->organization)
                ? $this->academicYear
                : AcademicYear::factory()->recycle($organization)->create();

            $subject = Subject::query()->firstOrCreate(['code' => 'MAT'], ['name' => 'Matemática']);

            $schoolClass = SchoolClass::factory()
                ->recycle($organization)
                ->create([
                    'label' => $label,
                    'academic_year_id' => $academicYear->getKey(),
                    'subject_id' => $subject->getKey(),
                ]);
            $schoolClass->teachers()->attach($teacher, ['role' => 'owner']);

            return $schoolClass;
        });
    }

    private function subscribeToPro(Organization $organization): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::query()->where('key', 'pro')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }
}

<?php

namespace Tests\Feature\Timetable;

use App\Models\AcademicYear;
use App\Models\Organization;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Services\Timetable\DefaultValidity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * O horário interativo (0.276.0): a vigência por omissão, copiar/colar, duplicar (o formulário
 * preenchido é do cliente), arrastar e «Mover…». A garantia central: mover uma atividade recorrente
 * nunca reescreve o que já aconteceu, e copiar nunca leva sessões, presenças nem observações.
 *
 * Hoje é quinta-feira, 15/10/2026 (`freezeToday`, ANTES de criar dados). As terças-feiras são 13/10
 * (passada), 20/10 e 27/10.
 */
class TimetableActivityPlacementTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->teacher, $this->organization] = $this->personalAccount('Professora do Horário');
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $this->year = $this->inTenant($this->organization, fn (): AcademicYear => $class->academicYear);
    }

    // ------------------------------------------------- 1. vigência por omissão

    #[Test]
    public function a_new_block_proposes_today_until_the_end_of_the_school_year_of_the_context(): void
    {
        $this->actAs($this->teacher, $this->organization)->get('/timetable')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('defaultValidity.starts_on', '2026-10-15')
                ->where('defaultValidity.ends_on', '2027-06-30')
                ->where('defaultValidity.label', '2026/2027'));

        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/horarios')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('defaultValidity.starts_on', '2026-10-15')
                ->where('defaultValidity.ends_on', '2027-06-30'));
    }

    #[Test]
    public function the_default_never_starts_before_today_and_a_year_not_yet_started_proposes_its_first_day(): void
    {
        $this->inTenant($this->organization, function (): void {
            $service = app(DefaultValidity::class);

            $next = new AcademicYear(['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-06-30']);
            $this->assertSame(['starts_on' => '2027-09-01', 'ends_on' => '2028-06-30', 'label' => '2027/2028'], $service->forYear($next));

            // Um ano já terminado propõe-o inteiro: não há «hoje» dentro dele.
            $past = new AcademicYear(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-06-30']);
            $this->assertSame('2025-09-01', $service->forYear($past)['starts_on']);

            $this->assertNull($service->forYear(null));
        });
    }

    #[Test]
    public function the_class_page_proposes_the_validity_of_the_year_of_that_class(): void
    {
        $class = $this->classOf();

        $this->actAs($this->teacher, $this->organization)->get("/classes/{$class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scheduleDefaultValidity.starts_on', '2026-10-15')
                ->where('scheduleDefaultValidity.ends_on', '2027-06-30'));
    }

    // ------------------------------------------------------ 2. copiar e colar

    #[Test]
    public function a_copy_takes_the_configuration_and_never_the_history(): void
    {
        $support = $this->support($this->teacher, $this->organization, ['location' => 'Sala 12', 'numbering_enabled' => true, 'numbering_start' => 3]);
        $joined = $this->enrolled($this->organization, $this->classOf(), 'Aluna Presente', number: 1);
        $left = $this->enrolled($this->organization, $this->classOf(), 'Aluno Que Saiu', number: 2);
        $this->join($this->organization, $support, $joined, '2026-09-14');
        $this->join($this->organization, $support, $left, '2026-09-14', '2026-10-01');

        $past = $this->recordedSession($support, '2026-10-13', 'Sumário de 13/10.');

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$support->ulid}/copiar", ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:50'])
            ->assertSessionHasNoErrors();

        $copy = $this->inTenant($this->organization, fn () => TimetableActivity::query()->whereKeyNot($support->id)->with('participants')->sole());

        $this->assertSame('Apoio Tutorial', $copy->title);
        $this->assertSame('student_support', $copy->kind->value);
        $this->assertSame('group_support', $copy->modality->value);
        $this->assertSame('Sala 12', $copy->location);
        $this->assertTrue($copy->numbering_enabled);
        $this->assertSame(3, $copy->numbering_start);
        $this->assertSame(4, $copy->day_of_week);
        $this->assertSame('11:00', substr((string) $copy->starts_at, 0, 5));
        $this->assertSame('11:50', substr((string) $copy->ends_at, 0, 5));
        // Nunca antes de hoje: as semanas passadas não são da cópia.
        $this->assertSame('2026-10-15', $copy->starts_on->toDateString());
        $this->assertNull($copy->ends_on);

        // Só quem ainda conta; e com a entrada nunca antes da cópia.
        $this->assertCount(1, $copy->participants);
        $this->assertSame($joined->id, $copy->participants->first()->student_id);
        $this->assertSame('2026-10-15', $copy->participants->first()->starts_on->toDateString());

        // A cópia nasce sem história; a origem fica como estava.
        $this->assertSame(0, $this->inTenant($this->organization, fn () => TimetableActivitySession::query()->where('timetable_activity_id', $copy->id)->count()));
        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivitySession::query()->count()));
        $this->assertSame('Sumário de 13/10.', $past->refresh()->summary);
        $this->assertSame(2, $support->refresh()->day_of_week);
        $this->assertSame(2, $this->inTenant($this->organization, fn () => TimetableActivityParticipant::query()->where('timetable_activity_id', $support->id)->count()));
    }

    #[Test]
    public function a_copy_made_from_the_timetable_routes_works_for_any_kind_of_activity(): void
    {
        $meeting = $this->support($this->teacher, $this->organization, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião de DT']);

        $this->actAs($this->teacher, $this->organization)
            ->post("/timetable-activities/{$meeting->ulid}/copy", ['day_of_week' => 5, 'starts_at' => '09:00', 'ends_at' => '09:50', 'effective_from' => '2026-10-26'])
            ->assertSessionHasNoErrors();

        $copy = $this->inTenant($this->organization, fn () => TimetableActivity::query()->whereKeyNot($meeting->id)->sole());
        $this->assertSame('meeting', $copy->kind->value);
        $this->assertSame('2026-10-26', $copy->starts_on->toDateString());
    }

    #[Test]
    public function participants_the_teacher_can_no_longer_support_are_left_out_and_the_copy_says_so(): void
    {
        $support = $this->support($this->teacher, $this->organization);
        $stranger = $this->unenrolled($this->organization, 'Sem Relação');
        $this->join($this->organization, $support, $stranger);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$support->ulid}/copiar", ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:50'])
            ->assertSessionHasNoErrors();

        $copy = $this->inTenant($this->organization, fn () => TimetableActivity::query()->whereKeyNot($support->id)->withCount('participants')->sole());
        $this->assertSame(0, $copy->participants_count);
        $this->assertStringContainsString('não podes apoiar', session('inertia.flash_data')['scheduleNotice']['message'] ?? '');
    }

    #[Test]
    public function copying_onto_another_activity_of_mine_is_refused_but_onto_a_lesson_only_warns(): void
    {
        $support = $this->support($this->teacher, $this->organization);
        $this->support($this->teacher, $this->organization, ['title' => 'Clube', 'day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:45', 'kind' => 'club', 'modality' => null]);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$support->ulid}/copiar", ['day_of_week' => 4, 'starts_at' => '11:30', 'ends_at' => '12:15'])
            ->assertSessionHasErrors('starts_at');
        $this->assertSame(2, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));

        // Uma aula legítima à mesma hora: guarda-se e avisa, como sempre.
        $class = $this->classOf();
        $this->inTenant($this->organization, fn () => RecurringLessonSlot::create(['class_id' => $class->id, 'day_of_week' => 5, 'starts_at' => '10:15', 'ends_at' => '11:00']));

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$support->ulid}/copiar", ['day_of_week' => 5, 'starts_at' => '10:00', 'ends_at' => '10:45'])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
        $this->assertStringContainsString('coincide com uma aula', session('inertia.flash_data')['scheduleNotice']['message'] ?? '');
    }

    #[Test]
    public function an_activity_that_already_ended_cannot_be_copied_and_the_date_cannot_be_in_the_past(): void
    {
        $ended = $this->support($this->teacher, $this->organization, ['ends_on' => '2026-10-10']);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$ended->ulid}/copiar", ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:50'])
            ->assertSessionHasErrors('effective_from');

        $open = $this->support($this->teacher, $this->organization, ['title' => 'Outro', 'day_of_week' => 3]);
        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$open->ulid}/copiar", ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:50', 'effective_from' => '2026-10-01'])
            ->assertSessionHasErrors('effective_from');
        $this->assertSame(2, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
    }

    // ------------------------------------------------- 3. mover e arrastar

    #[Test]
    public function moving_a_recurring_activity_keeps_the_past_where_it_happened(): void
    {
        $support = $this->support($this->teacher, $this->organization, ['numbering_enabled' => true]);
        $student = $this->enrolled($this->organization, $this->classOf(), 'Aluno Um', number: 1);
        $this->join($this->organization, $support, $student);
        $past = $this->recordedSession($support, '2026-10-13', 'Sumário de 13/10.', 1);
        $emptyFuture = $this->recordedSession($support, '2026-10-20', null);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$support->ulid}/mover", ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:45'])
            ->assertSessionHasNoErrors();

        $old = $support->fresh();
        $new = $this->inTenant($this->organization, fn () => TimetableActivity::query()->whereKeyNot($support->id)->with('participants')->sole());

        // A antiga fecha na véspera e fica onde estava; a sessão realizada continua ligada a ela.
        $this->assertSame(2, $old->day_of_week);
        $this->assertSame('10:00', substr((string) $old->starts_at, 0, 5));
        $this->assertSame('2026-10-14', $old->ends_on->toDateString());
        $this->assertSame($old->id, $past->refresh()->timetable_activity_id);
        $this->assertSame('2026-10-13', $past->occurs_on->toDateString());
        $this->assertSame('10:00', substr((string) $past->starts_at, 0, 5));
        $this->assertSame('Sumário de 13/10.', $past->summary);
        // As sessões VAZIAS do futuro da antiga saem (não há nada a perder).
        $this->assertNull($this->inTenant($this->organization, fn () => TimetableActivitySession::query()->find($emptyFuture->id)));

        // A nova nasce a partir de hoje, sem história, e continua a numeração.
        $this->assertSame(4, $new->day_of_week);
        $this->assertSame('11:00', substr((string) $new->starts_at, 0, 5));
        $this->assertSame('2026-10-15', $new->starts_on->toDateString());
        $this->assertNull($new->ends_on);
        $this->assertSame(0, $this->inTenant($this->organization, fn () => TimetableActivitySession::query()->where('timetable_activity_id', $new->id)->count()));
        $this->assertSame(2, $new->numbering_start);
        $this->assertCount(1, $new->participants);

        // O participante sai da antiga na véspera: a história de quem lá esteve fica na sessão.
        $this->assertSame('2026-10-14', $this->inTenant($this->organization, fn () => TimetableActivityParticipant::query()->where('timetable_activity_id', $old->id)->sole()->ends_on->toDateString()));

        // E o horário mostra cada semana como era: a passada na terça, a seguinte na quinta.
        $this->actAs($this->teacher, $this->organization)->get('/timetable?week=2026-10-05')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('activities', 1)
                ->where('activities.0.ulid', $old->ulid)
                ->where('activities.0.day_of_week', 2));
        $this->actAs($this->teacher, $this->organization)->get('/timetable?week=2026-10-19')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('activities', 1)
                ->where('activities.0.ulid', $new->ulid)
                ->where('activities.0.day_of_week', 4));
    }

    #[Test]
    public function the_new_position_starts_after_the_last_recorded_session_and_never_before_the_chosen_date(): void
    {
        $support = $this->support($this->teacher, $this->organization);
        $this->recordedSession($support, '2026-10-20', 'Já registada antes do tempo.');

        $this->actAs($this->teacher, $this->organization)
            ->post("/timetable-activities/{$support->ulid}/move", ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:45'])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-10-20', $support->fresh()->ends_on->toDateString());
        $this->assertSame('2026-10-21', $this->inTenant($this->organization, fn () => TimetableActivity::query()->whereKeyNot($support->id)->sole()->starts_on->toDateString()));

        $later = $this->support($this->teacher, $this->organization, ['title' => 'Outro', 'day_of_week' => 1]);
        $this->actAs($this->teacher, $this->organization)
            ->post("/timetable-activities/{$later->ulid}/move", ['day_of_week' => 3, 'starts_at' => '15:00', 'ends_at' => '15:45', 'effective_from' => '2026-10-26'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-10-25', $later->fresh()->ends_on->toDateString());

        $this->actAs($this->teacher, $this->organization)
            ->post("/timetable-activities/{$later->ulid}/move", ['day_of_week' => 5, 'starts_at' => '15:00', 'ends_at' => '15:45', 'effective_from' => '2026-10-01'])
            ->assertSessionHasErrors('effective_from');
    }

    #[Test]
    public function an_activity_that_has_not_started_yet_is_simply_moved_in_place(): void
    {
        $future = $this->support($this->teacher, $this->organization, ['starts_on' => '2026-11-02']);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$future->ulid}/mover", ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:45'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
        $this->assertSame(4, $future->fresh()->day_of_week);
        $this->assertSame('2026-11-02', $future->fresh()->starts_on->toDateString());
        $this->assertNull($future->fresh()->ends_on);
    }

    #[Test]
    public function moving_to_where_it_already_is_changes_nothing(): void
    {
        $support = $this->support($this->teacher, $this->organization);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$support->ulid}/mover", ['day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:45'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
        $this->assertNull($support->fresh()->ends_on);
    }

    #[Test]
    public function moving_onto_another_activity_is_refused_and_nothing_is_closed(): void
    {
        $support = $this->support($this->teacher, $this->organization);
        $this->support($this->teacher, $this->organization, ['title' => 'Clube', 'kind' => 'club', 'modality' => null, 'day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:45']);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$support->ulid}/mover", ['day_of_week' => 4, 'starts_at' => '11:15', 'ends_at' => '12:00'])
            ->assertSessionHasErrors('starts_at');

        $this->assertSame(2, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
        $this->assertNull($support->fresh()->ends_on);
        $this->assertSame(2, $support->fresh()->day_of_week);
    }

    #[Test]
    public function moving_onto_a_lesson_of_mine_saves_and_warns(): void
    {
        $support = $this->support($this->teacher, $this->organization);
        $class = $this->classOf();
        $this->inTenant($this->organization, fn () => RecurringLessonSlot::create(['class_id' => $class->id, 'day_of_week' => 5, 'starts_at' => '10:15', 'ends_at' => '11:00']));

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$support->ulid}/mover", ['day_of_week' => 5, 'starts_at' => '10:00', 'ends_at' => '10:45'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
        $this->assertNotNull(session('inertia.flash_data')['scheduleNotice']['message'] ?? null);
    }

    #[Test]
    public function the_request_is_validated(): void
    {
        $support = $this->support($this->teacher, $this->organization);

        foreach (['mover', 'copiar'] as $action) {
            $this->actAs($this->teacher, $this->organization)
                ->post("/acompanhamento/horarios/atividades/{$support->ulid}/{$action}", ['day_of_week' => 9, 'starts_at' => '11:00', 'ends_at' => '10:00'])
                ->assertSessionHasErrors(['day_of_week', 'ends_at']);
        }

        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
    }

    // ------------------------------------------------------- 4. permissões

    #[Test]
    public function only_the_owner_moves_or_copies_and_a_colleague_gets_a_404(): void
    {
        $support = $this->support($this->teacher, $this->organization);
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);

        foreach (['/acompanhamento/horarios/atividades/%s/mover', '/acompanhamento/horarios/atividades/%s/copiar', '/timetable-activities/%s/move', '/timetable-activities/%s/copy'] as $url) {
            $this->actAs($colleague, $this->organization)
                ->post(sprintf($url, $support->ulid), ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:45'])
                ->assertNotFound();
        }

        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
        $this->assertNull($support->fresh()->ends_on);
        $this->assertSame(2, $support->fresh()->day_of_week);
    }

    #[Test]
    public function an_activity_of_another_organization_is_not_reachable(): void
    {
        [$stranger, $strangerOrganization] = $this->personalAccount('Professora Alheia');
        $foreign = $this->support($stranger, $strangerOrganization);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/horarios/atividades/{$foreign->ulid}/copiar", ['day_of_week' => 4, 'starts_at' => '11:00', 'ends_at' => '11:45'])
            ->assertNotFound();
        $this->assertSame(0, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
    }

    // ------------------------------------------------------------- andaime

    private function classOf(): SchoolClass
    {
        return $this->inTenant($this->organization, fn () => SchoolClass::query()->firstOrFail());
    }

    private function recordedSession(TimetableActivity $activity, string $date, ?string $summary, ?int $number = null): TimetableActivitySession
    {
        return $this->inTenant($this->organization, function () use ($activity, $date, $summary, $number): TimetableActivitySession {
            $session = new TimetableActivitySession;
            $session->forceFill([
                'user_id' => $this->teacher->id,
                'timetable_activity_id' => $activity->id,
                'activity_kind' => $activity->kind->value,
                'activity_title' => $activity->title,
                'academic_year_id' => $this->year->id,
                'occurs_on' => $date,
                'starts_at' => $activity->starts_at,
                'ends_at' => $activity->ends_at,
                'summary' => $summary,
                'status' => $summary === null ? 'planned' : 'done',
                'session_number' => $number,
            ])->save();

            return $session;
        });
    }
}

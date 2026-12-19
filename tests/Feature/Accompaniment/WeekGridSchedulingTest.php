<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Organization;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * Marcar a partir da grelha semanal (0.267.0): o que o horário do aluno passa a trazer é só do
 * próprio, o apoio guarda-se na rota de sempre e aparece uma vez em cada horário, e as regras de
 * sobreposição não mudam.
 */
class WeekGridSchedulingTest extends TestCase
{
    use BuildsSupportFixtures, RefreshDatabase;

    private User $special;

    private User $colleague;

    private User $teacher;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private string $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $head = $this->plainUser('Responsável Fictícia');
        $this->special = $this->plainUser('Docente de Apoio Fictícia');
        $this->colleague = $this->plainUser('Colega de Apoio Fictício');
        $this->teacher = $this->plainUser('Professor da Turma Fictício');
        $this->school = $this->institution($head, [$this->special, $this->colleague, $this->teacher]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner', $this->special->id => 'co_teacher']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Grelha', number: 1);
        $this->accompany($this->school, $this->student, $this->special, $head);
        $this->accompany($this->school, $this->student, $this->colleague, $head);
        $this->page = "/acompanhamento/alunos/{$this->student->ulid}/horario?semana=2026-10-12";
    }

    private function slot(SchoolClass $class, int $day, string $from, string $to): RecurringLessonSlot
    {
        return $this->inTenant($this->school, fn (): RecurringLessonSlot => RecurringLessonSlot::create(['class_id' => $class->id, 'day_of_week' => $day, 'starts_at' => $from, 'ends_at' => $to]));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function cell(array $overrides = []): array
    {
        return $overrides + [
            'kind' => 'student_support', 'title' => 'Apoio', 'day_of_week' => 2, 'starts_at' => '14:00', 'ends_at' => '14:45',
            'starts_on' => '2026-10-13', 'participants' => [['ulid' => null, 'student' => $this->student->ulid, 'starts_on' => '2026-10-13', 'ends_on' => null]],
        ];
    }

    #[Test]
    public function the_student_schedule_brings_only_what_belongs_to_who_reads(): void
    {
        $mine = $this->support($this->special, $this->school, ['title' => 'TITULO-MEU', 'location' => 'SALA-MINHA']);
        $this->join($this->school, $mine, $this->student);
        $without = $this->support($this->special, $this->school, ['title' => 'APOIO-SEM-ESTA-ALUNA', 'day_of_week' => 4]);
        $theirs = $this->support($this->colleague, $this->school, ['title' => 'TITULO-DO-COLEGA', 'location' => 'SALA-DO-COLEGA', 'day_of_week' => 3]);
        $this->join($this->school, $theirs, $this->student);

        $response = $this->actAs($this->special, $this->school)->get($this->page)->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->has('support.activities', 1)
            ->where('support.activities.0.ulid', $mine->ulid)
            ->where('today', '2026-10-15')
            ->where('support.commitments', fn ($rows): bool => collect($rows)->pluck('ulid')->sort()->values()->all() === collect([$mine->ulid, $without->ulid])->sort()->values()->all()));

        $body = $this->propsJson($response);
        $this->assertStringNotContainsString('TITULO-DO-COLEGA', $body);
        $this->assertStringNotContainsString('SALA-DO-COLEGA', $body);
        $this->assertStringNotContainsString($theirs->ulid, $body);

        // Nos blocos, só o próprio traz por onde se abrir.
        $items = collect($response->viewData('page')['props']['schedule']['days'])->flatMap(fn (array $day): array => $day['items'])->where('type', 'support');
        $this->assertSame([$mine->ulid, null], $items->pluck('activity_ulid')->all());
    }

    #[Test]
    public function a_support_created_on_the_student_schedule_comes_back_to_the_same_week_and_shows_once_in_each_timetable(): void
    {
        $this->actAs($this->special, $this->school)->from($this->page)->post('/acompanhamento/horarios/atividades', $this->cell())
            ->assertRedirect($this->page)->assertSessionHasNoErrors();

        $activity = $this->inTenant($this->school, fn (): TimetableActivity => TimetableActivity::query()->sole());

        $tuesday = collect($this->actAs($this->special, $this->school)->get($this->page)->viewData('page')['props']['schedule']['days'])->firstWhere('weekday', 2);
        $this->assertSame([$activity->ulid], array_column($tuesday['items'], 'activity_ulid'));

        foreach (['/acompanhamento/horarios?week=2026-10-12', '/timetable?week=2026-10-12'] as $url) {
            $props = $this->actAs($this->special, $this->school)->get($url)->assertOk()->viewData('page')['props'];
            $this->assertSame([$activity->ulid], array_column(json_decode((string) json_encode($props['activities']), true), 'ulid'));
        }
    }

    #[Test]
    public function only_who_may_support_the_student_books_from_a_cell(): void
    {
        $stranger = $this->enrolled($this->school, $this->makeClass($this->school, '9.º Z'), 'Aluno Fora do Alcance');
        $cell = $this->cell(['participants' => [['ulid' => null, 'student' => $stranger->ulid, 'starts_on' => '2026-10-13', 'ends_on' => null]]]);

        $this->actAs($this->special, $this->school)->from($this->page)->post('/acompanhamento/horarios/atividades', $cell)->assertSessionHasErrors('participants');
        // O professor da turma não abre o horário do aluno.
        $this->actAs($this->teacher, $this->school)->get($this->page)->assertNotFound();
        $this->inTenant($this->school, fn () => $this->assertSame(0, TimetableActivity::query()->count()));
    }

    #[Test]
    public function a_support_over_my_lesson_or_over_a_colleagues_support_is_saved_and_over_my_own_activity_is_refused(): void
    {
        $this->slot($this->class, 2, '14:00', '14:50');
        $theirs = $this->support($this->colleague, $this->school, ['starts_at' => '14:30', 'ends_at' => '15:15']);
        $this->join($this->school, $theirs, $this->student);

        $this->actAs($this->special, $this->school)->from($this->page)->post('/acompanhamento/horarios/atividades', $this->cell(['modality' => 'in_class_intervention']))->assertSessionHasNoErrors();
        $this->actAs($this->special, $this->school)->from($this->page)->post('/acompanhamento/horarios/atividades', $this->cell(['starts_at' => '14:20', 'ends_at' => '15:00']))->assertSessionHasErrors('starts_at');

        $conflicts = $this->actAs($this->special, $this->school)->get($this->page)->viewData('page')['props']['schedule']['conflicts'];
        $this->assertNotEmpty($conflicts);
        $this->inTenant($this->school, fn () => $this->assertSame(1, TimetableActivity::query()->where('user_id', $this->special->id)->count()));
    }

    #[Test]
    public function the_supports_page_brings_the_own_lessons_and_activities_never_those_of_an_observed_class(): void
    {
        $observed = $this->makeClass($this->school, '8.º OBSERVADA', [$this->special->id => 'observer']);
        $this->slot($observed, 1, '08:30', '09:20');
        $this->slot($this->class, 1, '10:30', '11:20');
        $this->support($this->special, $this->school, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião', 'day_of_week' => 5]);

        $this->actAs($this->special, $this->school)->get('/acompanhamento/horarios?week=2026-10-12')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('activities', 0)->has('commitments', 2)
                ->where('commitments.0.kind', 'lesson')->where('commitments.0.label', '7.º A')
                ->where('commitments.1.kind', 'activity')->where('commitments.1.label', 'Reunião'));

        // Sem o módulo das aulas, nenhuma aula.
        $this->overrideModule($this->school, 'lessons', false);
        $this->actAs($this->special, $this->school)->get('/acompanhamento/horarios?week=2026-10-12')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('commitments', 1)->where('commitments.0.kind', 'activity'));
    }

    #[Test]
    public function a_lesson_on_the_supports_page_links_to_its_week_filtered_by_the_class_and_only_with_the_lessons_module(): void
    {
        $this->slot($this->class, 1, '10:30', '11:20');
        $expected = '/lessons?view=semana&week=2026-10-12&classes='.$this->class->ulid;

        $this->actAs($this->special, $this->school)->get('/acompanhamento/horarios?week=2026-10-14')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('commitments.0.kind', 'lesson')
                ->where('commitments.0.class_ulid', $this->class->ulid)
                ->where('commitments.0.href', $expected));

        $this->overrideModule($this->school, 'lessons', false);
        $this->actAs($this->special, $this->school)->get('/acompanhamento/horarios?week=2026-10-14')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('commitments', 0));
    }

    #[Test]
    public function the_teacher_timetable_says_which_classes_can_be_changed(): void
    {
        $observed = $this->makeClass($this->school, '8.º OBSERVADA', [$this->special->id => 'observer']);
        $this->slot($observed, 1, '08:30', '09:20');
        $this->slot($this->class, 1, '10:30', '11:20');

        $this->actAs($this->special, $this->school)->get('/timetable?week=2026-10-12')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('slots.0.school_class.can_update', false)->where('slots.1.school_class.can_update', true)
                ->where('classes', fn ($classes): bool => collect($classes)->pluck('can_update', 'label')->all() === ['7.º A' => true, '8.º OBSERVADA' => false]));

        // O que a página não oferece, o servidor recusa.
        $response = $this->actAs($this->special, $this->school)->post('/lesson-slots', ['class_id' => $observed->id, 'day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:50']);
        $this->assertContains($response->status(), [403, 404]);
    }

    #[Test]
    public function a_non_teaching_day_says_so_even_with_an_external_activity(): void
    {
        $this->inTenant($this->school, fn () => $this->class->academicYear->exceptions()->create([
            'type' => 'non_teaching_day', 'title' => 'Dia fictício', 'starts_on' => '2026-10-13', 'ends_on' => '2026-10-13', 'source' => 'manual',
        ]));

        $days = collect($this->actAs($this->special, $this->school)->get($this->page)->viewData('page')['props']['schedule']['days'])->keyBy('weekday');
        $this->assertTrue($days[2]['school_closed']);
        $this->assertFalse($days[1]['school_closed']);
    }
}

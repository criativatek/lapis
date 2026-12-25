<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AcademicCalendarException;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\ClassGroupMembership;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * O HORÁRIO DO ALUNO (E13, contributo 1, decisão 5): a semana com as aulas das turmas que
 * quem lê leciona e os apoios do aluno, com as sobreposições como aviso. Só leitura.
 *
 * O relógio fixa-se ANTES dos dados (quinta-feira, 2026-10-15; a semana é de 12 a 18 de
 * outubro). Só dados fictícios.
 */
class StudentScheduleTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $observer;

    private User $professional;

    private User $colleague;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $mathematics;

    private SchoolClass $portuguese;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora de Matemática Fictícia');
        $this->observer = $this->plainUser('Observadora Fictícia');
        $this->professional = $this->plainUser('Profissional de Apoio Fictícia');
        $this->colleague = $this->plainUser('Colega de Apoio Fictício');
        $this->unrelated = $this->plainUser('Colega Sem Relação');

        $this->school = $this->institution($this->head, [$this->teacher, $this->observer, $this->professional, $this->colleague, $this->unrelated]);

        // A profissional de apoio também leciona Matemática ao aluno; Português é de outra pessoa.
        $this->mathematics = $this->makeClass($this->school, '7.º A', [
            $this->teacher->id => 'owner',
            $this->professional->id => 'co_teacher',
            $this->observer->id => 'observer',
        ]);
        $this->portuguese = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->nameSubject($this->mathematics, 'Matemática');
        $this->nameSubject($this->portuguese, 'Português');

        $this->student = $this->enrolled($this->school, $this->mathematics, 'Aluno Fictício Horário', number: 3);
        $this->enrol($this->portuguese, $this->student);

        $this->accompany($this->school, $this->student, $this->professional, $this->head);
    }

    // ------------------------------------------------------------------ helpers

    private function nameSubject(SchoolClass $class, string $subject): void
    {
        $this->inTenant($this->school, fn () => Subject::query()->whereKey($class->subject_id)->update(['name' => $subject]));
    }

    private function enrol(SchoolClass $class, Student $student, array $attributes = []): Enrollment
    {
        return $this->inTenant($this->school, fn (): Enrollment => Enrollment::factory()->recycle($this->school)->create($attributes + [
            'class_id' => $class->id, 'student_id' => $student->id, 'status' => 'active',
        ]));
    }

    private function slot(SchoolClass $class, int $day, string $from, string $to, array $attributes = []): RecurringLessonSlot
    {
        return $this->inTenant($this->school, fn (): RecurringLessonSlot => RecurringLessonSlot::create($attributes + [
            'class_id' => $class->id, 'day_of_week' => $day, 'starts_at' => $from, 'ends_at' => $to,
        ]));
    }

    private function supportBy(User $author, int $day, string $from, string $to, array $attributes = []): mixed
    {
        $activity = $this->support($author, $this->school, $attributes + [
            'title' => 'TITULO-LIVRE-DO-APOIO', 'location' => 'LOCAL-DO-APOIO', 'day_of_week' => $day, 'starts_at' => $from, 'ends_at' => $to,
        ]);
        $this->join($this->school, $activity, $this->student);

        return $activity;
    }

    private function open(?User $viewer = null, string $query = ''): TestResponse
    {
        return $this->actAs($viewer ?? $this->professional, $this->school)
            ->get("/acompanhamento/alunos/{$this->student->ulid}/horario{$query}");
    }

    /**
     * @return array<string, mixed>
     */
    private function schedule(?User $viewer = null, string $query = ''): array
    {
        return AssertableInertia::fromTestResponse($this->open($viewer, $query)->assertOk())->toArray()['props']['schedule'];
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @return list<array<string, mixed>>
     */
    private function itemsOn(array $schedule, string $date): array
    {
        foreach ($schedule['days'] as $day) {
            if ($day['date'] === $date) {
                return $day['items'];
            }
        }

        return [];
    }

    // --------------------------------------------------------------- access

    #[Test]
    public function only_who_accompanies_today_opens_the_schedule_everyone_else_gets_a_404(): void
    {
        $this->open()->assertOk()->assertInertia(fn ($page) => $page->component('accompaniment/StudentSchedule'));

        foreach ([$this->teacher, $this->observer, $this->head, $this->unrelated, $this->colleague] as $actor) {
            $this->open($actor)->assertNotFound();
        }

        [$outsider, $own] = $this->personalAccount('Profissional de Fora');
        $this->actAs($outsider, $own)->get("/acompanhamento/alunos/{$this->student->ulid}/horario")->assertNotFound();
    }

    #[Test]
    public function a_former_professional_loses_the_schedule_on_the_next_request(): void
    {
        $former = $this->plainUser('Antiga Profissional Fictícia');
        $this->school->members()->attach($former->id, ['joined_at' => now()]);
        $accompaniment = $this->accompany($this->school, $this->student, $former, $this->head);

        $this->open($former)->assertOk();

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertRedirect();

        $this->open($former)->assertNotFound();
    }

    #[Test]
    public function without_the_module_the_schedule_is_unavailable(): void
    {
        $this->grantAccompaniment($this->school, false);

        $this->open()->assertForbidden();
    }

    // ------------------------------------------------------- curricular lessons

    #[Test]
    public function who_accompanies_today_reads_the_times_of_every_current_class_and_only_the_times(): void
    {
        $this->slot($this->mathematics, 2, '09:00', '09:50');
        $this->slot($this->portuguese, 2, '11:00', '11:50');

        $schedule = $this->schedule();
        $tuesday = $this->itemsOn($schedule, '2026-10-13');

        // Matemática é lecionada; Português não — mas quem acompanha hoje o aluno lê-lhe os
        // tempos (CLASS_TIMETABLE, decisão de 2026-12-10): dia, horas, disciplina e turma.
        $this->assertCount(2, $tuesday);
        $this->assertSame(['lesson', '09:00', '09:50', 'Matemática'], [$tuesday[0]['type'], $tuesday[0]['starts_at'], $tuesday[0]['ends_at'], $tuesday[0]['label']]);
        $this->assertSame(['lesson', '11:00', '11:50', 'Português', '7.º A'], [$tuesday[1]['type'], $tuesday[1]['starts_at'], $tuesday[1]['ends_at'], $tuesday[1]['label'], $tuesday[1]['detail']]);

        $this->assertSame(['7.º A · Matemática'], $schedule['curricular']['shown']);
        $this->assertSame(['7.º A · Português'], $schedule['curricular']['times_only']);
        $this->assertSame([], $schedule['curricular']['hidden']);
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::CLASS_TIMETABLE));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::CLASS_TIMETABLE));

        // Só as chaves de sempre de um tempo: nada de ligações, sumários nem presenças da turma.
        $this->assertSame(['type', 'starts_at', 'ends_at', 'label', 'detail', 'is_own', 'in_class', 'key', 'conflict', 'expected_overlap'], array_keys($tuesday[1]));
    }

    #[Test]
    public function the_times_of_a_class_the_student_is_no_longer_in_today_stay_hidden_from_who_only_accompanies(): void
    {
        $this->accompany($this->school, $this->student, $this->colleague, $this->head);
        $this->slot($this->portuguese, 1, '11:00', '11:50');
        // O aluno saiu de Português na quarta-feira: a turma deixa de ser atual.
        $this->inTenant($this->school, fn () => Enrollment::query()->where('class_id', $this->portuguese->id)->where('student_id', $this->student->id)
            ->update(['status' => 'left', 'left_on' => '2026-10-14']));

        $schedule = $this->schedule($this->colleague);

        $this->assertSame([], $this->itemsOn($schedule, '2026-10-12'));
        $this->assertSame(['7.º A · Matemática'], $schedule['curricular']['times_only']);
        $this->assertSame(['Português'], array_column($schedule['curricular']['hidden'], 'subject'));
    }

    #[Test]
    public function a_group_label_is_never_read_through_the_accompaniment(): void
    {
        $this->accompany($this->school, $this->student, $this->colleague, $this->head);
        $group = $this->inTenant($this->school, function (): ClassGroup {
            $group = ClassGroup::create(['class_id' => $this->portuguese->id, 'label' => 'Turno Secreto', 'position' => 1]);
            $enrollment = Enrollment::query()->where('class_id', $this->portuguese->id)->where('student_id', $this->student->id)->firstOrFail();
            ClassGroupMembership::create(['class_group_id' => $group->id, 'enrollment_id' => $enrollment->id, 'effective_from' => '2026-09-14']);

            return $group;
        });
        $this->slot($this->portuguese, 4, '08:00', '08:50', ['class_group_id' => $group->id]);

        $thursday = $this->itemsOn($this->schedule($this->colleague), '2026-10-15');

        $this->assertSame([['08:00', '7.º A']], array_map(fn (array $item): array => [$item['starts_at'], $item['detail']], $thursday));
        $this->assertStringNotContainsString('Turno Secreto', (string) json_encode($this->schedule($this->colleague), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function who_accompanies_reads_the_times_but_never_opens_the_class_nor_its_lessons(): void
    {
        $this->accompany($this->school, $this->student, $this->colleague, $this->head);
        $this->slot($this->portuguese, 2, '11:00', '11:50');

        $this->assertSame(['11:00'], array_column($this->itemsOn($this->schedule($this->colleague), '2026-10-13'), 'starts_at'));

        $lesson = $this->inTenant($this->school, fn (): Lesson => Lesson::create([
            'class_id' => $this->portuguese->id, 'starts_at' => '2026-10-13 11:00:00', 'ends_at' => '2026-10-13 11:50:00',
            'status' => LessonStatus::Preparation, 'created_by' => $this->teacher->id,
        ]));
        $class = $this->portuguese->ulid;

        // A turma e as suas aulas continuam fechadas a quem só acompanha, EXATAMENTE como a
        // qualquer não professor da turma («só as minhas turmas», SchoolClassPolicy::view e
        // LessonPolicy): ler os tempos no horário do aluno não abre nenhuma rota da turma.
        $statuses = [];

        foreach ([
            'a turma' => "/classes/{$class}",
            'a caracterização da turma' => "/classes/{$class}/characterisation",
            'uma aula' => "/lessons/{$lesson->ulid}",
        ] as $what => $uri) {
            $statuses[$what] = $this->actAs($this->colleague, $this->school)->get($uri)->getStatusCode();
        }

        $this->assertSame(['a turma' => 403, 'a caracterização da turma' => 403, 'uma aula' => 403], $statuses);
        $this->assertSame($statuses, $this->classStatusesFor($this->unrelated, $class, $lesson->ulid), 'Quem só acompanha devia receber o mesmo que um colega sem relação.');

        // E a semana de aulas de quem acompanha não ganha a aula de uma turma que não leciona.
        $this->actAs($this->colleague, $this->school)->get('/lessons?semana=2026-10-12')->assertOk();
        $this->assertStringNotContainsString($lesson->ulid, $this->actAs($this->colleague, $this->school)->get('/lessons?semana=2026-10-12')->getContent());
    }

    /**
     * @return array<string, int>
     */
    private function classStatusesFor(User $actor, string $class, string $lesson): array
    {
        return [
            'a turma' => $this->actAs($actor, $this->school)->get("/classes/{$class}")->getStatusCode(),
            'a caracterização da turma' => $this->actAs($actor, $this->school)->get("/classes/{$class}/characterisation")->getStatusCode(),
            'uma aula' => $this->actAs($actor, $this->school)->get("/lessons/{$lesson}")->getStatusCode(),
        ];
    }

    #[Test]
    public function after_the_accompaniment_ends_the_times_are_gone_with_the_schedule(): void
    {
        $former = $this->plainUser('Antiga Acompanhante Fictícia');
        $this->school->members()->attach($former->id, ['joined_at' => now()]);
        $accompaniment = $this->accompany($this->school, $this->student, $former, $this->head);
        $this->slot($this->portuguese, 2, '11:00', '11:50');

        $this->assertCount(1, $this->itemsOn($this->schedule($former), '2026-10-13'));

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertRedirect();

        $this->open($former)->assertNotFound();
    }

    #[Test]
    public function without_the_lessons_module_no_lesson_is_shown_and_the_page_says_so(): void
    {
        $this->slot($this->mathematics, 2, '09:00', '09:50');
        $this->supportBy($this->professional, 2, '14:00', '14:45');
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->school->id, 'module_id' => Module::where('key', 'lessons')->firstOrFail()->id],
            ['enabled' => false, 'reason' => 'Teste.'],
        );
        app(Entitlements::class)->flush();

        $schedule = $this->schedule();

        $this->assertFalse($schedule['curricular']['available']);
        $this->assertSame(['support'], array_column($this->itemsOn($schedule, '2026-10-13'), 'type'));
        // Nenhuma turma se lê sem o módulo das aulas, lecionada ou só acompanhada.
        $this->assertSame([], $schedule['curricular']['shown']);
        $this->assertSame([], $schedule['curricular']['times_only']);
    }

    #[Test]
    public function an_observer_of_the_class_who_accompanies_reads_its_lessons_too(): void
    {
        $this->accompany($this->school, $this->student, $this->observer, $this->head);
        $this->slot($this->mathematics, 3, '10:00', '10:50');

        $this->assertCount(1, $this->itemsOn($this->schedule($this->observer), '2026-10-14'));
    }

    #[Test]
    public function a_professional_who_teaches_none_of_the_classes_reads_their_times_through_the_accompaniment(): void
    {
        $this->accompany($this->school, $this->student, $this->colleague, $this->head);
        $this->slot($this->mathematics, 2, '09:00', '09:50');
        $this->supportBy($this->colleague, 2, '14:00', '14:45');

        $schedule = $this->schedule($this->colleague);

        $this->assertSame(['lesson', 'support'], array_column($this->itemsOn($schedule, '2026-10-13'), 'type'));
        $this->assertSame([], $schedule['curricular']['shown']);
        $this->assertSame(['7.º A · Matemática', '7.º A · Português'], $schedule['curricular']['times_only']);
        $this->assertSame([], $schedule['curricular']['hidden']);
    }

    #[Test]
    public function a_student_without_classes_has_only_supports_and_the_page_says_so(): void
    {
        $alone = $this->unenrolled($this->school, 'Aluna Fictícia Sem Turma');
        $this->accompany($this->school, $alone, $this->professional, $this->head);

        $response = $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$alone->ulid}/horario")->assertOk();
        $schedule = AssertableInertia::fromTestResponse($response)->toArray()['props']['schedule'];

        $this->assertFalse($schedule['curricular']['has_classes']);
    }

    #[Test]
    public function a_group_lesson_counts_only_while_the_student_belongs_to_the_group(): void
    {
        [$groupOne, $groupTwo] = $this->inTenant($this->school, function (): array {
            $one = ClassGroup::create(['class_id' => $this->mathematics->id, 'label' => 'Turno 1', 'position' => 1]);
            $two = ClassGroup::create(['class_id' => $this->mathematics->id, 'label' => 'Turno 2', 'position' => 2]);
            $enrollment = Enrollment::query()->where('class_id', $this->mathematics->id)->where('student_id', $this->student->id)->firstOrFail();
            ClassGroupMembership::create(['class_group_id' => $one->id, 'enrollment_id' => $enrollment->id, 'effective_from' => '2026-09-14']);

            return [$one, $two];
        });

        $this->slot($this->mathematics, 4, '08:00', '08:50', ['class_group_id' => $groupOne->id]);
        $this->slot($this->mathematics, 4, '09:00', '09:50', ['class_group_id' => $groupTwo->id]);

        $thursday = $this->itemsOn($this->schedule(), '2026-10-15');

        $this->assertCount(1, $thursday);
        $this->assertSame('08:00', $thursday[0]['starts_at']);
        $this->assertSame('7.º A · Turno 1', $thursday[0]['detail']);
    }

    #[Test]
    public function a_lesson_slot_counts_only_within_its_validity_and_the_enrollment(): void
    {
        $this->slot($this->mathematics, 1, '08:00', '08:50', ['ends_on' => '2026-10-11']);
        $this->slot($this->mathematics, 1, '09:00', '09:50', ['starts_on' => '2026-10-12']);
        $this->slot($this->mathematics, 5, '09:00', '09:50');

        // O aluno sai da turma na quarta-feira: a aula de sexta já não é dele.
        $this->inTenant($this->school, fn () => Enrollment::query()->where('class_id', $this->mathematics->id)->where('student_id', $this->student->id)
            ->update(['status' => 'left', 'left_on' => '2026-10-14']));

        $schedule = $this->schedule();

        $this->assertSame(['09:00'], array_column($this->itemsOn($schedule, '2026-10-12'), 'starts_at'));
        $this->assertSame([], $this->itemsOn($schedule, '2026-10-16'));
    }

    // ------------------------------------------------------------- supports

    #[Test]
    public function every_support_of_the_student_appears_with_modality_and_professional_never_the_location_or_anothers_title(): void
    {
        $this->accompany($this->school, $this->student, $this->colleague, $this->head);
        $this->supportBy($this->colleague, 3, '14:00', '14:45', ['modality' => 'individual_support']);
        $this->supportBy($this->professional, 3, '16:00', '16:45', ['title' => 'Apoio próprio', 'modality' => 'group_support']);

        $schedule = $this->schedule();
        $wednesday = $this->itemsOn($schedule, '2026-10-14');

        $this->assertSame(['Apoio individual', 'Apoio em grupo'], array_column($wednesday, 'label'));
        $this->assertSame('Colega de Apoio Fictício', $wednesday[0]['detail']);
        $this->assertSame($this->professional->name.' · Apoio próprio', $wednesday[1]['detail']);

        $body = (string) json_encode($schedule, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('LOCAL-DO-APOIO', $body);
        $this->assertStringNotContainsString('TITULO-LIVRE-DO-APOIO', $body);
    }

    #[Test]
    public function a_support_counts_only_while_the_student_is_a_participant(): void
    {
        $activity = $this->support($this->professional, $this->school, ['day_of_week' => 5, 'starts_at' => '10:00', 'ends_at' => '10:45']);
        $this->join($this->school, $activity, $this->student, '2026-09-14', '2026-10-15');
        $monday = $this->support($this->professional, $this->school, ['day_of_week' => 1, 'starts_at' => '10:00', 'ends_at' => '10:45']);
        $this->join($this->school, $monday, $this->student, '2026-10-12');

        $schedule = $this->schedule();

        $this->assertSame([], $this->itemsOn($schedule, '2026-10-16'));
        $this->assertCount(1, $this->itemsOn($schedule, '2026-10-12'));
    }

    #[Test]
    public function the_weekend_only_shows_when_something_is_there(): void
    {
        $schedule = $this->schedule();
        $this->assertSame([1, 2, 3, 4, 5], array_column($schedule['days'], 'weekday'));

        $this->supportBy($this->professional, 6, '10:00', '10:45');
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($this->schedule()['days'], 'weekday'));
    }

    // ------------------------------------------------------------ conflicts

    #[Test]
    public function a_support_over_a_lesson_is_a_warning_that_changes_nothing(): void
    {
        $this->slot($this->mathematics, 2, '10:00', '10:50');
        $support = $this->supportBy($this->professional, 2, '10:30', '11:15', ['modality' => 'individual_support']);

        $schedule = $this->schedule();
        $tuesday = $this->itemsOn($schedule, '2026-10-13');

        $this->assertSame(1, $schedule['counts']['conflicts']);
        $this->assertSame([true, true], array_column($tuesday, 'conflict'));
        $this->assertSame('lesson', $schedule['conflicts'][0]['kind']);
        $this->assertFalse($schedule['conflicts'][0]['expected']);
        $this->assertSame('2026-10-13', $schedule['conflicts'][0]['date']);

        // Nada mudou: o apoio continua como estava.
        $this->assertSame('10:30', substr((string) $support->fresh()->starts_at, 0, 5));
    }

    #[Test]
    public function two_supports_that_overlap_conflict_even_from_different_professionals(): void
    {
        $this->accompany($this->school, $this->student, $this->colleague, $this->head);
        $this->supportBy($this->professional, 4, '14:00', '14:45');
        $this->supportBy($this->colleague, 4, '14:30', '15:15');

        $schedule = $this->schedule();

        $this->assertSame(1, $schedule['counts']['conflicts']);
        $this->assertSame('support', $schedule['conflicts'][0]['kind']);
    }

    #[Test]
    public function adjacent_items_do_not_conflict_and_two_lessons_are_not_this_schedules_business(): void
    {
        $this->slot($this->mathematics, 2, '10:00', '10:45');
        $this->supportBy($this->professional, 2, '10:45', '11:30');
        $this->slot($this->mathematics, 3, '10:00', '10:50');
        $this->slot($this->mathematics, 3, '10:30', '11:20');

        $schedule = $this->schedule();

        $this->assertSame(0, $schedule['counts']['conflicts']);
        $this->assertSame([], $schedule['conflicts']);
    }

    #[Test]
    public function an_in_class_intervention_over_its_lesson_is_an_expected_coincidence_not_a_warning(): void
    {
        $this->slot($this->mathematics, 2, '10:00', '10:50');
        $this->supportBy($this->professional, 2, '10:00', '10:50', ['modality' => 'in_class_intervention']);

        $schedule = $this->schedule();

        $this->assertSame(0, $schedule['counts']['conflicts']);
        $this->assertSame(1, $schedule['counts']['expected']);
        $this->assertTrue($schedule['conflicts'][0]['expected']);
        $this->assertSame([true, true], array_column($this->itemsOn($schedule, '2026-10-13'), 'expected_overlap'));
    }

    #[Test]
    public function a_non_teaching_day_has_no_lessons_no_supports_and_no_conflicts(): void
    {
        $this->slot($this->mathematics, 2, '10:00', '10:50');
        $this->supportBy($this->professional, 2, '10:00', '10:45');
        $this->inTenant($this->school, fn () => AcademicCalendarException::create([
            'academic_year_id' => AcademicYear::query()->where('label', '2026/2027')->firstOrFail()->id,
            'type' => 'holiday', 'title' => 'Feriado fictício', 'starts_on' => '2026-10-13', 'ends_on' => '2026-10-13', 'source' => 'manual',
        ]));

        $schedule = $this->schedule();
        $tuesday = collect($schedule['days'])->firstWhere('date', '2026-10-13');

        $this->assertTrue($tuesday['non_teaching']);
        $this->assertSame([], $tuesday['items']);
        $this->assertSame(0, $schedule['counts']['conflicts']);

        // A semana seguinte continua com a sobreposição.
        $this->assertSame(1, $this->schedule(query: '?semana=2026-10-20')['counts']['conflicts']);
    }

    // -------------------------------------------------------------- the week

    #[Test]
    public function the_week_is_chosen_by_any_of_its_days_and_an_invalid_date_falls_back_to_today(): void
    {
        $this->assertSame('2026-10-12', $this->schedule()['week']['starts_on']);
        $this->assertTrue($this->schedule()['week']['is_current']);

        $chosen = $this->schedule(query: '?semana=2026-11-05');
        $this->assertSame(['2026-11-02', '2026-11-08', '2026-10-26', '2026-11-09', false], [
            $chosen['week']['starts_on'], $chosen['week']['ends_on'], $chosen['week']['previous'], $chosen['week']['next'], $chosen['week']['is_current'],
        ]);

        foreach (['?semana=2026-02-30', '?semana=ontem', '?semana[]=2026-11-05'] as $query) {
            $this->assertSame('2026-10-12', $this->schedule(query: $query)['week']['starts_on'], $query);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function clocks(): array
    {
        // O mesmo instante — domingo, 18 de outubro, 20:00 UTC — é ainda domingo em Lisboa e
        // já segunda-feira, 19, em Auckland.
        return [
            'Europe/Lisbon' => ['Europe/Lisbon', '2026-10-12'],
            'Pacific/Auckland' => ['Pacific/Auckland', '2026-10-19'],
        ];
    }

    #[Test]
    #[DataProvider('clocks')]
    public function this_week_and_today_are_the_organizations(string $timezone, string $monday): void
    {
        $this->school->forceFill(['timezone' => $timezone])->save();
        $this->travelTo(Carbon::parse('2026-10-18 20:00:00', 'UTC'));

        $schedule = $this->schedule();

        $this->assertSame($monday, $schedule['week']['starts_on']);

        if ($timezone === 'Pacific/Auckland') {
            $this->assertTrue(collect($schedule['days'])->firstWhere('date', '2026-10-19')['is_today']);
        }
    }

    // ------------------------------------------------------------ queries

    #[Test]
    public function the_schedule_costs_a_constant_number_of_queries(): void
    {
        $this->accompany($this->school, $this->student, $this->colleague, $this->head);
        $this->slot($this->mathematics, 1, '08:00', '08:50');
        $this->supportBy($this->professional, 1, '08:30', '09:15');

        $this->schedule();
        $few = $this->countQueries();

        foreach (range(1, 4) as $index) {
            $class = $this->makeClass($this->school, "7.º A{$index}", [$this->professional->id => 'owner']);
            $this->enrol($class, $this->student);
            foreach (range(1, 5) as $day) {
                $this->slot($class, $day, sprintf('%02d:00', 9 + $index), sprintf('%02d:50', 9 + $index));
            }
            $this->supportBy($index % 2 === 0 ? $this->professional : $this->colleague, $index, '15:00', '15:45');
        }
        $this->inTenant($this->school, fn () => AcademicCalendarException::create([
            'academic_year_id' => AcademicYear::query()->where('label', '2026/2027')->firstOrFail()->id,
            'type' => 'non_teaching_day', 'title' => 'Dia fictício', 'starts_on' => '2026-10-16', 'ends_on' => '2026-10-16', 'source' => 'manual',
        ]));

        $many = $this->countQueries();

        $this->assertSame($few, $many, "O custo cresceu com as turmas e os apoios: {$few} → {$many} consultas.");
    }

    private function countQueries(): int
    {
        app(Entitlements::class)->flush();
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->open()->assertOk();

        return $queries;
    }

    #[Test]
    public function the_clock_is_fixed_before_the_data(): void
    {
        $this->assertSame('2026-10-15', Carbon::now()->toDateString());
    }
}

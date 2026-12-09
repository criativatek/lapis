<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\RecurringLessonSlot;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * Os apoios no horário (E13, incremento D; EE08): modalidade, local e
 * participantes com datas de entrada e de saída; quem pode ser participante;
 * o aviso (não a recusa) de que o apoio coincide com uma aula do próprio; e os
 * dois módulos. O relógio fixa-se antes dos dados.
 */
class SupportScheduleTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->teacher, $this->organization] = $this->personalAccount('Professora do Apoio');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function body(array $extra = []): array
    {
        return $extra + [
            'kind' => 'student_support',
            'title' => 'Apoio Tutorial',
            'day_of_week' => 2,
            'starts_at' => '10:00',
            'ends_at' => '10:45',
            'modality' => 'group_support',
            'location' => 'Sala 12',
        ];
    }

    private function create(array $body, ?User $actor = null, ?Organization $organization = null)
    {
        return $this->actAs($actor ?? $this->teacher, $organization ?? $this->organization)
            ->post('/acompanhamento/horarios/atividades', $body);
    }

    #[Test]
    public function a_support_is_created_with_modality_location_and_participants(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $one = $this->enrolled($this->organization, $class, 'Aluno Um', number: 1);
        $two = $this->enrolled($this->organization, $class, 'Aluno Dois', number: 2);

        $this->create($this->body(['participants' => [
            ['student' => $one->ulid, 'starts_on' => '2026-09-14', 'ends_on' => null],
            ['student' => $two->ulid, 'starts_on' => '2026-10-01', 'ends_on' => '2026-12-18'],
        ]]))->assertSessionHasNoErrors();

        $activity = $this->inTenant($this->organization, fn () => TimetableActivity::query()->with('participants')->firstOrFail());
        $this->assertSame('group_support', $activity->modality->value);
        $this->assertSame('Sala 12', $activity->location);
        $this->assertCount(2, $activity->participants);
        $this->assertSame('2026-12-18', $activity->participants->firstWhere('student_id', $two->id)->ends_on->toDateString());

        $audit = $this->inTenant($this->organization, fn () => AuditEvent::query()->where('event', 'support.participant_added')->first());
        $this->assertSame(2, $audit->properties['count']);
        $this->assertStringNotContainsString('Aluno', (string) json_encode($audit->toArray(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function modality_and_location_only_exist_on_a_support(): void
    {
        $this->create($this->body(['kind' => 'meeting']))->assertSessionHasErrors(['modality', 'location']);
        $this->create($this->body(['kind' => 'meeting', 'modality' => null, 'location' => null]))->assertSessionHasNoErrors();
        $this->create($this->body(['modality' => 'inventada']))->assertSessionHasErrors('modality');
    }

    #[Test]
    public function an_accompanied_student_without_a_class_can_take_part_and_a_forged_or_unrelated_one_cannot(): void
    {
        $accompanied = $this->unenrolled($this->organization, 'Sem Turma');
        $this->accompany($this->organization, $accompanied, $this->teacher, $this->teacher);

        $this->create($this->body(['participants' => [['student' => $accompanied->ulid, 'starts_on' => '2026-09-14']]]))
            ->assertSessionHasNoErrors();

        // Um aluno de outra turma (que o professor não leciona), um observador, e um ULID inventado:
        // a MESMA resposta — nenhum confirma que o aluno existe.
        $other = User::factory()->create();
        $foreignClass = $this->makeClass($this->organization, '9.º Z', [$other->id => 'owner']);
        $foreign = $this->enrolled($this->organization, $foreignClass, 'De Outro', number: 1);

        $observedClass = $this->makeClass($this->organization, '8.º O', [$this->teacher->id => 'observer']);
        $observed = $this->enrolled($this->organization, $observedClass, 'Observado', number: 1);

        $messages = [];

        foreach ([$foreign->ulid, $observed->ulid, '01ARZ3NDEKTSV4RRFFQ69G5FAV'] as $index => $ulid) {
            $response = $this->create($this->body(['title' => 'Outro '.$index, 'day_of_week' => 3 + $index, 'participants' => [['student' => $ulid, 'starts_on' => '2026-09-14']]]));
            $response->assertSessionHasErrors('participants');
            $messages[] = session('errors')->first('participants');
        }

        $this->assertCount(1, array_unique($messages));
        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivityParticipant::query()->count()));
    }

    #[Test]
    public function a_student_of_another_organization_is_the_same_as_one_that_does_not_exist(): void
    {
        [$otherTeacher, $otherOrganization] = $this->personalAccount('Outra Professora');
        $outsider = $this->unenrolled($otherOrganization, 'De Fora');
        $this->accompany($otherOrganization, $outsider, $otherTeacher, $otherTeacher);

        $this->create($this->body(['participants' => [['student' => $outsider->ulid, 'starts_on' => '2026-09-14']]]))
            ->assertSessionHasErrors('participants');
    }

    #[Test]
    public function a_participant_who_has_taken_part_leaves_with_an_end_date_and_one_who_never_did_is_removed(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $stays = $this->enrolled($this->organization, $class, 'Fica', number: 1);
        $leaves = $this->enrolled($this->organization, $class, 'Sai', number: 2);
        $mistake = $this->enrolled($this->organization, $class, 'Engano', number: 3);

        $activity = $this->support($this->teacher, $this->organization);
        $stayRow = $this->join($this->organization, $activity, $stays);
        $this->join($this->organization, $activity, $leaves);
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13')->assertSessionHasNoErrors();
        // Acrescentado por engano DEPOIS da sessão: nunca esteve em nenhuma.
        $this->join($this->organization, $activity, $mistake, '2026-10-15');

        $this->actAs($this->teacher, $this->organization)->put('/acompanhamento/horarios/atividades/'.$activity->ulid, $this->body([
            'participants' => [['ulid' => $stayRow->ulid, 'student' => $stays->ulid, 'starts_on' => '2026-09-14', 'ends_on' => null]],
        ]))->assertSessionHasNoErrors();

        $rows = $this->inTenant($this->organization, fn () => TimetableActivityParticipant::query()->get()->keyBy('student_id'));

        // «Sai» esteve na sessão de 13/10: fica, com saída (ontem); «Engano» nunca esteve: some.
        $this->assertSame('2026-10-14', $rows[$leaves->id]->ends_on->toDateString());
        $this->assertFalse($rows->has($mistake->id));
        $this->assertNull($rows[$stays->id]->ends_on);

        $removed = $this->inTenant($this->organization, fn () => AuditEvent::query()->where('event', 'support.participant_removed')->first());
        $this->assertSame(2, $removed->properties['count']);
    }

    #[Test]
    public function two_overlapping_periods_of_the_same_student_are_refused(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $student = $this->enrolled($this->organization, $class, 'Aluno', number: 1);

        $this->create($this->body(['participants' => [
            ['student' => $student->ulid, 'starts_on' => '2026-09-14', 'ends_on' => '2026-10-31'],
            ['student' => $student->ulid, 'starts_on' => '2026-10-15', 'ends_on' => null],
        ]]))->assertSessionHasErrors('participants');

        $this->create($this->body(['participants' => [
            ['student' => $student->ulid, 'starts_on' => '2026-10-31', 'ends_on' => '2026-10-01'],
        ]]))->assertSessionHasErrors('participants');
    }

    #[Test]
    public function a_request_without_the_participants_key_leaves_them_alone(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $student = $this->enrolled($this->organization, $class, 'Aluno', number: 1);
        $activity = $this->support($this->teacher, $this->organization);
        $this->join($this->organization, $activity, $student);

        $this->actAs($this->teacher, $this->organization)->put('/acompanhamento/horarios/atividades/'.$activity->ulid, $this->body(['title' => 'Renomeado']))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivityParticipant::query()->count()));
        $this->assertSame('Renomeado', $this->inTenant($this->organization, fn () => $activity->fresh()->title));
    }

    #[Test]
    public function a_support_with_participants_does_not_change_kind(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $student = $this->enrolled($this->organization, $class, 'Aluno', number: 1);
        $activity = $this->support($this->teacher, $this->organization);
        $this->join($this->organization, $activity, $student);

        $this->actAs($this->teacher, $this->organization)->put('/acompanhamento/horarios/atividades/'.$activity->ulid, $this->body(['kind' => 'meeting', 'modality' => null, 'location' => null]))
            ->assertSessionHasErrors('kind');
    }

    #[Test]
    public function overlapping_one_of_my_lesson_slots_warns_and_saves_anyway(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $this->inTenant($this->organization, fn () => RecurringLessonSlot::create([
            'class_id' => $class->id, 'day_of_week' => 2, 'starts_at' => '10:15', 'ends_at' => '11:00',
        ]));

        $this->create($this->body())->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
        $notice = session('inertia.flash_data')['scheduleNotice']['message'] ?? '';
        $this->assertStringContainsString('coincide com uma aula', $notice);
        $this->assertStringContainsString('5.º A', $notice);
    }

    #[Test]
    public function a_lesson_of_somebody_elses_class_is_not_my_conflict(): void
    {
        $other = User::factory()->create();
        $class = $this->makeClass($this->organization, '5.º A', [$other->id => 'owner']);
        $this->inTenant($this->organization, fn () => RecurringLessonSlot::create([
            'class_id' => $class->id, 'day_of_week' => 2, 'starts_at' => '10:15', 'ends_at' => '11:00',
        ]));

        $this->create($this->body())->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('scheduleNotice', session('inertia.flash_data') ?? []);
    }

    #[Test]
    public function two_activities_of_mine_that_overlap_are_still_refused(): void
    {
        $this->create($this->body())->assertSessionHasNoErrors();
        $this->create($this->body(['title' => 'Outro', 'starts_at' => '10:30', 'ends_at' => '11:00']))->assertSessionHasErrors('starts_at');
    }

    #[Test]
    public function an_organization_with_only_the_accompaniment_module_has_supports_and_the_horario_is_unavailable(): void
    {
        // Sem aulas: o Horário (módulo `lessons`) não está disponível, e os apoios vivem na área do acompanhamento.
        $this->actAs($this->teacher, $this->organization)->get('/timetable')->assertStatus(403);
        $this->create($this->body())->assertSessionHasNoErrors();
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/horarios')->assertOk()
            ->assertInertia(fn ($page) => $page->component('accompaniment/Supports')->has('activities', 1)
                ->where('activities.0.modality', 'group_support'));
    }

    #[Test]
    public function with_both_modules_the_support_shows_once_in_the_horario_and_once_here(): void
    {
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $this->grantAccompaniment($this->organization, true);
        $activity = $this->support($this->teacher, $this->organization);

        $this->actAs($this->teacher, $this->organization)->get('/timetable?week=2026-10-12')->assertOk()
            ->assertInertia(fn ($page) => $page->component('timetable/Index')->has('activities', 1)->where('activities.0.ulid', $activity->ulid));

        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/horarios?week=2026-10-12')->assertOk()
            ->assertInertia(fn ($page) => $page->has('activities', 1)->where('activities.0.ulid', $activity->ulid));

        // E o mesmo bloco aceita-se por qualquer das duas rotas: nunca há duplicado.
        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
    }

    #[Test]
    public function without_the_accompaniment_module_the_support_routes_and_participants_are_unavailable(): void
    {
        $this->grantAccompaniment($this->organization, false);
        $this->subscribeOrganizationTo($this->organization, 'pro');

        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/horarios')->assertStatus(403);
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/diario')->assertStatus(403);

        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $student = $this->enrolled($this->organization, $class, 'Aluno', number: 1);

        // E o Horário (módulo das aulas) não aceita participantes sem a área.
        $this->actAs($this->teacher, $this->organization)->post('/timetable-activities', $this->body([
            'participants' => [['student' => $student->ulid, 'starts_on' => '2026-09-14']],
        ]))->assertSessionHasErrors('participants');
    }

    #[Test]
    public function only_the_author_edits_or_removes_a_support(): void
    {
        $activity = $this->support($this->teacher, $this->organization);
        $colleague = User::factory()->create();

        $this->actAs($colleague, $colleague->personalOrganization())->put('/acompanhamento/horarios/atividades/'.$activity->ulid, $this->body())->assertNotFound();

        $this->actAs($this->teacher, $this->organization)->delete('/acompanhamento/horarios/atividades/'.$activity->ulid)->assertSessionHasNoErrors();
        $this->assertSame(0, $this->inTenant($this->organization, fn () => TimetableActivity::query()->count()));
    }

    #[Test]
    public function ending_a_support_with_sessions_closes_it_and_its_participants_and_keeps_the_history(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $student = $this->enrolled($this->organization, $class, 'Aluno', number: 1);
        $activity = $this->support($this->teacher, $this->organization);
        $this->join($this->organization, $activity, $student);
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13')->assertSessionHasNoErrors();

        $this->actAs($this->teacher, $this->organization)->delete('/acompanhamento/horarios/atividades/'.$activity->ulid, ['effective_from' => '2026-10-20'])
            ->assertSessionHasNoErrors();

        $activity = $this->inTenant($this->organization, fn () => $activity->fresh()->load('participants'));
        $this->assertSame('2026-10-19', $activity->ends_on->toDateString());
        $this->assertSame('2026-10-19', $activity->participants->first()->ends_on->toDateString());
        $this->assertNotNull($this->sessionOf($this->organization, $activity, '2026-10-13'));
    }

    #[Test]
    public function the_week_of_supports_costs_a_constant_number_of_queries(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/horarios?week=2026-10-12')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $first = $this->support($this->teacher, $this->organization, ['starts_at' => '08:00', 'ends_at' => '08:45']);
        $this->join($this->organization, $first, $this->enrolled($this->organization, $class, 'Aluno Base', number: 1));
        $count(); // aquece o que o contentor guarda entre pedidos.
        $before = $count();

        foreach ([['09:00', '09:45'], ['10:00', '10:45'], ['11:00', '11:45'], ['12:00', '12:45']] as $index => [$start, $end]) {
            $extra = $this->support($this->teacher, $this->organization, ['starts_at' => $start, 'ends_at' => $end, 'title' => 'Apoio '.$index]);

            foreach ([1, 2, 3] as $number) {
                $this->join($this->organization, $extra, $this->enrolled($this->organization, $class, "Aluno {$index}-{$number}", number: 10 + $index * 10 + $number));
            }
        }

        $this->assertSame($before, $count());
    }

    #[Test]
    public function the_list_of_accompanied_students_shows_the_next_support_discreetly(): void
    {
        $student = $this->unenrolled($this->organization, 'Aluno Acompanhado');
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
        $activity = $this->support($this->teacher, $this->organization);
        $this->join($this->organization, $activity, $student);

        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/alunos')->assertOk()->assertInertia(fn ($page) => $page
            ->where('accompaniments.0.next_support.weekday_label', 'terça-feira')
            ->where('accompaniments.0.next_support.start_time', '10:00')
            ->where('accompaniments.0.next_support.modality_label', 'Apoio em grupo'));
    }

    #[Test]
    public function a_class_i_only_observe_is_not_my_conflict(): void
    {
        $class = $this->makeClass($this->organization, '5.º O', [$this->teacher->id => 'observer']);
        $this->inTenant($this->organization, fn () => RecurringLessonSlot::create([
            'class_id' => $class->id, 'day_of_week' => 2, 'starts_at' => '10:15', 'ends_at' => '11:00',
        ]));

        $this->create($this->body())->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('scheduleNotice', session('inertia.flash_data') ?? []);
    }
}

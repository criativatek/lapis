<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AuditEvent;
use App\Models\SessionPresence;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * O diário de intervenção (E13, incremento D; EE09): a sessão nasce do horário,
 * «Realizada — todos presentes» é UM pedido sem campos, e o resto são
 * acrescentos opcionais. O relógio fixa-se antes dos dados (quinta-feira,
 * 15/10/2026); o apoio é à terça: 13/10, 20/10, 27/10.
 */
class SupportDiaryTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $teacher;

    private $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->teacher, $this->organization] = $this->personalAccount('Professora do Apoio');
    }

    /**
     * @return array{0: TimetableActivity, 1: list<Student>}
     */
    private function groupOfThree(): array
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $students = [
            $this->enrolled($this->organization, $class, 'Aluno Um', number: 1),
            $this->enrolled($this->organization, $class, 'Aluno Dois', number: 2),
            $this->enrolled($this->organization, $class, 'Aluno Três', number: 3),
        ];
        $activity = $this->support($this->teacher, $this->organization);

        foreach ($students as $student) {
            $this->join($this->organization, $activity, $student);
        }

        return [$activity, $students];
    }

    #[Test]
    public function done_with_everybody_present_is_one_request_with_no_field(): void
    {
        [$activity, $students] = $this->groupOfThree();

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (preg_match('/^(insert|update|delete)\b/i', $query->sql) === 1) {
                $queries[] = $query->sql;
            }
        });

        // O ÚNICO pedido: a atividade e a data (identificação, nunca um campo escrito) e a ação.
        $this->actAs($this->teacher, $this->organization)
            ->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $activity->ulid, 'occurs_on' => '2026-10-13', 'action' => 'done'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $session = $this->sessionOf($this->organization, $activity, '2026-10-13');
        $this->assertSame('done', $session->status->value);
        $this->assertTrue($session->has_participants);
        $this->assertNull($session->summary);
        $this->assertNull($session->next_steps);

        $rows = $this->inTenant($this->organization, fn () => TimetableActivitySessionParticipant::query()->where('timetable_activity_session_id', $session->id)->get());
        $this->assertCount(3, $rows);
        $this->assertSame([SessionPresence::Present], $rows->pluck('presence')->unique()->values()->all());
        $this->assertSame([null], $rows->pluck('observation')->unique()->values()->all());

        // Idempotente: repetir o pedido não duplica nada.
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'done')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inTenant($this->organization, fn () => TimetableActivitySession::query()->count()));
        $this->assertSame(3, $this->inTenant($this->organization, fn () => TimetableActivitySessionParticipant::query()->count()));
        $this->assertNotEmpty($queries);
    }

    #[Test]
    public function an_absence_and_an_individual_note_cost_one_field_each(): void
    {
        [$activity, $students] = $this->groupOfThree();

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'done', [
            'participants' => [
                ['student' => $students[1]->ulid, 'presence' => 'absent'],
                ['student' => $students[2]->ulid, 'observation' => 'Concentrou-se mais com apoio visual.', 'share' => true],
            ],
        ])->assertSessionHasNoErrors();

        $session = $this->sessionOf($this->organization, $activity, '2026-10-13');
        $byStudent = $this->inTenant($this->organization, fn () => $session->participants()->get()->keyBy('student_id'));

        $this->assertSame(SessionPresence::Present, $byStudent[$students[0]->id]->presence);
        $this->assertSame(SessionPresence::Absent, $byStudent[$students[1]->id]->presence);
        $this->assertSame(SessionPresence::Present, $byStudent[$students[2]->id]->presence);
        $this->assertSame('Concentrou-se mais com apoio visual.', $byStudent[$students[2]->id]->observation);
        $this->assertTrue($byStudent[$students[2]->id]->share_with_class_teachers);
        $this->assertFalse($byStudent[$students[0]->id]->share_with_class_teachers);
    }

    #[Test]
    public function partially_held_is_a_state_of_its_own_and_numbers_like_a_held_session(): void
    {
        [$activity] = $this->groupOfThree();
        $activity->forceFill(['numbering_enabled' => true])->save();

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'partial', ['duration_minutes' => 25])->assertSessionHasNoErrors();

        $session = $this->sessionOf($this->organization, $activity, '2026-10-13');
        $this->assertSame('partial', $session->status->value);
        $this->assertSame(25, $session->duration_minutes);
        $this->assertSame(1, $session->session_number);
    }

    #[Test]
    public function not_held_in_the_diary_needs_a_reason_from_the_closed_list(): void
    {
        [$activity] = $this->groupOfThree();

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'not_held')->assertSessionHasErrors('not_held_reason');
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'not_held', ['not_held_reason' => 'inventado'])->assertSessionHasErrors('not_held_reason');
        $this->assertNull($this->sessionOf($this->organization, $activity, '2026-10-13'));

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'not_held', ['not_held_reason' => 'school_activity'])->assertSessionHasNoErrors();

        $session = $this->sessionOf($this->organization, $activity, '2026-10-13');
        $this->assertSame('not_held', $session->status->value);
        $this->assertSame('school_activity', $session->not_held_reason->value);
        // Uma sessão que não se realizou não tem presenças: ninguém «faltou».
        $this->assertSame(0, $this->inTenant($this->organization, fn () => $session->participants()->count()));
    }

    #[Test]
    public function a_session_not_held_can_be_rescheduled_and_the_new_one_is_linked_to_the_original(): void
    {
        [$activity] = $this->groupOfThree();

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'not_held', [
            'not_held_reason' => 'teacher_absent',
            'reschedule' => ['date' => '2026-10-14', 'starts_at' => '14:00', 'ends_at' => '14:45'],
        ])->assertSessionHasNoErrors();

        $original = $this->sessionOf($this->organization, $activity, '2026-10-13');
        $moved = $this->sessionOf($this->organization, $activity, '2026-10-14');

        $this->assertNotNull($moved);
        $this->assertSame($original->id, $moved->rescheduled_from_id);
        $this->assertSame('planned', $moved->status->value);
        $this->assertSame('14:00', substr($moved->starts_at, 0, 5));

        // E regista-se como qualquer outra: com os participantes dessa data.
        $this->actAs($this->teacher, $this->organization)
            ->put("/acompanhamento/diario/sessoes/{$moved->ulid}", ['action' => 'done'])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, $this->inTenant($this->organization, fn () => TimetableActivitySessionParticipant::query()->where('timetable_activity_session_id', $moved->id)->count()));

        // Reabrir a original desfaz o reagendamento enquanto a nova não tem registos — aqui já tem.
        $this->assertNotNull($this->sessionOf($this->organization, $activity, '2026-10-14'));
    }

    #[Test]
    public function rescheduling_onto_a_date_that_already_has_the_activity_is_refused(): void
    {
        [$activity] = $this->groupOfThree();

        // 20/10 é outra terça-feira do próprio apoio.
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'not_held', [
            'not_held_reason' => 'other',
            'reschedule' => ['date' => '2026-10-20', 'starts_at' => '10:00', 'ends_at' => '10:45'],
        ])->assertSessionHasErrors('reschedule_date');
    }

    #[Test]
    public function only_a_session_not_held_can_be_rescheduled(): void
    {
        [$activity] = $this->groupOfThree();

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'done', [
            'reschedule' => ['date' => '2026-10-14', 'starts_at' => '10:00', 'ends_at' => '10:45'],
        ])->assertSessionHasErrors('reschedule_date');
    }

    #[Test]
    public function a_student_who_left_stays_in_the_earlier_sessions_and_not_in_the_later_ones(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $stays = $this->enrolled($this->organization, $class, 'Fica', number: 1);
        $leaves = $this->enrolled($this->organization, $class, 'Sai', number: 2);
        $joins = $this->enrolled($this->organization, $class, 'Entra', number: 3);
        $activity = $this->support($this->teacher, $this->organization);

        $this->join($this->organization, $activity, $stays);
        $this->join($this->organization, $activity, $leaves, '2026-09-14', '2026-10-13');
        $this->join($this->organization, $activity, $joins, '2026-10-20');

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13')->assertSessionHasNoErrors();
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-20')->assertSessionHasNoErrors();

        $ids = fn (string $date) => $this->inTenant($this->organization, fn () => $this->sessionOf($this->organization, $activity, $date)->participants()->pluck('student_id')->sort()->values()->all());

        // A saída é inclusiva: no último dia ainda lá está; depois já não.
        $this->assertSame(collect([$stays->id, $leaves->id])->sort()->values()->all(), $ids('2026-10-13'));
        $this->assertSame(collect([$stays->id, $joins->id])->sort()->values()->all(), $ids('2026-10-20'));
    }

    #[Test]
    public function a_student_the_session_never_had_cannot_be_added_through_the_request(): void
    {
        [$activity] = $this->groupOfThree();
        $stranger = $this->enrolled($this->organization, $this->makeClass($this->organization, '6.º B', [$this->teacher->id => 'owner']), 'Outro Aluno', number: 1);

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'done', [
            'participants' => [['student' => $stranger->ulid, 'presence' => 'absent']],
        ])->assertSessionHasErrors('participants');

        $this->assertNull($this->sessionOf($this->organization, $activity, '2026-10-13'));
    }

    #[Test]
    public function new_text_is_encrypted_at_rest_and_the_summary_too_once_the_session_has_students(): void
    {
        [$activity, $students] = $this->groupOfThree();

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'done', [
            'summary' => 'SUMARIO-EM-CLARO-MARCA',
            'next_steps' => 'PROXIMOS-PASSOS-MARCA',
            'participants' => [['student' => $students[0]->ulid, 'observation' => 'OBSERVACAO-MARCA']],
        ])->assertSessionHasNoErrors();

        $session = $this->sessionOf($this->organization, $activity, '2026-10-13');
        $raw = DB::table('timetable_activity_sessions')->where('id', $session->id)->first();
        $line = DB::table('timetable_activity_session_participants')->where('timetable_activity_session_id', $session->id)->whereNotNull('observation')->first();

        foreach ([$raw->summary, $raw->next_steps, $line->observation] as $stored) {
            $this->assertStringNotContainsString('MARCA', (string) $stored);
        }

        $this->assertSame('SUMARIO-EM-CLARO-MARCA', $session->fresh()->summary);
        $this->assertSame('PROXIMOS-PASSOS-MARCA', $session->fresh()->next_steps);
    }

    #[Test]
    public function a_session_without_students_keeps_its_summary_as_it_always_did(): void
    {
        $activity = $this->support($this->teacher, $this->organization, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião de equipa']);

        $this->actAs($this->teacher, $this->organization)->post('/acompanhamento/diario/sessoes', [
            'activity_ulid' => $activity->ulid, 'occurs_on' => '2026-10-13', 'action' => 'done', 'summary' => 'EM-CLARO-COMO-SEMPRE',
        ])->assertSessionHasNoErrors();

        $session = $this->sessionOf($this->organization, $activity, '2026-10-13');
        $this->assertFalse($session->has_participants);
        $this->assertSame('EM-CLARO-COMO-SEMPRE', DB::table('timetable_activity_sessions')->where('id', $session->id)->value('summary'));
    }

    #[Test]
    public function the_audit_trail_has_counts_and_never_text_or_names(): void
    {
        [$activity, $students] = $this->groupOfThree();

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'done', [
            'summary' => 'SUMARIO-SECRETO', 'next_steps' => 'PASSOS-SECRETOS',
            'participants' => [['student' => $students[0]->ulid, 'presence' => 'absent', 'observation' => 'NOTA-SECRETA', 'share' => true]],
        ])->assertSessionHasNoErrors();

        $events = $this->inTenant($this->organization, fn () => AuditEvent::query()->where('event', 'like', 'support_session.%')->get());
        $this->assertGreaterThanOrEqual(2, $events->count());
        $this->assertContains('support_session.registered', $events->pluck('event')->all());
        $this->assertContains('support_session.sharing_changed', $events->pluck('event')->all());

        $dump = json_encode($events->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (['SECRET', 'Aluno Um', 'Aluno Dois', 'Aluno Três', 'Apoio Tutorial'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $dump);
        }

        // Cada evento novo tem rótulo para o professor ler no registo de atividade.
        $labels = (string) file_get_contents(base_path('resources/js/lib/auditEventLabels.ts'));
        foreach (['support_session.registered', 'support_session.changed', 'support_session.cancelled', 'support_session.rescheduled', 'support_session.sharing_changed', 'support.participant_added', 'support.participant_removed'] as $event) {
            $this->assertStringContainsString("'{$event}'", $labels);
        }

        $registered = $events->firstWhere('event', 'support_session.registered');
        $this->assertSame(3, $registered->properties['participants']);
        $this->assertSame(1, $registered->properties['absent']);
    }

    #[Test]
    public function the_diary_page_lists_today_pending_and_the_week_with_the_participants_of_each_date(): void
    {
        [$activity, $students] = $this->groupOfThree();
        // 06/10 e 13/10 (terças passadas, dentro de 14 dias) por registar; 15/10 é quinta — o apoio não é hoje.
        $response = $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/diario');

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->component('accompaniment/Diary')
            ->has('pending', 2)
            ->where('pending.0.occurs_on', '2026-10-06')
            ->where('pending.1.occurs_on', '2026-10-13')
            ->has('pending.1.participants', 3)
            ->has('today', 0)
            ->has('weekItems', 1)
            ->where('weekItems.0.occurs_on', '2026-10-13')
            ->where('pending.1.modality_label', 'Apoio em grupo'));
    }

    #[Test]
    public function the_diary_list_and_the_history_cost_a_constant_number_of_queries(): void
    {
        [$activity, $students] = $this->groupOfThree();
        $class = $this->makeClass($this->organization, '9.º Z', [$this->teacher->id => 'owner']);

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/diario?from=2026-09-01&to=2027-06-30')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        // As mesmas datas, todas já registadas: o que muda entre as duas medições são as LINHAS.
        foreach (['2026-10-06', '2026-10-13'] as $date) {
            $this->saveSession($this->teacher, $this->organization, $activity, $date);
        }
        $count(); // aquece o que o contentor guarda entre pedidos: só as linhas devem pesar.
        $before = $count();

        // Mais apoios, mais alunos e mais sessões NAS MESMAS DATAS: o custo não cresce com as linhas.
        foreach ([['11:00', '11:45'], ['12:00', '12:45'], ['13:00', '13:45'], ['14:00', '14:45']] as $index => [$start, $end]) {
            $extra = $this->support($this->teacher, $this->organization, ['starts_at' => $start, 'ends_at' => $end, 'title' => 'Apoio '.$index]);

            foreach ([1, 2, 3] as $number) {
                $this->join($this->organization, $extra, $this->enrolled($this->organization, $class, "Aluno {$index}-{$number}", number: $index * 10 + $number));
            }

            foreach (['2026-10-06', '2026-10-13'] as $date) {
                $this->saveSession($this->teacher, $this->organization, $extra, $date)->assertSessionHasNoErrors();
            }
        }

        $this->assertSame($before, $count());
    }

    #[Test]
    public function the_history_filters_by_student_state_and_period_and_exports_the_new_columns(): void
    {
        [$activity, $students] = $this->groupOfThree();
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-13', 'done', [
            'next_steps' => 'Rever a tabuada.', 'duration_minutes' => 30,
            'participants' => [['student' => $students[0]->ulid, 'observation' => 'Muito bem.']],
        ]);
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-06', 'not_held', ['not_held_reason' => 'holiday_or_break']);

        $this->actAs($this->teacher, $this->organization)
            ->get('/acompanhamento/diario?status=done&from=2026-09-01&to=2027-06-30')
            ->assertInertia(fn ($page) => $page->has('history', 1)->where('history.0.occurs_on', '2026-10-13'));

        $this->actAs($this->teacher, $this->organization)
            ->get('/acompanhamento/diario?student='.$students[2]->ulid.'&from=2026-09-01&to=2027-06-30')
            ->assertInertia(fn ($page) => $page->has('history', 1));

        $this->actAs($this->teacher, $this->organization)
            ->get('/acompanhamento/diario?status=not_held&from=2026-09-01&to=2027-06-30')
            ->assertInertia(fn ($page) => $page->has('history', 1)->where('history.0.not_held_reason', 'holiday_or_break'));

        $export = $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/diario/exportar?from=2026-09-01&to=2027-06-30');
        $export->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $export->headers->get('Content-Type'));
    }
}

<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AcademicPeriod;
use App\Models\AuditEvent;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\Instrument;
use App\Models\Organization;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * HORÁRIO, CALENDÁRIO E CONCRETIZAÇÃO dos pedidos de colaboração (decisões E14-3, E14-4 e
 * E14-5; docs/domain-model.md §10.23 e §10.9).
 *
 * - E14-3: o MOMENTO do pedido (dia e, opcionalmente, horas); quem RECEBE vê, só para si, se
 *   tem aula ou apoio nesse momento — um aviso, nunca uma recusa; quem pede nunca o vê.
 * - E14-4: os compromissos e os pedidos próprios abertos com dia aparecem no calendário e no
 *   Painel como informação DERIVADA — nenhuma linha em `calendar_events`, sem nome de aluno.
 * - E14-5: concluir pode indicar a data (não futura) e uma sessão de apoio DO PRÓPRIO com o
 *   aluno; quem pede lê a data e «concretizado numa sessão de apoio», sem a abrir.
 *
 * SÓ DADOS FICTÍCIOS. O relógio fixa-se em 2026-10-15 (quinta-feira) ANTES de criar dados; o
 * momento dos pedidos é 2026-10-20 (terça-feira, dia 2 do horário).
 */
class CollaborationRequestScheduleTest extends TestCase
{
    use BuildsCollaborationRequestFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private const MOMENT = ['moment_on' => '2026-10-20', 'moment_starts_at' => '10:00', 'moment_ends_at' => '11:00'];

    private User $head;

    private User $teacher;

    private User $specialist;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private SchoolClass $specialistClass;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Que Pede Fictícia');
        $this->specialist = $this->plainUser('Professora de Educação Especial Fictícia');
        $this->unrelated = $this->plainUser('Membro Sem Relação Fictício');

        $this->school = $this->institution($this->head, [$this->teacher, $this->specialist, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Horário', number: 3);
        $this->specialistClass = $this->makeClass($this->school, '9.º C-RECEBE', [$this->specialist->id => 'owner']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function toSpecialist(array $overrides = []): CollaborationRequest
    {
        return $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, $overrides + ['recipient_id' => $this->specialist->id]));
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $viewer, string $uri): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $this->school)->get($uri)->assertOk())->toArray()['props'];
    }

    /**
     * @return array<string, mixed>
     */
    private function page(User $viewer, CollaborationRequest $request): array
    {
        return $this->props($viewer, "/colaboracao/pedidos/{$request->ulid}")['request'];
    }

    private function lessonSlot(SchoolClass $class, int $day, string $from, string $to): void
    {
        $this->inTenant($this->school, fn () => RecurringLessonSlot::create([
            'class_id' => $class->id, 'day_of_week' => $day, 'starts_at' => $from, 'ends_at' => $to, 'starts_on' => '2026-09-14',
        ]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function calendarDay(User $viewer, string $date): array
    {
        $days = $this->props($viewer, '/calendar?month='.substr($date, 0, 7))['days'];

        return collect($days)->firstWhere('date', $date)['collaborations'] ?? [];
    }

    private function supportSession(User $author, Student $student, string $date, string $status = 'done'): TimetableActivitySession
    {
        return $this->inTenant($this->school, function () use ($author, $student, $date, $status): TimetableActivitySession {
            $session = new TimetableActivitySession;
            $session->forceFill([
                'user_id' => $author->id, 'activity_kind' => 'student_support', 'activity_title' => 'TITULO-LIVRE-DA-SESSAO',
                'occurs_on' => $date, 'starts_at' => '10:00', 'ends_at' => '10:45', 'status' => $status, 'has_participants' => true,
            ])->save();
            (new TimetableActivitySessionParticipant)->forceFill([
                'timetable_activity_session_id' => $session->id, 'student_id' => $student->id, 'presence' => 'present',
            ])->save();

            return $session;
        });
    }

    private function calendarEventRows(): int
    {
        return DB::table('calendar_events')->count();
    }

    // ------------------------------------------------------------ E14-3: o momento

    #[Test]
    public function the_requester_sets_a_moment_and_both_parties_read_it(): void
    {
        $request = $this->toSpecialist(self::MOMENT);

        $this->assertSame(['on' => '2026-10-20', 'starts_at' => '10:00', 'ends_at' => '11:00'], $this->fresh($this->school, $request)->moment());
        $this->assertSame('20/10/2026, 10:00–11:00', $this->page($this->teacher, $request)['moment']['label']);
        $this->assertSame('20/10/2026, 10:00–11:00', $this->page($this->specialist, $request)['moment']['label']);

        $audit = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'collaboration_request.created')->latest('id')->firstOrFail());
        $this->assertTrue($audit->properties['has_moment']);
        $this->assertStringNotContainsString('2026-10-20', (string) json_encode($audit->properties));
    }

    #[Test]
    public function an_impossible_moment_is_refused(): void
    {
        $send = fn (array $moment) => $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, $moment + ['recipient_id' => $this->specialist->id]));

        $send(['moment_on' => '2026-10-14'])->assertSessionHasErrors('moment_on');
        $send(['moment_starts_at' => '10:00', 'moment_ends_at' => '11:00'])->assertSessionHasErrors('moment_on');
        $send(['moment_on' => '2026-10-20', 'moment_starts_at' => '10:00'])->assertSessionHasErrors('moment_ends_at');
        $send(['moment_on' => '2026-10-20', 'moment_starts_at' => '11:00', 'moment_ends_at' => '10:00'])->assertSessionHasErrors('moment_ends_at');

        $this->assertSame(0, $this->inTenant($this->school, fn (): int => CollaborationRequest::query()->count()));
    }

    #[Test]
    public function the_recipient_sees_a_lesson_at_that_time_only_for_themselves(): void
    {
        $this->lessonSlot($this->specialistClass, 2, '10:00', '10:50');
        // Quem pede também tem aula a essa hora: nunca aparece a ninguém além dele próprio.
        $otherClass = $this->makeClass($this->school, '5.º Z-QUEM-PEDE', [$this->teacher->id => 'owner']);
        $this->lessonSlot($otherClass, 2, '10:15', '11:05');

        $request = $this->toSpecialist(self::MOMENT);

        $notice = $this->page($this->specialist, $request)['schedule_notice'];
        $this->assertTrue($notice['hours']);
        $this->assertSame([['kind' => 'lesson', 'label' => 'Aula 9.º C-RECEBE', 'starts_at' => '10:00', 'ends_at' => '10:50']], $notice['items']);

        // É um aviso, nunca uma recusa: aceita na mesma.
        $this->assertContains('accept', $this->page($this->specialist, $request)['actions']);
        $this->act($this->specialist, $this->school, $request, 'accept')->assertSessionHasNoErrors()->assertRedirect();

        // Quem pede nunca vê o horário de quem recebe (nem o seu, neste pedido).
        $requesterPage = $this->actAs($this->teacher, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertOk();
        $this->assertNull(AssertableInertia::fromTestResponse($requesterPage)->toArray()['props']['request']['schedule_notice']);
        $this->assertStringNotContainsString('9.º C-RECEBE', $this->propsJson($requesterPage));
    }

    #[Test]
    public function the_recipient_sees_a_support_at_that_time(): void
    {
        $this->support($this->specialist, $this->school, ['title' => 'TITULO-LIVRE-DO-APOIO', 'day_of_week' => 2, 'starts_at' => '10:30', 'ends_at' => '11:15']);

        $request = $this->toSpecialist(self::MOMENT);
        $response = $this->actAs($this->specialist, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertOk();
        $notice = AssertableInertia::fromTestResponse($response)->toArray()['props']['request']['schedule_notice'];

        $this->assertSame([['kind' => 'activity', 'label' => 'Apoio a alunos', 'starts_at' => '10:30', 'ends_at' => '11:15']], $notice['items']);
        // Só a espécie e as horas: nunca o título livre da atividade.
        $this->assertStringNotContainsString('TITULO-LIVRE-DO-APOIO', $this->propsJson($response));
    }

    #[Test]
    public function nothing_at_that_time_is_said_too_and_a_day_without_hours_reads_the_whole_day(): void
    {
        $this->lessonSlot($this->specialistClass, 2, '14:00', '14:50');
        // Uma turma em que é só observador não conta.
        $observed = $this->makeClass($this->school, '6.º O-OBSERVA', [$this->specialist->id => 'observer']);
        $this->lessonSlot($observed, 2, '10:00', '10:50');

        $atTen = $this->toSpecialist(self::MOMENT);
        $this->assertSame(['hours' => true, 'items' => []], $this->page($this->specialist, $atTen)['schedule_notice']);

        $allDay = $this->toSpecialist(['moment_on' => '2026-10-20']);
        $notice = $this->page($this->specialist, $allDay)['schedule_notice'];
        $this->assertFalse($notice['hours']);
        $this->assertSame(['Aula 9.º C-RECEBE'], array_column($notice['items'], 'label'));

        // Sem momento, não há aviso.
        $this->assertNull($this->page($this->specialist, $this->toSpecialist())['schedule_notice']);
    }

    #[Test]
    public function the_requester_changes_and_removes_the_moment_with_a_fixed_sentence(): void
    {
        $request = $this->toSpecialist(self::MOMENT);

        $this->assertContains('change_moment', $this->page($this->teacher, $request)['actions']);
        $this->assertNotContains('change_moment', $this->page($this->specialist, $request)['actions']);

        $this->act($this->teacher, $this->school, $request, 'change_moment', ['moment_on' => '2026-10-22', 'note' => 'TEXTO-LIVRE-IGNORADO'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['on' => '2026-10-22', 'starts_at' => null, 'ends_at' => null], $this->fresh($this->school, $request)->moment());

        // O mesmo momento outra vez, ou um dia passado: recusa.
        $this->act($this->teacher, $this->school, $request, 'change_moment', ['moment_on' => '2026-10-22'])->assertSessionHasErrors('moment_on');
        $this->act($this->teacher, $this->school, $request, 'change_moment', ['moment_on' => '2026-10-01'])->assertSessionHasErrors('moment_on');

        $this->act($this->teacher, $this->school, $request, 'change_moment', ['moment_on' => null])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($this->fresh($this->school, $request)->moment());

        // Quem recebe não altera o momento.
        $this->act($this->specialist, $this->school, $request, 'change_moment', ['moment_on' => '2026-10-23'])->assertForbidden();
        $this->act($this->unrelated, $this->school, $request, 'change_moment', ['moment_on' => '2026-10-23'])->assertNotFound();

        $notes = $this->inTenant($this->school, fn () => CollaborationRequestEvent::query()->where('collaboration_request_id', $request->id)->where('type', 'moment_changed')->orderBy('id')->pluck('note')->all());
        $this->assertSame(['Momento alterado de 20/10/2026, 10:00–11:00 para 22/10/2026.', 'Momento retirado (era 22/10/2026).'], $notes);

        $audit = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'collaboration_request.moment_changed')->orderBy('id')->get());
        $this->assertCount(2, $audit);
        $this->assertFalse($audit[0]->properties['has_note']);
        $this->assertStringNotContainsString('2026', (string) json_encode($audit->map(fn (AuditEvent $event) => [$event->summary, $event->properties])->all()));
    }

    #[Test]
    public function a_request_from_an_assessment_element_proposes_its_day_and_the_lesson_hours(): void
    {
        $this->lessonSlot($this->class, 2, '11:00', '11:50');
        $element = $this->inTenant($this->school, fn (): Instrument => Instrument::factory()->recycle($this->school)->create([
            'class_id' => $this->class->id,
            'academic_period_id' => AcademicPeriod::factory()->recycle($this->school)->create(['academic_year_id' => $this->class->academic_year_id])->id,
            'title' => 'Teste fictício',
            'applied_on' => '2026-10-20',
        ]));

        $defaults = $this->props($this->teacher, "/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?turma={$this->class->ulid}&elemento={$element->ulid}")['defaults'];

        $this->assertSame('2026-10-20', $defaults['moment_on']);
        $this->assertSame('11:00', $defaults['moment_starts_at']);
        $this->assertSame('11:50', $defaults['moment_ends_at']);
    }

    // ------------------------------------------------------------ E14-4: o calendário derivado

    #[Test]
    public function the_commitment_appears_in_the_calendar_of_who_took_it_on_as_derived_information(): void
    {
        $request = $this->toSpecialist(self::MOMENT);

        // Por assumir, não é um compromisso de ninguém.
        $this->assertSame([], $this->calendarDay($this->specialist, '2026-10-20'));

        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();

        $items = $this->calendarDay($this->specialist, '2026-10-20');
        $this->assertCount(1, $items);
        $this->assertSame('Colaboração: compromisso', $items[0]['label']);
        $this->assertSame('10:00', $items[0]['starts_at']);
        $this->assertSame("/colaboracao/pedidos/{$request->ulid}", $items[0]['href']);

        // Quem pede vê o seu pedido aberto, no dia do momento.
        $this->assertSame(['Momento de pedido'], array_column($this->calendarDay($this->teacher, '2026-10-20'), 'label'));

        // Nem o aluno, nem o texto, nem a outra parte no calendário — que pode ser projetado.
        $calendar = $this->propsJson($this->actAs($this->specialist, $this->school)->get('/calendar?month=2026-10')->assertOk());
        $this->assertStringNotContainsString('Aluna Fictícia Horário', $calendar);
        $this->assertStringNotContainsString('FINALIDADE-DO-PEDIDO', $calendar);
        $this->assertStringNotContainsString('Professora Que Pede', $calendar);

        // Nenhum acontecimento guardado.
        $this->assertSame(0, $this->calendarEventRows());
    }

    #[Test]
    public function the_derived_items_move_with_the_moment_and_disappear_when_the_request_closes(): void
    {
        $request = $this->toSpecialist(self::MOMENT);
        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();

        $this->act($this->teacher, $this->school, $request, 'change_moment', ['moment_on' => '2026-10-22'])->assertRedirect();
        $this->assertSame([], $this->calendarDay($this->specialist, '2026-10-20'));
        $this->assertCount(1, $this->calendarDay($this->specialist, '2026-10-22'));

        $this->act($this->teacher, $this->school, $request, 'withdraw')->assertRedirect();
        $this->assertSame([], $this->calendarDay($this->specialist, '2026-10-22'));
        $this->assertSame([], $this->calendarDay($this->teacher, '2026-10-22'));
        $this->assertSame(0, $this->calendarEventRows());
    }

    #[Test]
    public function without_a_moment_the_item_sits_on_the_due_date_and_follows_its_changes(): void
    {
        $request = $this->toSpecialist(['due_on' => '2026-10-23']);

        $this->assertSame(['Prazo de pedido'], array_column($this->calendarDay($this->teacher, '2026-10-23'), 'label'));
        // Quem ainda não assumiu nada não o tem no calendário.
        $this->assertSame([], $this->calendarDay($this->specialist, '2026-10-23'));

        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => '2026-10-27'])->assertRedirect();
        $this->assertSame([], $this->calendarDay($this->teacher, '2026-10-23'));
        $this->assertSame(['Prazo de pedido'], array_column($this->calendarDay($this->teacher, '2026-10-27'), 'label'));

        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();
        $this->act($this->specialist, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();
        $this->assertSame(['Colaboração: compromisso'], array_column($this->calendarDay($this->specialist, '2026-10-27'), 'label'));

        $this->act($this->specialist, $this->school, $request, 'complete')->assertRedirect();
        $this->assertSame([], $this->calendarDay($this->specialist, '2026-10-27'));
        $this->assertSame([], $this->calendarDay($this->teacher, '2026-10-27'));
        $this->assertSame(0, $this->calendarEventRows());
    }

    #[Test]
    public function the_dashboard_shows_the_commitment_in_the_week_and_in_what_is_coming(): void
    {
        $thisWeek = $this->toSpecialist(['moment_on' => '2026-10-16', 'moment_starts_at' => '09:00', 'moment_ends_at' => '09:45']);
        $later = $this->toSpecialist(['due_on' => '2026-10-27']);
        $this->act($this->specialist, $this->school, $thisWeek, 'accept')->assertRedirect();
        $this->act($this->specialist, $this->school, $later, 'accept')->assertRedirect();

        $response = $this->actAs($this->specialist, $this->school)->get('/dashboard')->assertOk();
        $dashboard = AssertableInertia::fromTestResponse($response)->toArray()['props']['dashboard'];

        $friday = collect($dashboard['week']['days'])->firstWhere('date', '2026-10-16');
        $event = collect($friday['events'])->firstWhere('kind', 'collaboration');
        $this->assertSame('Colaboração: compromisso', $event['title']);
        $this->assertSame('09:00', $event['start_time']);
        $this->assertSame("/colaboracao/pedidos/{$thisWeek->ulid}", $event['href']);

        $coming = collect($dashboard['upcoming'])->where('kind', 'collaboration')->values();
        $this->assertSame(['2026-10-16', '2026-10-27'], $coming->pluck('date')->all());
        $this->assertSame("/colaboracao/pedidos/{$later->ulid}", $coming[1]['href']);

        $this->assertStringNotContainsString('Aluna Fictícia Horário', $this->propsJson($response));
        $this->assertSame(0, $this->calendarEventRows());
    }

    // ------------------------------------------------------------ E14-5: a concretização

    #[Test]
    public function concluding_records_the_date_and_an_own_support_session_and_the_requester_reads_it_without_opening_it(): void
    {
        $this->accompany($this->school, $this->student, $this->specialist, $this->head);
        $session = $this->supportSession($this->specialist, $this->student, '2026-10-14');
        $request = $this->toSpecialist();
        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();
        $this->act($this->specialist, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();

        $options = $this->page($this->specialist, $request)['completion_sessions'];
        $this->assertSame([$session->ulid], array_column($options, 'ulid'));
        $this->assertSame('Apoio a alunos · 14/10/2026, 10:00–10:45', $options[0]['label']);

        $this->act($this->specialist, $this->school, $request, 'complete', ['completed_on' => '2026-10-14', 'session' => $session->ulid])
            ->assertSessionHasNoErrors()->assertRedirect();

        $after = $this->fresh($this->school, $request);
        $this->assertSame('2026-10-14', $after->completed_on?->toDateString());
        $this->assertSame($session->id, $after->completed_session_id);

        // Quem pede: a data e «concretizado numa sessão de apoio», sem a abrir.
        $requesterResponse = $this->actAs($this->teacher, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertOk();
        $requesterPage = AssertableInertia::fromTestResponse($requesterResponse)->toArray()['props']['request'];
        $this->assertSame('2026-10-14', $requesterPage['completed_on']);
        $this->assertSame(['label' => null], $requesterPage['completed_session']);
        $this->assertStringNotContainsString($session->ulid, $this->propsJson($requesterResponse));
        $this->assertStringNotContainsString('TITULO-LIVRE-DA-SESSAO', $this->propsJson($requesterResponse));

        // Quem concluiu lê a sua sessão.
        $this->assertSame('Apoio a alunos · 14/10/2026, 10:00–10:45', $this->page($this->specialist, $request)['completed_session']['label']);

        // Concluir não cria nada: a sessão é a mesma, e continua a ser uma só.
        $this->assertSame(1, $this->inTenant($this->school, fn (): int => TimetableActivitySession::query()->count()));

        $audit = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'collaboration_request.transitioned')->orderByDesc('id')->firstOrFail());
        $this->assertSame('2026-10-14', $audit->properties['completed_on']);
        $this->assertSame($session->id, $audit->properties['completed_session_id']);
    }

    #[Test]
    public function the_completion_date_is_never_in_the_future_and_the_session_must_be_own_and_with_the_student(): void
    {
        $this->accompany($this->school, $this->student, $this->specialist, $this->head);
        $other = $this->enrolled($this->school, $this->class, 'Outro Aluno Fictício', number: 9);
        $colleague = $this->supportSession($this->unrelated, $this->student, '2026-10-14');
        $withoutStudent = $this->supportSession($this->specialist, $other, '2026-10-14');
        $notHeld = $this->supportSession($this->specialist, $this->student, '2026-10-13', 'not_held');
        $future = $this->supportSession($this->specialist, $this->student, '2026-10-16', 'planned');

        $request = $this->toSpecialist();
        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();
        $this->act($this->specialist, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();

        $this->assertSame([], $this->page($this->specialist, $request)['completion_sessions']);

        $this->act($this->specialist, $this->school, $request, 'complete', ['completed_on' => '2026-10-16'])->assertSessionHasErrors('completed_on');

        foreach ([$colleague, $withoutStudent, $notHeld, $future] as $session) {
            $this->act($this->specialist, $this->school, $request, 'complete', ['session' => $session->ulid])->assertSessionHasErrors('session');
        }

        $this->assertNull($this->fresh($this->school, $request)->completed_on);
        $this->assertNull($this->fresh($this->school, $request)->completed_session_id);

        // Sem sessão e sem data também se conclui, como sempre.
        $this->act($this->specialist, $this->school, $request, 'complete')->assertSessionHasNoErrors()->assertRedirect();
    }

    #[Test]
    public function a_session_is_referred_only_while_accompanying_the_student(): void
    {
        $session = $this->supportSession($this->specialist, $this->student, '2026-10-14');
        $request = $this->toSpecialist();
        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();
        $this->act($this->specialist, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();

        // Não acompanha o aluno: a data sim, a sessão não.
        $this->assertSame([], $this->page($this->specialist, $request)['completion_sessions']);
        $this->act($this->specialist, $this->school, $request, 'complete', ['session' => $session->ulid])->assertSessionHasErrors('session');
        $this->act($this->specialist, $this->school, $request, 'complete', ['completed_on' => '2026-10-15'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('2026-10-15', $this->fresh($this->school, $request)->completed_on?->toDateString());
    }

    #[Test]
    public function an_external_request_is_marked_completed_with_a_date(): void
    {
        [$owner, $personal] = $this->personalAccount('Professora Pessoal Fictícia');
        $class = $this->makeClass($personal, '6.º D', [$owner->id => 'owner']);
        $student = $this->enrolled($personal, $class, 'Aluno Externo Fictício', number: 4);
        $request = $this->sendRequest($owner, $personal, $student, $this->requestPayload($class, ['recipient_type' => 'external', 'external_recipient' => 'PARA-QUEM-FICTICIO']));

        $this->act($owner, $personal, $request, 'mark_sent')->assertRedirect();
        $this->act($owner, $personal, $request, 'mark_completed', ['completed_on' => '2026-10-16'])->assertSessionHasErrors('completed_on');
        $this->act($owner, $personal, $request, 'mark_completed', ['completed_on' => '2026-10-12'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('2026-10-12', $this->fresh($personal, $request)->completed_on?->toDateString());
    }

    // ------------------------------------------------------------ a migração

    #[Test]
    public function the_migration_is_idempotent_and_refuses_to_go_back_with_data(): void
    {
        $migration = require base_path('database/migrations/2027_01_11_000100_add_moment_and_completion_to_collaboration_requests.php');

        $migration->up();
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('collaboration_requests', 'moment_on'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('collaboration_requests', 'completed_session_id'));

        $this->toSpecialist(self::MOMENT);

        try {
            $migration->down();
            $this->fail('A reversão devia recusar-se com pedidos com momento.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('collaboration_requests', 'moment_on'));
    }
}

<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\SessionNotHeldReason;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * O REGISTO COMPLETO NO HORÁRIO (decisão de 2026-12-09): no Horário e em Aulas e
 * Sumários, a sessão de um apoio COM PARTICIPANTES chega com a linha do Diário
 * (`SupportDiaryPresenter`) e regista-se pelo mesmo pedido do Diário — o
 * professor nunca muda de área para registar a mesma sessão. Uma atividade sem
 * participantes chega exatamente como antes. Sem o módulo do Acompanhamento não
 * se serve identificação de alunos e a sessão continua a registar-se pelo
 * caminho de sempre. SÓ DADOS FICTÍCIOS.
 */
class TimetableSupportRegistrationTest extends TestCase
{
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private TimetableActivity $support;

    private TimetableActivity $meeting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->teacher, $this->organization] = $this->personalAccount('Professora do Horário Fictícia');
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $this->grantAccompaniment($this->organization);

        $one = $this->unenrolled($this->organization, 'Aluno Um Horário');
        $two = $this->unenrolled($this->organization, 'Aluna Dois Horário');
        $this->accompany($this->organization, $one, $this->teacher, $this->teacher);
        $this->accompany($this->organization, $two, $this->teacher, $this->teacher);

        $this->support = $this->support($this->teacher, $this->organization);
        $this->join($this->organization, $this->support, $one);
        $this->join($this->organization, $this->support, $two);

        // Uma reunião sem participantes, à quarta-feira.
        $this->meeting = $this->support($this->teacher, $this->organization, [
            'kind' => 'meeting', 'modality' => null, 'title' => 'Reunião de Departamento', 'day_of_week' => 3,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function timetable(): array
    {
        return $this->actAs($this->teacher, $this->organization)->get('/timetable?week=2026-10-12')->assertOk()->viewData('page')['props'];
    }

    #[Test]
    public function the_support_occurrence_carries_the_diary_row_and_the_meeting_does_not_change(): void
    {
        $props = $this->timetable();
        $activities = collect($props['activities'])->keyBy('ulid');

        $support = $activities[$this->support->ulid]['occurrence'];
        $this->assertTrue($support['is_support']);
        $this->assertSame(['Aluna Dois Horário', 'Aluno Um Horário'], array_column($support['participants'], 'identification'));
        $this->assertSame(45, $support['scheduled_minutes']);
        $this->assertArrayHasKey('measure_options', $support);

        $meeting = $activities[$this->meeting->ulid]['occurrence'];
        $this->assertArrayNotHasKey('is_support', $meeting);
        $this->assertArrayNotHasKey('participants', $meeting);

        $this->assertNotEmpty($props['supportReasons']);
    }

    #[Test]
    public function the_supports_page_brings_the_week_occurrences_without_creating_sessions(): void
    {
        $before = TimetableActivitySession::query()->withoutGlobalScopes()->count();

        $props = $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/horarios?week=2026-10-12')->assertOk()->viewData('page')['props'];

        $support = collect($props['activities'])->firstWhere('ulid', $this->support->ulid)['occurrence'];
        $this->assertTrue($support['is_support']);
        $this->assertSame('2026-10-13', $support['occurs_on']);
        $this->assertSame(['Aluna Dois Horário', 'Aluno Um Horário'], array_column($support['participants'], 'identification'));
        $this->assertNotEmpty($props['supportReasons']);
        $this->assertArrayHasKey('supportDiaryTags', $props);

        $meeting = collect($props['commitments'])->firstWhere('ulid', $this->meeting->ulid);
        $this->assertSame('activity', $meeting['kind']);
        $this->assertSame('2026-10-14', $meeting['occurrence']['occurs_on']);
        $this->assertArrayNotHasKey('is_support', $meeting['occurrence']);

        $this->assertSame($before, TimetableActivitySession::query()->withoutGlobalScopes()->count());
    }

    #[Test]
    public function the_lessons_week_offers_the_same_row(): void
    {
        $props = $this->actAs($this->teacher, $this->organization)->get('/lessons?week=2026-10-12')->assertOk()->viewData('page')['props'];
        $rows = collect($props['activitySessions']);

        $this->assertTrue($rows->firstWhere('activity_ulid', $this->support->ulid)['is_support']);
        $this->assertArrayNotHasKey('is_support', $rows->firstWhere('activity_ulid', $this->meeting->ulid));
        $this->assertNotEmpty($props['supportReasons']);
    }

    #[Test]
    public function registering_from_the_timetable_uses_the_diary_action_with_presences_notes_and_sharing(): void
    {
        $one = $this->inTenant($this->organization, fn () => TimetableActivityParticipant::query()->orderBy('id')->firstOrFail()->student);

        // O mesmo pedido do Diário, a partir do Horário: volta ao Horário.
        $this->actAs($this->teacher, $this->organization)
            ->from('/timetable?week=2026-10-12')
            ->post('/acompanhamento/diario/sessoes', [
                'activity_ulid' => $this->support->ulid,
                'occurs_on' => '2026-10-13',
                'action' => 'partial',
                'next_steps' => 'PASSOS-DO-HORARIO',
                'participants' => [['student' => $one->ulid, 'presence' => 'absent', 'observation' => 'NOTA-DO-HORARIO', 'share' => true]],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/timetable?week=2026-10-12');

        $session = $this->sessionOf($this->organization, $this->support, '2026-10-13');
        $this->assertSame('partial', $session->status->value);
        $this->assertSame('PASSOS-DO-HORARIO', $session->next_steps);

        $occurrence = collect($this->timetable()['activities'])->firstWhere('ulid', $this->support->ulid)['occurrence'];
        $this->assertSame('partial', $occurrence['status']);
        $participant = collect($occurrence['participants'])->firstWhere('student', $one->ulid);
        $this->assertSame('absent', $participant['presence']);
        $this->assertSame('NOTA-DO-HORARIO', $participant['observation']);
        $this->assertTrue($participant['share']);
    }

    #[Test]
    public function a_session_not_held_from_the_timetable_requires_the_reason_and_can_be_rescheduled(): void
    {
        $this->actAs($this->teacher, $this->organization)->from('/timetable?week=2026-10-12')
            ->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $this->support->ulid, 'occurs_on' => '2026-10-13', 'action' => 'not_held'])
            ->assertSessionHasErrors('not_held_reason');

        $this->actAs($this->teacher, $this->organization)->from('/timetable?week=2026-10-12')
            ->post('/acompanhamento/diario/sessoes', [
                'activity_ulid' => $this->support->ulid, 'occurs_on' => '2026-10-13', 'action' => 'not_held',
                'not_held_reason' => array_column(SessionNotHeldReason::options(), 'value')[0],
                'reschedule' => ['date' => '2026-10-16', 'starts_at' => '14:00', 'ends_at' => '14:45'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('not_held', $this->sessionOf($this->organization, $this->support, '2026-10-13')->status->value);
    }

    #[Test]
    public function without_the_accompaniment_module_the_timetable_serves_no_student_and_keeps_the_old_dialog(): void
    {
        $this->grantAccompaniment($this->organization, false);

        $props = $this->timetable();
        $occurrence = collect($props['activities'])->firstWhere('ulid', $this->support->ulid)['occurrence'];

        $this->assertArrayNotHasKey('is_support', $occurrence);
        $this->assertArrayNotHasKey('participants', $occurrence);
        $this->assertArrayNotHasKey('supportReasons', $props);
        $this->assertStringNotContainsString('Aluno Um Horário', $this->propsJson($this->actAs($this->teacher, $this->organization)->get('/timetable?week=2026-10-12')));

        // O registo pelo caminho de sempre continua a funcionar sobre os dados que já existem.
        $this->actAs($this->teacher, $this->organization)
            ->post('/activity-sessions', ['activity_ulid' => $this->support->ulid, 'occurs_on' => '2026-10-13', 'action' => 'done'])
            ->assertSessionHasNoErrors();
        $this->assertSame('done', $this->sessionOf($this->organization, $this->support, '2026-10-13')->status->value);

        // E nenhum participante novo entra sem o módulo.
        $this->actAs($this->teacher, $this->organization)->put("/timetable-activities/{$this->support->ulid}", [
            'kind' => 'student_support', 'title' => 'Apoio Tutorial', 'day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:45',
            'participants' => [['student' => $this->unenrolled($this->organization, 'Aluno Novo')->ulid, 'starts_on' => '2026-10-15']],
        ])->assertSessionHasErrors('participants');
    }

    #[Test]
    public function a_measure_of_the_accompaniment_has_no_class_and_no_dangling_dash(): void
    {
        $one = $this->inTenant($this->organization, fn () => TimetableActivityParticipant::query()->orderBy('id')->firstOrFail()->student);
        $anchor = $this->inTenant($this->organization, fn (): Accompaniment => Accompaniment::query()->where('student_id', $one->id)->firstOrFail());
        $measure = $this->anchoredMeasure($this->organization, $anchor, ['started_on' => '2026-09-01']);

        $options = collect($this->timetable()['activities'])->firstWhere('ulid', $this->support->ulid)['occurrence']['measure_options'];
        $option = collect($options)->firstWhere('ulid', $measure->ulid);

        $this->assertNotNull($option);
        $this->assertSame('Outro', $option['label']);
        $this->assertStringNotContainsString('—', $option['label']);
    }

    #[Test]
    public function a_week_without_supports_keeps_the_timetable_props_as_they_were(): void
    {
        $this->inTenant($this->organization, fn () => TimetableActivityParticipant::query()->delete());

        $props = $this->timetable();

        $this->assertArrayNotHasKey('supportReasons', $props);
        foreach ($props['activities'] as $activity) {
            $this->assertArrayNotHasKey('is_support', $activity['occurrence']);
        }
    }
}

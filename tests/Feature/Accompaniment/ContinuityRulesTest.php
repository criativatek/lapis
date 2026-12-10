<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\AuditEvent;
use App\Models\GoalStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\SupportHandover;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * REGRAS DE CONTINUIDADE aprovadas pelo responsável do produto (E13, EE19; docs/domain-model.md
 * §10.19): objetivos «Por rever» quando um acompanhamento termina, «Adequada em parte» como
 * estratégia potencialmente útil, a escolha dos apoios que passam numa reatribuição e a
 * competência de reatribuir num só sítio. SÓ DADOS FICTÍCIOS.
 *
 * O cenário: a profissional ANTERIOR acompanha o aluno desde setembro, com objetivos (dois em
 * curso, um alcançado) e dois apoios no seu horário (um individual, um de grupo com outro aluno);
 * uma colega tem outro apoio com o mesmo aluno. Hoje é 15 de outubro de 2026.
 */
class ContinuityRulesTest extends TestCase
{
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $head;

    private User $former;

    private User $newcomer;

    private User $colleague;

    private User $classTeacher;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Student $otherStudent;

    private Accompaniment $live;

    private StudentGoal $sharedGoal;

    private StudentGoal $privateGoal;

    private StudentGoal $achievedGoal;

    private TimetableActivity $individual;

    private TimetableActivity $group;

    private TimetableActivity $colleagueSupport;

    private TimetableActivityParticipant $inIndividual;

    private TimetableActivityParticipant $inGroup;

    private TimetableActivityParticipant $otherInGroup;

    private TimetableActivityParticipant $inColleagueSupport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia Regras');
        $this->former = $this->plainUser('Profissional Anterior Fictícia Regras');
        $this->newcomer = $this->plainUser('Profissional Nova Fictícia Regras');
        $this->colleague = $this->plainUser('Colega Do Apoio Fictícia');
        $this->classTeacher = $this->plainUser('Professor Da Turma Fictício Regras');

        $this->school = $this->institution($this->head, [$this->former, $this->newcomer, $this->colleague, $this->classTeacher]);
        $this->class = $this->makeClass($this->school, '6.º B', [$this->classTeacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Regras', number: 3);
        $this->otherStudent = $this->enrolled($this->school, $this->class, 'Outro Aluno Fictício Regras', number: 4);

        $this->live = $this->accompany($this->school, $this->student, $this->former, $this->head, [
            'responsibility' => AccompanimentResponsibility::Consultation,
            'starts_on' => '2026-09-14',
            'purpose' => 'FINALIDADE-ANTERIOR-REGRAS',
        ]);
        $this->accompany($this->school, $this->otherStudent, $this->former, $this->head, ['starts_on' => '2026-09-14']);
        $this->accompany($this->school, $this->student, $this->colleague, $this->head, ['starts_on' => '2026-09-14']);

        $this->sharedGoal = $this->goalOn($this->school, $this->live, null, ['description' => 'OBJETIVO-PARTILHADO-EM-CURSO', 'share_with_class_teachers' => true]);
        $this->privateGoal = $this->goalOn($this->school, $this->live, null, ['description' => 'OBJETIVO-PRIVADO-EM-CURSO']);
        $this->achievedGoal = $this->goalOn($this->school, $this->live, null, ['description' => 'OBJETIVO-ALCANCADO', 'status' => GoalStatus::Achieved]);

        $this->individual = $this->support($this->former, $this->school, [
            'modality' => 'individual_support', 'title' => 'APOIO-INDIVIDUAL-TITULO', 'location' => 'SALA-PRIVADA-12', 'day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:45',
        ]);
        $this->group = $this->support($this->former, $this->school, [
            'modality' => 'group_support', 'title' => 'APOIO-GRUPO-TITULO', 'day_of_week' => 4, 'starts_at' => '14:00', 'ends_at' => '15:00',
        ]);
        $this->colleagueSupport = $this->support($this->colleague, $this->school, ['modality' => 'individual_support', 'title' => 'APOIO-DA-COLEGA', 'day_of_week' => 5]);
        $this->inIndividual = $this->join($this->school, $this->individual, $this->student);
        $this->inGroup = $this->join($this->school, $this->group, $this->student);
        $this->otherInGroup = $this->join($this->school, $this->group, $this->otherStudent);
        $this->inColleagueSupport = $this->join($this->school, $this->colleagueSupport, $this->student);

        // Uma sessão já registada no apoio individual: a participação é história.
        $this->saveSession($this->former, $this->school, $this->individual, '2026-10-13', 'done', [
            'participants' => [['student' => $this->student->ulid, 'observation' => 'OBS-ANTES-DA-MUDANCA']],
        ])->assertSessionHasNoErrors();
    }

    private function studentPage(User $viewer): TestResponse
    {
        return $this->actAs($viewer, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}");
    }

    /**
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        return AssertableInertia::fromTestResponse($response->assertOk())->toArray()['props'];
    }

    private function goal(StudentGoal $goal): StudentGoal
    {
        return $this->inTenant($this->school, fn (): StudentGoal => StudentGoal::query()->findOrFail($goal->id));
    }

    private function participant(TimetableActivityParticipant $participant): ?TimetableActivityParticipant
    {
        return $this->inTenant($this->school, fn (): ?TimetableActivityParticipant => TimetableActivityParticipant::query()->find($participant->id));
    }

    private function reassign(array $payload): TestResponse
    {
        return $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/reatribuir", $payload + [
            'professional_id' => $this->newcomer->id,
            'starts_on' => '2026-10-15',
        ]);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, bool>
     */
    private function toReviewByUlid(array $rows): array
    {
        $result = [];

        foreach ($rows as $row) {
            $result[$row['ulid']] = (bool) $row['to_review'];
        }

        return $result;
    }

    // ------------------------------------------------------------ goals «Por rever»

    #[Test]
    public function the_reading_table_declares_the_new_continuity_rows(): void
    {
        foreach ([StudentReadingTable::CONTINUITY_GOALS_TO_REVIEW, StudentReadingTable::CONTINUITY_SUPPORT_HANDOVER] as $row) {
            $this->assertTrue(StudentReadingTable::accompanyingMayRead($row));
            $this->assertFalse(StudentReadingTable::classTeacherMayRead($row), "{$row} não é lido pela turma.");
        }
    }

    #[Test]
    public function ending_an_accompaniment_never_concludes_goals_they_stay_to_review(): void
    {
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/terminar")->assertRedirect();

        // O estado, a âncora e a autoria não mudam: em curso continua em curso.
        foreach ([$this->sharedGoal, $this->privateGoal] as $goal) {
            $fresh = $this->goal($goal);
            $this->assertSame(GoalStatus::InProgress, $fresh->status);
            $this->assertSame((int) $this->live->id, (int) $fresh->accompaniment_id);
            $this->assertSame((int) $this->former->id, (int) $fresh->created_by);
            $this->assertNull($fresh->status_changed_on);
        }
        $this->assertSame(GoalStatus::Achieved, $this->goal($this->achievedGoal)->status);

        // Quem acompanha hoje (a colega) vê-os «Por rever» no painel, na ficha e na visão geral.
        $props = $this->props($this->studentPage($this->colleague));
        $panel = $this->toReviewByUlid($props['continuity']['goals']);
        $this->assertTrue($panel[$this->sharedGoal->ulid]);
        $this->assertTrue($panel[$this->privateGoal->ulid], 'A existência de um objetivo não partilhado lê-se; a marca também.');
        $this->assertFalse($panel[$this->achievedGoal->ulid]);
        $this->assertSame([true, true, false], array_column($props['continuity']['goals'], 'to_review'), 'Os por rever vêm primeiro.');

        $sheet = $this->toReviewByUlid($props['goals']);
        $this->assertTrue($sheet[$this->sharedGoal->ulid]);
        $this->assertFalse($sheet[$this->achievedGoal->ulid]);

        $overview = $this->props($this->actAs($this->colleague, $this->school)->get('/acompanhamento'));
        $this->assertSame([[
            'student_ulid' => $this->student->ulid,
            'identification' => $this->student->identificationLabel(),
            'count' => 2,
            'href' => route('accompaniment.students.show', $this->student->ulid).'#seccao-continuidade',
        ]], $overview['goalsToReview']);

        $list = $this->props($this->actAs($this->colleague, $this->school)->get('/acompanhamento/objetivos'));
        $this->assertSame(2, $list['toReview'][0]['count']);

        $goalPage = $this->props($this->actAs($this->colleague, $this->school)->get("/acompanhamento/objetivos/{$this->sharedGoal->ulid}"));
        $this->assertTrue($goalPage['goal']['to_review']);

        // Sem texto: o número não leva descrições.
        $this->assertStringNotContainsString('OBJETIVO-PRIVADO-EM-CURSO', (string) json_encode($overview['goalsToReview']));
    }

    #[Test]
    public function while_the_anchor_is_current_nothing_is_to_review_and_the_organization_clock_decides(): void
    {
        // Um fim previsto (não terminado à mão): até lá a âncora vigora.
        $this->inTenant($this->school, fn () => Accompaniment::query()->findOrFail($this->live->id)->forceFill(['ends_on' => '2026-10-20'])->save());

        $this->assertSame([], $this->props($this->actAs($this->colleague, $this->school)->get('/acompanhamento'))['goalsToReview']);

        $this->travelTo(Carbon::parse('2026-10-21 09:00:00'));
        $this->assertSame(2, $this->props($this->actAs($this->colleague, $this->school)->get('/acompanhamento'))['goalsToReview'][0]['count']);
        $this->assertSame(GoalStatus::InProgress, $this->goal($this->sharedGoal)->status, 'O tempo passar não muda o estado.');
    }

    #[Test]
    public function continuing_a_goal_removes_the_flag_from_the_original_and_keeps_its_history(): void
    {
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/terminar")->assertRedirect();

        $this->actAs($this->colleague, $this->school)->post("/acompanhamento/objetivos/{$this->sharedGoal->ulid}/continuar")->assertRedirect();

        $panel = $this->toReviewByUlid($this->props($this->studentPage($this->colleague))['continuity']['goals']);
        $this->assertFalse($panel[$this->sharedGoal->ulid], 'Continuado: sai de «Por rever».');
        $this->assertTrue($panel[$this->privateGoal->ulid]);
        $this->assertSame(1, $this->props($this->actAs($this->colleague, $this->school)->get('/acompanhamento'))['goalsToReview'][0]['count']);

        $original = $this->goal($this->sharedGoal);
        $this->assertSame(GoalStatus::InProgress, $original->status, 'O original fica como estava.');
        $this->assertSame((int) $this->live->id, (int) $original->accompaniment_id);
    }

    #[Test]
    public function the_end_confirmation_counts_goals_in_progress_only_for_whoever_reads_them(): void
    {
        [$owner, $personal] = $this->personalAccount('Professora Fictícia Pessoal Regras');
        $student = $this->unenrolled($personal, 'Aluno Fictício Pessoal Regras');
        $mine = $this->accompany($personal, $student, $owner, $owner);
        $this->goalOn($personal, $mine, $owner);
        $this->goalOn($personal, $mine, $owner);
        $this->goalOn($personal, $mine, $owner, ['status' => GoalStatus::NotAchieved]);

        $rows = $this->props($this->actAs($owner, $personal)->get('/acompanhamento/alunos'))['accompaniments'];
        $this->assertTrue($rows[0]['can_end']);
        $this->assertSame(2, $rows[0]['goals_in_progress']);

        // O responsável gere a atribuição e não lê o que se registou nela: sem número.
        $organization = $this->props($this->actAs($this->head, $this->school)->get('/acompanhamento/organizacao'))['accompaniments']['data'];
        foreach ($organization as $row) {
            $this->assertArrayNotHasKey('goals_in_progress', $row);
        }
    }

    // ---------------------------------------------------------- useful strategies

    #[Test]
    public function partly_adequate_measures_count_as_useful_and_no_longer_adequate_ones_do_not(): void
    {
        $adequate = $this->anchoredMeasure($this->school, $this->live, ['title' => 'Medida A', 'strategy_label' => 'ESTRATEGIA-ADEQUADA-REGRAS']);
        $this->measureReview($this->school, $adequate, $this->former, ['adequacy' => 'adequate', 'notes' => 'NOTA-ADEQUADA']);
        $partly = $this->anchoredMeasure($this->school, $this->live, ['title' => 'Medida B', 'strategy_label' => 'ESTRATEGIA-EM-PARTE-REGRAS']);
        $this->measureReview($this->school, $partly, $this->former, ['adequacy' => 'partly_adequate', 'notes' => 'LIMITACOES-DA-REVISAO']);
        $silent = $this->anchoredMeasure($this->school, $this->live, ['title' => 'Medida C', 'strategy_label' => 'ESTRATEGIA-EM-PARTE-SEM-NOTAS']);
        $this->measureReview($this->school, $silent, $this->former, ['adequacy' => 'partly_adequate', 'notes' => null]);
        $gone = $this->anchoredMeasure($this->school, $this->live, ['title' => 'Medida D', 'strategy_label' => 'ESTRATEGIA-JA-NAO-SERVE']);
        $this->measureReview($this->school, $gone, $this->former, ['adequacy' => 'no_longer_adequate']);

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/terminar")->assertRedirect();

        $strategies = array_values(array_filter(
            $this->props($this->studentPage($this->colleague))['continuity']['strategies'],
            fn (array $row): bool => $row['source'] === 'measure',
        ));

        // As adequadas primeiro; as adequadas em parte depois (entre elas, a ordem de sempre).
        $this->assertSame(['adequate', 'partly_adequate', 'partly_adequate'], array_column($strategies, 'adequacy'));
        $this->assertSame('ESTRATEGIA-ADEQUADA-REGRAS', $strategies[0]['text']);
        $this->assertNull($strategies[0]['limitations']);
        $byText = array_column($strategies, null, 'text');
        $this->assertSame('LIMITACOES-DA-REVISAO', $byText['ESTRATEGIA-EM-PARTE-REGRAS']['limitations']);
        $this->assertNull($byText['ESTRATEGIA-EM-PARTE-SEM-NOTAS']['limitations'], 'Sem texto na revisão, só o rótulo.');
        $this->assertSame('Medida adequada em parte', $byText['ESTRATEGIA-EM-PARTE-REGRAS']['source_label']);
        $this->assertArrayNotHasKey('ESTRATEGIA-JA-NAO-SERVE', $byText);
    }

    // ------------------------------------------------ supports chosen on reassignment

    #[Test]
    public function the_reassign_form_lists_only_the_outgoing_professionals_supports_of_this_student_none_selected(): void
    {
        $props = $this->props($this->actAs($this->head, $this->school)->get("/acompanhamento/{$this->live->ulid}/reatribuir"));

        $this->assertSame([$this->inIndividual->ulid, $this->inGroup->ulid], array_column($props['supports'], 'ulid'));
        $this->assertSame(['Apoio individual', 'Apoio em grupo'], array_column($props['supports'], 'modality_label'));
        $this->assertSame(['terça-feira', 'quinta-feira'], array_column($props['supports'], 'weekday_label'));
        $this->assertSame('10:00', $props['supports'][0]['start_time']);

        // Só o mínimo para escolher: nem a designação, nem o local, nem os outros alunos.
        $body = (string) json_encode($props['supports']);
        foreach (['APOIO-INDIVIDUAL-TITULO', 'SALA-PRIVADA-12', 'APOIO-GRUPO-TITULO', 'Outro Aluno Fictício Regras', 'APOIO-DA-COLEGA', $this->otherInGroup->ulid, $this->inColleagueSupport->ulid] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    #[Test]
    public function a_chosen_support_ends_the_old_participation_and_leaves_the_student_to_schedule_with_the_new_professional(): void
    {
        $activityBefore = $this->inTenant($this->school, fn (): array => TimetableActivity::query()->orderBy('id')->get()->map->only(['id', 'user_id', 'title', 'day_of_week', 'starts_at', 'ends_at', 'location', 'starts_on', 'ends_on'])->all());

        $this->reassign(['supports' => [$this->inIndividual->ulid]])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/acompanhamento/organizacao');

        // A participação no apoio escolhido termina hoje (o último dia do acompanhamento atual): a
        // linha fica, com a sessão registada antes da mudança.
        $ended = $this->participant($this->inIndividual);
        $this->assertNotNull($ended);
        $this->assertSame('2026-10-15', $ended->ends_on?->toDateString());

        // O que não foi escolhido fica exatamente como estava: o outro apoio, o outro aluno, a colega.
        $this->assertNull($this->participant($this->inGroup)->ends_on);
        $this->assertNull($this->participant($this->otherInGroup)->ends_on);
        $this->assertNull($this->participant($this->inColleagueSupport)->ends_on);

        // O horário de quem saía não muda, e nada se copiou para o de quem chega.
        $this->assertEquals($activityBefore, $this->inTenant($this->school, fn (): array => TimetableActivity::query()->orderBy('id')->get()->map->only(['id', 'user_id', 'title', 'day_of_week', 'starts_at', 'ends_at', 'location', 'starts_on', 'ends_on'])->all()));
        $this->assertSame(0, $this->inTenant($this->school, fn (): int => TimetableActivity::query()->where('user_id', $this->newcomer->id)->count()));

        $handover = $this->inTenant($this->school, fn (): SupportHandover => SupportHandover::query()->sole());
        $new = $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->where('user_id', $this->newcomer->id)->sole());
        $this->assertSame((int) $new->id, (int) $handover->accompaniment_id);
        $this->assertSame((int) $this->live->id, (int) $handover->from_accompaniment_id);
        $this->assertSame((int) $this->individual->id, (int) $handover->from_activity_id);
        $this->assertSame('individual_support', $handover->modality?->value);
        $this->assertSame('2026-10-15', $handover->starts_on->toDateString());

        // A nova profissional vê o aluno por agendar (nos apoios e na visão geral), sem o horário antigo.
        $supports = $this->props($this->actAs($this->newcomer, $this->school)->get('/acompanhamento/horarios'));
        $this->assertSame([$this->student->ulid], array_column(array_column($supports['toSchedule'], 'student'), 'ulid'));
        $this->assertSame('Apoio individual', $supports['toSchedule'][0]['modality_label']);
        $this->assertSame('2026-10-15', $supports['toSchedule'][0]['starts_on']);
        $this->assertStringNotContainsString('SALA-PRIVADA-12', (string) json_encode($supports));
        $this->assertStringNotContainsString('APOIO-INDIVIDUAL-TITULO', (string) json_encode($supports));

        $overview = $this->props($this->actAs($this->newcomer, $this->school)->get('/acompanhamento'));
        $this->assertSame([$this->student->ulid], array_column($overview['deadlines']['toSchedule'], 'student_ulid'));
        $this->assertNotContains($this->student->ulid, array_column($overview['deadlines']['withoutSupport'], 'student_ulid'), 'Uma vez só, como por agendar.');

        // A profissional anterior vê no seu apoio a saída do aluno, com a data.
        $formerSupports = $this->props($this->actAs($this->former, $this->school)->get('/acompanhamento/horarios'));
        $row = collect($formerSupports['activities'])->firstWhere('ulid', $this->individual->ulid);
        $this->assertSame('2026-10-15', collect($row['participants'])->firstWhere('student', $this->student->ulid)['ends_on']);

        // Auditoria só com ids.
        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.reassigned')->sole();
        $this->assertSame([(int) $this->individual->id], $event->properties['support_activity_ids']);
        $this->assertSame([(int) $handover->id], $event->properties['support_handover_ids']);
        $removed = AuditEvent::withoutGlobalScopes()->where('event', 'support.participant_removed')->where('subject_id', $this->individual->id)->sole();
        $this->assertSame('reassignment', $removed->properties['via']);

        foreach (AuditEvent::withoutGlobalScopes()->whereIn('event', ['accompaniment.reassigned', 'support.participant_removed'])->get() as $audit) {
            $dump = (string) $audit->summary.json_encode($audit->properties);
            foreach (['Aluno Fictício Regras', 'Profissional Nova Fictícia Regras', 'APOIO-INDIVIDUAL-TITULO', 'SALA-PRIVADA-12'] as $secret) {
                $this->assertStringNotContainsString($secret, $dump);
            }
        }
    }

    #[Test]
    public function placing_the_student_in_a_support_of_the_new_professional_resolves_the_handover(): void
    {
        $this->reassign(['supports' => [$this->inIndividual->ulid, $this->inGroup->ulid]])->assertSessionHasNoErrors();
        $this->assertCount(2, $this->props($this->actAs($this->newcomer, $this->school)->get('/acompanhamento/horarios'))['toSchedule']);

        // A nova profissional agenda o apoio no SEU horário, com o dia e a hora que escolhe.
        $this->actAs($this->newcomer, $this->school)->post('/acompanhamento/horarios/atividades', [
            'kind' => 'student_support',
            'modality' => 'individual_support',
            'title' => 'Apoio novo',
            'day_of_week' => 1,
            'starts_at' => '09:00',
            'ends_at' => '09:45',
            'participants' => [['ulid' => null, 'student' => $this->student->ulid, 'starts_on' => '2026-10-15', 'ends_on' => null]],
        ])->assertSessionHasNoErrors();

        $this->assertSame([], $this->props($this->actAs($this->newcomer, $this->school)->get('/acompanhamento/horarios'))['toSchedule']);
        $this->assertSame([], $this->props($this->actAs($this->newcomer, $this->school)->get('/acompanhamento'))['deadlines']['toSchedule']);
        $this->assertSame(2, $this->inTenant($this->school, fn (): int => SupportHandover::query()->count()), 'Resolver não apaga a memória da passagem.');
    }

    #[Test]
    public function with_nothing_chosen_every_support_stays_exactly_as_it_was(): void
    {
        $this->reassign([])->assertSessionHasNoErrors();

        foreach ([$this->inIndividual, $this->inGroup, $this->otherInGroup, $this->inColleagueSupport] as $participant) {
            $this->assertNull($this->participant($participant)->ends_on);
        }
        $this->assertSame(0, $this->inTenant($this->school, fn (): int => SupportHandover::query()->count()));
        $this->assertSame([], $this->props($this->actAs($this->newcomer, $this->school)->get('/acompanhamento/horarios'))['toSchedule']);
    }

    #[Test]
    public function a_future_reassignment_ends_the_participation_on_the_eve_and_the_handover_waits_for_that_day(): void
    {
        $this->reassign(['starts_on' => '2026-11-02', 'supports' => [$this->inGroup->ulid]])->assertSessionHasNoErrors();

        $this->assertSame('2026-11-01', $this->participant($this->inGroup)->ends_on?->toDateString());
        $this->assertSame([], $this->props($this->actAs($this->newcomer, $this->school)->get('/acompanhamento/horarios'))['toSchedule'], 'Ainda não acompanha.');

        $this->travelTo(Carbon::parse('2026-11-02 09:00:00'));
        $toSchedule = $this->props($this->actAs($this->newcomer, $this->school)->get('/acompanhamento/horarios'))['toSchedule'];
        $this->assertSame('Apoio em grupo', $toSchedule[0]['modality_label']);
        $this->assertSame('2026-11-02', $toSchedule[0]['starts_on']);
    }

    #[Test]
    public function a_participation_that_has_not_started_yet_is_withdrawn_without_history(): void
    {
        $later = $this->support($this->former, $this->school, ['modality' => 'other', 'title' => 'Apoio a começar', 'starts_on' => '2026-11-10']);
        $future = $this->join($this->school, $later, $this->student, '2026-11-10');

        $this->reassign(['supports' => [$future->ulid]])->assertSessionHasNoErrors();

        $this->assertNull($this->participant($future), 'Não chegou a começar: não há história para guardar.');
        $this->assertSame(1, $this->inTenant($this->school, fn (): int => SupportHandover::query()->count()));
    }

    #[Test]
    public function a_support_that_is_not_the_outgoing_professionals_refuses_the_whole_reassignment(): void
    {
        foreach ([$this->inColleagueSupport->ulid, $this->otherInGroup->ulid, '01HZZZZZZZZZZZZZZZZZZZZZZZ'] as $forged) {
            $this->reassign(['supports' => [$this->inIndividual->ulid, $forged]])->assertSessionHasErrors('supports');
        }

        $this->assertNull($this->participant($this->inIndividual)->ends_on);
        $this->assertNull($this->inTenant($this->school, fn (): ?Carbon => Accompaniment::query()->findOrFail($this->live->id)->ended_at));
        $this->assertSame(0, $this->inTenant($this->school, fn (): int => SupportHandover::query()->count()));
        $this->assertSame(0, AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.reassigned')->count());
    }

    #[Test]
    public function only_the_head_reaches_the_supports_of_the_reassignment(): void
    {
        foreach ([$this->former, $this->newcomer, $this->colleague, $this->classTeacher] as $other) {
            $this->actAs($other, $this->school)->post("/acompanhamento/{$this->live->ulid}/reatribuir", [
                'professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-15', 'supports' => [$this->inIndividual->ulid],
            ])->assertNotFound();
        }

        $this->assertNull($this->participant($this->inIndividual)->ends_on);
    }

    // ------------------------------------------------- one ability decides reassignment

    #[Test]
    public function the_reassignment_competence_lives_in_one_policy_ability(): void
    {
        // A lista das atribuições oferece «Reatribuir» pela mesma habilidade que as rotas exigem.
        $rows = $this->props($this->actAs($this->head, $this->school)->get('/acompanhamento/organizacao'))['accompaniments']['data'];
        foreach ($rows as $row) {
            $accompaniment = $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->where('ulid', $row['ulid'])->sole());
            $this->assertSame(Gate::forUser($this->head)->allows('reassign', $accompaniment), $row['can_reassign']);
        }

        // Nenhum controlador, pedido, ação ou página decide a competência por conta própria: só a
        // habilidade `reassign` de AccompanimentPolicy (que delega em mayManageAssignments).
        $offenders = [];
        foreach ([app_path('Http'), app_path('Actions/Accompaniments'), resource_path('js/pages/accompaniment')] as $root) {
            foreach (File::allFiles($root) as $file) {
                if (($root === app_path('Http') && ! str_contains($file->getFilename(), 'Accompanim')) || str_ends_with($file->getFilename(), '.test.ts')) {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/reassign|reatribuir/i', $source) === 1 && preg_match('/->owns\(|isOwner|is_owner|mayManageAssignments/', $source) === 1) {
                    $offenders[] = $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $offenders);
    }
}

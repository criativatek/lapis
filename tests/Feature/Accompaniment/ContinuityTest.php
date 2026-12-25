<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\AuditEvent;
use App\Models\GoalIndicatorType;
use App\Models\GoalStatus;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use App\Services\Accompaniment\AccompanimentContinuity;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsDiaryTagFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * CONTINUIDADE PEDAGÓGICA (E13, EE19; docs/domain-model.md §10.19): o painel «Continuidade»
 * para quem acompanha HOJE o aluno, as medidas anteriores por rever na transição, continuar um
 * objetivo e a reatribuição autorizada. SÓ DADOS FICTÍCIOS.
 *
 * O cenário: a profissional ANTERIOR acompanhou o aluno até hoje (o responsável terminou-o),
 * com objetivos (um partilhado, outro não) e medidas ancoradas; a profissional ATUAL acompanha-o
 * desde 1 de outubro e já o tinha acompanhado em setembro (um objetivo seu, da história).
 */
class ContinuityTest extends TestCase
{
    use BuildsDiaryTagFixtures;
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $head;

    private User $former;

    private User $current;

    private User $newcomer;

    private User $classTeacher;

    private User $observer;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $ended;

    private Accompaniment $ownOld;

    private Accompaniment $live;

    private StudentGoal $privateGoal;

    private StudentGoal $sharedGoal;

    private StudentGoal $ownGoal;

    private Intervention $openMeasure;

    private Intervention $otherOpenMeasure;

    private Intervention $closedMeasure;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->former = $this->plainUser('Profissional Anterior Fictícia');
        $this->current = $this->plainUser('Profissional Atual Fictícia');
        $this->newcomer = $this->plainUser('Profissional Nova Fictícia');
        $this->classTeacher = $this->plainUser('Professor da Turma Fictício');
        $this->observer = $this->plainUser('Observadora da Turma Fictícia');
        $this->unrelated = $this->plainUser('Colega Sem Relação Fictícia');

        $this->school = $this->institution($this->head, [$this->former, $this->current, $this->newcomer, $this->classTeacher, $this->observer, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->classTeacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Continuidade', number: 5);

        $this->ended = $this->accompany($this->school, $this->student, $this->former, $this->head, ['purpose' => 'FINALIDADE-ANTERIOR']);
        $this->ownOld = $this->accompany($this->school, $this->student, $this->current, $this->head, ['ends_on' => '2026-09-30']);
        $this->live = $this->accompany($this->school, $this->student, $this->current, $this->head, [
            'responsibility' => AccompanimentResponsibility::Consultation,
            'starts_on' => '2026-10-01',
            'purpose' => 'FINALIDADE-ATUAL',
        ]);

        $this->privateGoal = $this->goalOn($this->school, $this->ended, null, [
            'description' => 'DESCRICAO-NAO-PARTILHADA',
            'strategies' => 'ESTRATEGIA-NAO-PARTILHADA',
            'expected_outcome' => 'RESULTADO-NAO-PARTILHADO',
            'status' => GoalStatus::PartiallyAchieved,
        ]);
        $this->sharedGoal = $this->goalOn($this->school, $this->ended, null, [
            'area' => 'mathematics',
            'description' => 'DESCRICAO-PARTILHADA',
            'strategies' => 'ESTRATEGIA-PARTILHADA-DO-OBJETIVO',
            'expected_outcome' => 'RESULTADO-DO-AUTOR',
            'indicator_type' => GoalIndicatorType::Frequency,
            'indicator_unit' => 'palavras',
            'indicator_target' => 40,
            'status' => GoalStatus::Achieved,
            'share_with_class_teachers' => true,
        ]);
        $this->observationOn($this->school, $this->privateGoal, $this->former, ['note' => 'NOTA-DE-OUTRA-AUTORA']);
        $this->observationOn($this->school, $this->sharedGoal, $this->former, ['note' => 'NOTA-DE-OUTRA-AUTORA']);

        $this->ownGoal = $this->goalOn($this->school, $this->ownOld, $this->current, [
            'description' => 'DESCRICAO-PROPRIA',
            'expected_outcome' => 'RESULTADO-PROPRIO',
            'strategies' => 'ESTRATEGIA-PROPRIA',
            'indicator_type' => GoalIndicatorType::Frequency,
            'indicator_unit' => 'minutos',
            'indicator_target' => 15,
        ]);
        $this->observationOn($this->school, $this->ownGoal, $this->current, ['note' => 'NOTA-PROPRIA', 'observed_on' => '2026-09-25']);

        $this->openMeasure = $this->anchoredMeasure($this->school, $this->ended, ['title' => 'Medida aberta fictícia', 'strategy_label' => 'ESTRATEGIA-DA-MEDIDA-ADEQUADA']);
        $this->measureReview($this->school, $this->openMeasure, $this->former, ['adequacy' => 'adequate']);
        $this->otherOpenMeasure = $this->anchoredMeasure($this->school, $this->ended, ['title' => 'Outra medida aberta fictícia', 'strategy_label' => 'ESTRATEGIA-POUCO-ADEQUADA']);
        $this->measureReview($this->school, $this->otherOpenMeasure, $this->former, ['adequacy' => 'partly_adequate']);
        $this->closedMeasure = $this->anchoredMeasure($this->school, $this->ended, ['title' => 'Medida concluída fictícia', 'status' => InterventionStatus::Concluded]);

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->ended->ulid}/terminar")->assertRedirect();
    }

    private function page(User $viewer): TestResponse
    {
        return $this->actAs($viewer, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}");
    }

    /**
     * @return array<string, mixed>|null
     */
    private function continuity(User $viewer): ?array
    {
        $props = AssertableInertia::fromTestResponse($this->page($viewer)->assertOk())->toArray()['props'];

        return $props['continuity'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $continuity
     * @return array<string, mixed>|null
     */
    private function rowOf(array $continuity, string $block, string $ulid): ?array
    {
        foreach ($continuity[$block] as $row) {
            if ($row['ulid'] === $ulid) {
                return $row;
            }
        }

        return null;
    }

    private function decide(User $user, Intervention $measure, array $payload): TestResponse
    {
        return $this->actAs($user, $this->school)
            ->from("/acompanhamento/alunos/{$this->student->ulid}")
            ->post("/acompanhamento/medidas/{$measure->ulid}/transicao", $payload);
    }

    private function fresh(Intervention $measure): Intervention
    {
        return $this->inTenant($this->school, fn (): Intervention => Intervention::query()->with('reviews')->findOrFail($measure->id));
    }

    /**
     * @return Collection<int, AuditEvent>
     */
    private function events(string $event)
    {
        return AuditEvent::withoutGlobalScopes()->where('event', $event)->get();
    }

    // ------------------------------------------------------------ the reading table

    #[Test]
    public function the_reading_table_declares_the_continuity_rows(): void
    {
        foreach ([
            StudentReadingTable::CONTINUITY_PREVIOUS_GOALS, StudentReadingTable::CONTINUITY_MEASURES_TO_REVIEW,
            StudentReadingTable::CONTINUITY_USEFUL_STRATEGIES, StudentReadingTable::CONTINUITY_TRANSITION_SYNTHESIS,
        ] as $row) {
            $this->assertTrue(StudentReadingTable::accompanyingMayRead($row));
            $this->assertFalse(StudentReadingTable::classTeacherMayRead($row), "{$row} não é lido pela turma.");
        }

        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::CONTINUITY_NEVER_TRANSFERRED));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::CONTINUITY_NEVER_TRANSFERRED));
    }

    // ------------------------------------------------------------------- the panel

    #[Test]
    public function the_panel_exists_only_when_there_is_history(): void
    {
        $this->assertNotNull($this->continuity($this->current));

        // Outro aluno, só com o acompanhamento atual: não há painel.
        $alone = $this->enrolled($this->school, $this->class, 'Aluno Fictício Sem Historia');
        $this->accompany($this->school, $alone, $this->current, $this->head);

        $this->actAs($this->current, $this->school)->get("/acompanhamento/alunos/{$alone->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('continuity', null));
    }

    #[Test]
    public function only_who_accompanies_today_reaches_the_panel(): void
    {
        $this->assertNotNull($this->continuity($this->current));

        foreach ([$this->former, $this->head, $this->classTeacher, $this->observer, $this->unrelated] as $other) {
            $this->page($other)->assertNotFound();
        }

        [$outsider, $elsewhere] = $this->personalAccount('Professora De Outra Organização');
        $this->actAs($outsider, $elsewhere)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();
    }

    #[Test]
    public function previous_goals_follow_the_goal_reading_rules(): void
    {
        $continuity = $this->continuity($this->current);

        $private = $this->rowOf($continuity, 'goals', $this->privateGoal->ulid);
        $this->assertNotNull($private);
        $this->assertFalse($private['full']);
        $this->assertNull($private['description']);
        $this->assertNull($private['strategies']);
        $this->assertNull($private['expected_outcome']);
        $this->assertNull($private['last_observation']);
        $this->assertFalse($private['can_continue']);
        $this->assertSame('partially_achieved', $private['status']);
        $this->assertSame('Profissional Anterior Fictícia', $private['author']);
        $this->assertSame('2026-10-15', $private['ended_on']);

        $shared = $this->rowOf($continuity, 'goals', $this->sharedGoal->ulid);
        $this->assertSame('DESCRICAO-PARTILHADA', $shared['description']);
        $this->assertSame('ESTRATEGIA-PARTILHADA-DO-OBJETIVO', $shared['strategies']);
        $this->assertNull($shared['expected_outcome'], 'O resultado pretendido é só do autor.');
        $this->assertNull($shared['last_observation'], 'As observações de outro autor não chegam ao painel.');
        $this->assertTrue($shared['can_continue']);

        $own = $this->rowOf($continuity, 'goals', $this->ownGoal->ulid);
        $this->assertTrue($own['full']);
        $this->assertSame('RESULTADO-PROPRIO', $own['expected_outcome']);
        $this->assertSame('2026-09-25', $own['last_observation']['observed_on']);
        $this->assertSame('2026-09-30', $own['ended_on']);

        $body = $this->propsJson($this->page($this->current));

        foreach (['DESCRICAO-NAO-PARTILHADA', 'ESTRATEGIA-NAO-PARTILHADA', 'RESULTADO-NAO-PARTILHADO', 'RESULTADO-DO-AUTOR', 'NOTA-DE-OUTRA-AUTORA', 'FINALIDADE-ANTERIOR'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "{$secret} não devia chegar ao painel.");
        }
    }

    #[Test]
    public function useful_strategies_come_only_from_adequate_or_partly_adequate_measures_and_achieved_goals_that_may_be_read(): void
    {
        $strategies = $this->continuity($this->current)['strategies'];
        $texts = array_column($strategies, 'text');

        $this->assertContains('ESTRATEGIA-DA-MEDIDA-ADEQUADA', $texts);
        $this->assertContains('ESTRATEGIA-PARTILHADA-DO-OBJETIVO', $texts);
        // «Adequada em parte» conta como potencialmente útil (decisão de produto, §10.19), com o
        // rótulo e as limitações escritas nessa revisão — e depois das adequadas.
        $this->assertContains('ESTRATEGIA-POUCO-ADEQUADA', $texts);
        $this->assertLessThan(array_search('ESTRATEGIA-POUCO-ADEQUADA', $texts, true), array_search('ESTRATEGIA-DA-MEDIDA-ADEQUADA', $texts, true));
        $partly = $strategies[array_search('ESTRATEGIA-POUCO-ADEQUADA', $texts, true)];
        $this->assertSame('partly_adequate', $partly['adequacy']);
        $this->assertSame('Medida adequada em parte', $partly['source_label']);
        $this->assertSame('FUNDAMENTO-DA-MEDIDA', $partly['limitations']);
        $adequate = $strategies[array_search('ESTRATEGIA-DA-MEDIDA-ADEQUADA', $texts, true)];
        $this->assertSame('adequate', $adequate['adequacy']);
        $this->assertNull($adequate['limitations'], 'Uma medida adequada não leva limitações.');
        $this->assertNotContains('ESTRATEGIA-NAO-PARTILHADA', $texts);
        // O objetivo próprio está «Em curso»: ainda não é uma estratégia que resultou.
        $this->assertNotContains('ESTRATEGIA-PROPRIA', $texts);
    }

    // ------------------------------------------------------- measures to review

    #[Test]
    public function open_measures_appear_to_review_and_nothing_renews_on_its_own(): void
    {
        $continuity = $this->continuity($this->current);

        $this->assertTrue($this->rowOf($continuity, 'measures', $this->openMeasure->ulid)['to_review']);
        $this->assertTrue($this->rowOf($continuity, 'measures', $this->otherOpenMeasure->ulid)['to_review']);
        $this->assertFalse($this->rowOf($continuity, 'measures', $this->closedMeasure->ulid)['to_review']);
        $this->assertSame('Manter', $continuity['decisionOptions'][0]['label']);
        $this->assertSame(['Manter', 'Ajustar', 'Terminar'], array_column($continuity['decisionOptions'], 'label'));

        // Abrir a página, e o tempo passar, não decide nada.
        $before = $this->fresh($this->openMeasure);
        $this->page($this->current)->assertOk();
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00'));
        $this->page($this->current)->assertOk();
        $after = $this->fresh($this->openMeasure);

        $this->assertSame($before->accompaniment_id, $after->accompaniment_id);
        $this->assertSame((int) $this->ended->id, (int) $after->accompaniment_id);
        $this->assertSame(InterventionStatus::InProgress, $after->status);
        $this->assertCount(1, $after->reviews);
        $this->assertTrue($this->rowOf($this->continuity($this->current), 'measures', $this->openMeasure->ulid)['to_review']);
    }

    #[Test]
    public function maintain_continues_the_same_measure_and_it_leaves_the_review_list(): void
    {
        $this->decide($this->current, $this->openMeasure, ['decision' => 'maintain', 'implementation' => 'as_planned', 'adequacy' => 'adequate'])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/acompanhamento/alunos/{$this->student->ulid}");

        $measure = $this->fresh($this->openMeasure);
        $this->assertSame((int) $this->live->id, (int) $measure->accompaniment_id, 'Manter ancora a MESMA medida no acompanhamento atual.');
        $this->assertSame(InterventionStatus::InProgress, $measure->status);
        $this->assertCount(2, $measure->reviews);
        $this->assertSame('2026-10-15', $measure->reviews->first()->reviewed_on->toDateString());
        $this->assertSame('maintain', $measure->reviews->first()->decision->value);
        $this->assertSame($this->current->id, (int) $measure->reviews->first()->reviewed_by);

        $continuity = $this->continuity($this->current);
        $this->assertNull($this->rowOf($continuity, 'measures', $this->openMeasure->ulid), 'Continuada, a medida é viva: sai da história.');
        $this->assertTrue($this->rowOf($continuity, 'measures', $this->otherOpenMeasure->ulid)['to_review'], 'A outra continua por rever.');

        $this->assertCount(1, $this->events('intervention.transition_decided'));
        $this->assertCount(1, $this->events('intervention.continued'));
    }

    #[Test]
    public function adjust_requires_grounds_and_continues_the_measure(): void
    {
        $this->decide($this->current, $this->openMeasure, ['decision' => 'reformulate'])->assertSessionHasErrors('notes');
        $this->assertSame((int) $this->ended->id, (int) $this->fresh($this->openMeasure)->accompaniment_id);

        $this->decide($this->current, $this->openMeasure, ['decision' => 'reformulate', 'notes' => 'FUNDAMENTO-DO-AJUSTE'])->assertSessionHasNoErrors();

        $measure = $this->fresh($this->openMeasure);
        $this->assertSame((int) $this->live->id, (int) $measure->accompaniment_id);
        $this->assertSame('reformulate', $measure->reviews->first()->decision->value);
    }

    #[Test]
    public function terminate_requires_grounds_keeps_the_history_and_is_decided_once(): void
    {
        $this->decide($this->current, $this->otherOpenMeasure, ['decision' => 'cease'])->assertSessionHasErrors('notes');
        $this->assertCount(1, $this->fresh($this->otherOpenMeasure)->reviews);

        $this->decide($this->current, $this->otherOpenMeasure, ['decision' => 'cease', 'notes' => 'FUNDAMENTO-DE-TERMINAR'])->assertSessionHasNoErrors();

        $measure = $this->fresh($this->otherOpenMeasure);
        $this->assertSame((int) $this->ended->id, (int) $measure->accompaniment_id, 'Terminar deixa a medida na história.');
        $this->assertSame(InterventionStatus::InProgress, $measure->status, 'Uma decisão nunca muda o estado sozinha.');

        $row = $this->rowOf($this->continuity($this->current), 'measures', $this->otherOpenMeasure->ulid);
        $this->assertFalse($row['to_review']);
        $this->assertSame('Terminar', $row['transition_decision']['decision_label']);
        $this->assertSame($this->current->name, $row['transition_decision']['reviewer'], 'O próprio aparece pelo nome, não por «você» (DT-16).');

        // Uma segunda decisão é recusada: a porta fecha-se para a mesma medida.
        $this->decide($this->current, $this->otherOpenMeasure, ['decision' => 'maintain'])->assertSessionHasErrors('decision');
        $this->assertCount(2, $this->fresh($this->otherOpenMeasure)->reviews);
    }

    #[Test]
    public function only_the_three_transition_decisions_are_accepted(): void
    {
        foreach (['reinforce', 'reduce', 'propose_another', 'qualquer'] as $decision) {
            $this->decide($this->current, $this->openMeasure, ['decision' => $decision, 'notes' => 'X'])->assertSessionHasErrors('decision');
        }

        $this->assertCount(1, $this->fresh($this->openMeasure)->reviews);
    }

    #[Test]
    public function a_closed_measure_or_a_live_one_cannot_be_decided(): void
    {
        $this->decide($this->current, $this->closedMeasure, ['decision' => 'maintain'])->assertNotFound();

        $liveMeasure = $this->anchoredMeasure($this->school, $this->live);
        $this->decide($this->current, $liveMeasure, ['decision' => 'maintain'])->assertNotFound();
    }

    #[Test]
    public function only_who_accompanies_today_decides_a_measure(): void
    {
        foreach ([$this->former, $this->head, $this->classTeacher, $this->observer, $this->unrelated] as $other) {
            $this->decide($other, $this->openMeasure, ['decision' => 'maintain'])->assertNotFound();
        }

        [$outsider, $elsewhere] = $this->personalAccount('Professora De Outra Organização');
        $this->actingAs($outsider)->withSession(['organization_id' => $elsewhere->id])
            ->post("/acompanhamento/medidas/{$this->openMeasure->ulid}/transicao", ['decision' => 'maintain'])
            ->assertNotFound();

        $this->assertCount(1, $this->fresh($this->openMeasure)->reviews);
    }

    // ------------------------------------------------------------ continue a goal

    #[Test]
    public function continuing_a_shared_goal_creates_a_copy_and_leaves_the_original_untouched(): void
    {
        $original = $this->inTenant($this->school, fn (): array => StudentGoal::query()->findOrFail($this->sharedGoal->id)->getAttributes());

        $response = $this->actAs($this->current, $this->school)->post("/acompanhamento/objetivos/{$this->sharedGoal->ulid}/continuar");

        $copy = $this->inTenant($this->school, fn (): StudentGoal => StudentGoal::query()->where('continued_from_goal_id', $this->sharedGoal->id)->sole());
        $response->assertRedirect("/acompanhamento/objetivos/{$copy->ulid}");

        $this->assertSame((int) $this->live->id, (int) $copy->accompaniment_id);
        $this->assertSame($this->current->id, (int) $copy->created_by);
        $this->assertSame('mathematics', $copy->area->value);
        $this->assertSame('DESCRICAO-PARTILHADA', $copy->description);
        $this->assertSame('ESTRATEGIA-PARTILHADA-DO-OBJETIVO', $copy->strategies);
        // De outra autora: só o que podia ler — o resultado pretendido e o indicador não passam.
        $this->assertNull($copy->expected_outcome);
        $this->assertSame(GoalIndicatorType::Narrative, $copy->indicator_type);
        $this->assertSame(GoalStatus::InProgress, $copy->status);
        $this->assertSame('2026-10-15', $copy->starts_on->toDateString());
        $this->assertFalse($copy->share_with_class_teachers);
        $this->assertSame(0, $this->inTenant($this->school, fn (): int => $copy->observations()->count()));

        $this->assertSame($original, $this->inTenant($this->school, fn (): array => StudentGoal::query()->findOrFail($this->sharedGoal->id)->getAttributes()), 'O original não muda.');

        // Idempotente: um segundo pedido leva ao mesmo objetivo.
        $this->actAs($this->current, $this->school)->post("/acompanhamento/objetivos/{$this->sharedGoal->ulid}/continuar")
            ->assertRedirect("/acompanhamento/objetivos/{$copy->ulid}");
        $this->assertSame(1, $this->inTenant($this->school, fn (): int => StudentGoal::query()->where('continued_from_goal_id', $this->sharedGoal->id)->count()));

        $row = $this->rowOf($this->continuity($this->current), 'goals', $this->sharedGoal->ulid);
        $this->assertSame($copy->ulid, $row['continued']['ulid']);
        $this->assertFalse($row['can_continue']);

        $event = $this->events('student_goal.continued')->sole();
        $this->assertSame('shared', $event->properties['copied']);
        $this->assertStringNotContainsString('DESCRICAO-PARTILHADA', json_encode($event->properties).$event->summary);
    }

    #[Test]
    public function continuing_an_own_goal_copies_everything_its_author_wrote(): void
    {
        $this->actAs($this->current, $this->school)->post("/acompanhamento/objetivos/{$this->ownGoal->ulid}/continuar")->assertRedirect();

        $copy = $this->inTenant($this->school, fn (): StudentGoal => StudentGoal::query()->where('continued_from_goal_id', $this->ownGoal->id)->sole());
        $this->assertSame('RESULTADO-PROPRIO', $copy->expected_outcome);
        $this->assertSame(GoalIndicatorType::Frequency, $copy->indicator_type);
        $this->assertSame('minutos', $copy->indicator_unit);
        $this->assertSame(GoalStatus::InProgress, $this->inTenant($this->school, fn (): GoalStatus => StudentGoal::query()->findOrFail($this->ownGoal->id)->status));
    }

    #[Test]
    public function a_goal_whose_text_may_not_be_read_or_a_live_one_is_not_continued(): void
    {
        $this->actAs($this->current, $this->school)->post("/acompanhamento/objetivos/{$this->privateGoal->ulid}/continuar")->assertForbidden();

        $liveGoal = $this->goalOn($this->school, $this->live, $this->current);
        $this->actAs($this->current, $this->school)->post("/acompanhamento/objetivos/{$liveGoal->ulid}/continuar")->assertForbidden();

        $this->assertSame(0, $this->inTenant($this->school, fn (): int => StudentGoal::query()->whereNotNull('continued_from_goal_id')->count()));
    }

    #[Test]
    public function only_who_accompanies_today_continues_a_goal(): void
    {
        foreach ([$this->former, $this->head, $this->classTeacher, $this->observer, $this->unrelated] as $other) {
            $this->actAs($other, $this->school)->post("/acompanhamento/objetivos/{$this->sharedGoal->ulid}/continuar")->assertNotFound();
        }

        [$outsider, $elsewhere] = $this->personalAccount('Professora De Outra Organização');
        $this->actAs($outsider, $elsewhere)->post("/acompanhamento/objetivos/{$this->sharedGoal->ulid}/continuar")->assertNotFound();

        $this->assertSame(0, $this->inTenant($this->school, fn (): int => StudentGoal::query()->whereNotNull('continued_from_goal_id')->count()));
    }

    // ------------------------------------------------------------- the synthesis

    #[Test]
    public function the_last_finalized_synthesis_is_offered_and_drafts_of_others_are_not(): void
    {
        // A profissional anterior deixou uma síntese finalizada (antes de terminar) e um rascunho.
        $reopened = $this->accompany($this->school, $this->student, $this->former, $this->head, ['starts_on' => '2026-10-15']);
        $finalized = $this->synthesisBy($this->former, $this->school, $this->student);
        $this->actAs($this->former, $this->school)->post("/acompanhamento/sinteses/{$finalized->ulid}/finalizar")->assertRedirect();
        $draft = $this->synthesisBy($this->former, $this->school, $this->student);
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$reopened->ulid}/terminar")->assertRedirect();

        $synthesis = $this->continuity($this->current)['synthesis'];
        $this->assertSame($finalized->ulid, $synthesis['ulid']);
        $this->actAs($this->current, $this->school)->get("/acompanhamento/sinteses/{$finalized->ulid}")->assertOk();

        // O rascunho de outra autora, cujo acompanhamento terminou, não se transfere.
        $this->actAs($this->current, $this->school)->get("/acompanhamento/sinteses/{$draft->ulid}")->assertNotFound();
        $this->actAs($this->current, $this->school)->get("/acompanhamento/sinteses/{$draft->ulid}/pdf")->assertNotFound();
        $this->assertStringNotContainsString($draft->ulid, $this->propsJson($this->page($this->current)));
    }

    // ------------------------------------------------------------------- the clock

    #[Test]
    public function the_organization_clock_dates_every_gesture(): void
    {
        // 23:30 em Lisboa já é dia 16 em Tóquio.
        $this->school->forceFill(['timezone' => 'Asia/Tokyo'])->save();
        $this->travelTo(Carbon::parse('2026-10-15 23:30:00', 'Europe/Lisbon'));

        $this->decide($this->current, $this->openMeasure, ['decision' => 'maintain'])->assertSessionHasNoErrors();
        $this->assertSame('2026-10-16', $this->fresh($this->openMeasure)->reviews->first()->reviewed_on->toDateString());

        $this->actAs($this->current, $this->school)->post("/acompanhamento/objetivos/{$this->sharedGoal->ulid}/continuar")->assertRedirect();
        $copy = $this->inTenant($this->school, fn (): StudentGoal => StudentGoal::query()->where('continued_from_goal_id', $this->sharedGoal->id)->sole());
        $this->assertSame('2026-10-16', $copy->starts_on->toDateString());

        // «Hoje» é o da organização: o dia 15 já é passado para reatribuir.
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/reatribuir", [
            'professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-15',
        ])->assertSessionHasErrors('starts_on');
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/reatribuir", [
            'professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-16',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2026-10-16', $this->inTenant($this->school, fn (): string => Accompaniment::query()->findOrFail($this->live->id)->ends_on->toDateString()));
    }

    // ------------------------------------------------------------ query count

    #[Test]
    public function the_panel_costs_the_same_number_of_queries_however_much_history_there_is(): void
    {
        $small = $this->countQueries();

        foreach (range(1, 4) as $i) {
            $extra = $this->accompany($this->school, $this->student, $this->former, $this->head, ['starts_on' => '2026-09-1'.$i, 'ends_on' => '2026-09-2'.$i]);

            foreach (range(1, 3) as $j) {
                $goal = $this->goalOn($this->school, $extra, null, ['status' => GoalStatus::Achieved, 'share_with_class_teachers' => true]);
                $this->observationOn($this->school, $goal, $this->former);
                $own = $this->goalOn($this->school, $extra, $this->current, ['status' => GoalStatus::Achieved]);
                $this->observationOn($this->school, $own, $this->current);
                $measure = $this->anchoredMeasure($this->school, $extra);
                $this->measureReview($this->school, $measure, $this->former);
                $this->measureReview($this->school, $measure, $this->current, ['reviewed_on' => '2026-10-15', 'decision' => 'cease']);
            }
        }

        $this->assertSame($small, $this->countQueries());
    }

    private function countQueries(): int
    {
        return $this->inTenant($this->school, function (): int {
            $this->actingAs($this->current);
            $student = Student::query()->findOrFail($this->student->id);
            $user = User::query()->findOrFail($this->current->id);

            DB::flushQueryLog();
            DB::enableQueryLog();
            app(AccompanimentContinuity::class)->forStudent($student, $user);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        });
    }

    // ------------------------------------------------------------- reassignment

    #[Test]
    public function the_head_reassigns_today_and_the_new_professional_sees_the_panel(): void
    {
        $this->actAs($this->head, $this->school)->get("/acompanhamento/{$this->live->ulid}/reatribuir")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('accompaniment/Reassign')
                ->where('today', '2026-10-15')
                ->where('accompaniment.ulid', $this->live->ulid));

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/reatribuir", [
            'professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-15',
        ])->assertSessionHasNoErrors()->assertRedirect('/acompanhamento/organizacao');

        $old = $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->findOrFail($this->live->id));
        $this->assertNotNull($old->ended_at);
        $this->assertSame('2026-10-15', $old->ends_on->toDateString());

        $new = $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->where('user_id', $this->newcomer->id)->sole());
        $this->assertSame('2026-10-15', $new->starts_on->toDateString());
        $this->assertSame(AccompanimentResponsibility::Consultation, $new->responsibility);
        $this->assertNull($new->purpose);
        $this->assertNull($new->shared_note);

        // O novo profissional lê o painel; quem saiu deixou de ler o aluno.
        $this->assertNotNull($this->continuity($this->newcomer));
        $this->page($this->current)->assertNotFound();

        $event = $this->events('accompaniment.reassigned')->sole();
        $this->assertSame((int) $this->live->id, $event->properties['from_accompaniment_id']);
        $this->assertSame((int) $new->id, $event->properties['to_accompaniment_id']);
        $this->assertSame($this->head->id, (int) $event->causer_id);

        foreach (AuditEvent::withoutGlobalScopes()->where('event', 'like', 'accompaniment.%')->get() as $audit) {
            $dump = (string) $audit->summary.json_encode($audit->properties);

            foreach (['Profissional Nova Fictícia', 'Profissional Atual Fictícia', 'Aluno Fictício Continuidade', 'FINALIDADE-ATUAL'] as $secret) {
                $this->assertStringNotContainsString($secret, $dump);
            }
        }
    }

    #[Test]
    public function a_future_reassignment_keeps_the_current_one_until_the_eve(): void
    {
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/reatribuir", [
            'professional_id' => $this->newcomer->id, 'starts_on' => '2026-11-02',
        ])->assertSessionHasNoErrors();

        $old = $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->findOrFail($this->live->id));
        $this->assertNull($old->ended_at);
        $this->assertSame('2026-11-01', $old->ends_on->toDateString());
        $this->assertNotNull($this->continuity($this->current), 'Até à véspera, quem acompanha continua a acompanhar.');

        $this->travelTo(Carbon::parse('2026-11-02 10:00:00'));
        $this->page($this->current)->assertNotFound();
        $this->assertNotNull($this->continuity($this->newcomer));
    }

    #[Test]
    public function a_reassignment_happens_whole_or_not_at_all(): void
    {
        // A nova profissional já acompanha o aluno: criar falha DEPOIS de terminar, e nada fica.
        $this->accompany($this->school, $this->student, $this->newcomer, $this->head, [
            'responsibility' => AccompanimentResponsibility::Consultation,
            'starts_on' => '2026-10-10',
        ]);

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/reatribuir", [
            'professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-15',
        ])->assertSessionHasErrors();

        $old = $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->findOrFail($this->live->id));
        $this->assertNull($old->ended_at);
        $this->assertNull($old->ends_on);
        $this->assertCount(0, $this->events('accompaniment.reassigned'));
        $this->assertSame(0, AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.ended')->where('subject_id', $this->live->id)->count());
    }

    #[Test]
    public function a_reassignment_is_refused_in_the_past_to_the_same_professional_or_outside_the_organization(): void
    {
        $url = "/acompanhamento/{$this->live->ulid}/reatribuir";

        $this->actAs($this->head, $this->school)->post($url, ['professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-14'])->assertSessionHasErrors('starts_on');
        $this->actAs($this->head, $this->school)->post($url, ['professional_id' => $this->current->id, 'starts_on' => '2026-10-15'])->assertSessionHasErrors('professional_id');

        $stranger = $this->plainUser('Pessoa Fora Da Escola');
        $this->actAs($this->head, $this->school)->post($url, ['professional_id' => $stranger->id, 'starts_on' => '2026-10-15'])->assertSessionHasErrors('professional_id');

        $this->assertNull($this->inTenant($this->school, fn (): ?Carbon => Accompaniment::query()->findOrFail($this->live->id)->ended_at));
    }

    #[Test]
    public function only_the_head_of_an_institution_reassigns_a_running_accompaniment(): void
    {
        $url = "/acompanhamento/{$this->live->ulid}/reatribuir";

        foreach ([$this->current, $this->former, $this->classTeacher, $this->observer, $this->unrelated, $this->newcomer] as $other) {
            $this->actAs($other, $this->school)->get($url)->assertNotFound();
            $this->actAs($other, $this->school)->post($url, ['professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-15'])->assertNotFound();
        }

        // Um acompanhamento já terminado não se reatribui.
        $this->actAs($this->head, $this->school)->get("/acompanhamento/{$this->ended->ulid}/reatribuir")->assertNotFound();

        // Outra instituição: o mesmo identificador não existe lá.
        $otherHead = $this->plainUser('Responsável De Outra Escola');
        $elsewhere = $this->institution($otherHead);
        $this->actAs($otherHead, $elsewhere)->get($url)->assertNotFound();

        // Uma conta pessoal não tem atribuições.
        [$owner, $personal] = $this->personalAccount();
        $student = $this->unenrolled($personal, 'Aluno Fictício Pessoal');
        $mine = $this->accompany($personal, $student, $owner, $owner);
        $this->actAs($owner, $personal)->get("/acompanhamento/{$mine->ulid}/reatribuir")->assertNotFound();

        $this->assertCount(0, $this->events('accompaniment.reassigned'));
    }

    #[Test]
    public function nothing_private_passes_to_the_new_professional(): void
    {
        // O que é PRIVADO da profissional atual: etiqueta pessoal, rascunho de síntese, próximos
        // passos e observação não partilhados, a finalidade. E o que é partilhado.
        $tag = $this->personalTag($this->school, $this->current, 'ETIQUETA-PESSOAL');
        $draft = $this->synthesisBy($this->current, $this->school, $this->student);
        $support = $this->support($this->current, $this->school);
        $this->join($this->school, $support, $this->student, '2026-10-01');
        $this->saveSession($this->current, $this->school, $support, '2026-10-06', 'done', [
            'summary' => 'SUMARIO-PRIVADO-ATUAL',
            'next_steps' => 'PASSOS-PRIVADOS-ATUAL',
            'participants' => [['student' => $this->student->ulid, 'observation' => 'OBS-PRIVADA-ATUAL']],
        ])->assertSessionHasNoErrors();
        $this->saveSession($this->current, $this->school, $support, '2026-10-13', 'done', [
            'next_steps' => 'PASSOS-PARTILHADOS-ATUAL',
            'share_next_steps' => true,
            'participants' => [['student' => $this->student->ulid, 'observation' => 'OBS-PARTILHADA-ATUAL', 'share' => true]],
        ])->assertSessionHasNoErrors();

        $snapshot = fn (): array => [
            'diary_tags' => DB::table('diary_tags')->whereNotNull('user_id')->orderBy('id')->get(['id', 'user_id'])->toArray(),
            'reports' => DB::table('reports')->orderBy('id')->get(['id', 'created_by', 'status', 'accompaniment_id'])->toArray(),
            'sessions' => DB::table('timetable_activity_sessions')->orderBy('id')->get(['id', 'user_id'])->toArray(),
            'lesson_reminders' => DB::table('lesson_reminders')->orderBy('id')->get(['id', 'user_id'])->toArray(),
            'goals' => DB::table('student_goals')->orderBy('id')->get(['id', 'created_by', 'accompaniment_id'])->toArray(),
        ];
        $before = $snapshot();

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->live->ulid}/reatribuir", [
            'professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-15',
        ])->assertSessionHasNoErrors();

        // Nada mudou de dono, nada se copiou.
        $this->assertEquals($before, $snapshot());

        $body = $this->propsJson($this->page($this->newcomer)->assertOk());
        foreach (['ETIQUETA-PESSOAL', 'SUMARIO-PRIVADO-ATUAL', 'PASSOS-PRIVADOS-ATUAL', 'FINALIDADE-ATUAL', 'FINALIDADE-ANTERIOR', $draft->ulid] as $private) {
            $this->assertStringNotContainsString($private, $body, "{$private} não devia passar.");
        }
        // O que foi partilhado lê-se pela história, como sempre; e a fatia do aluno nas sessões
        // de outros autores (presença e observação sobre ELE) lê-a quem o acompanha hoje
        // (SUPPORT_STUDENT_SLICE) — regra de antes, não uma transferência.
        $this->assertStringContainsString('PASSOS-PARTILHADOS-ATUAL', $body);
        $this->assertStringContainsString('OBS-PRIVADA-ATUAL', $body);

        $this->actAs($this->newcomer, $this->school)->get("/acompanhamento/sinteses/{$draft->ulid}")->assertNotFound();
        $this->actAs($this->newcomer, $this->school)->put("/acompanhamento/etiquetas/{$tag->ulid}", ['label' => 'Outra'])->assertNotFound();
        $this->assertSame(0, (int) DB::table('diary_tags')->where('user_id', $this->newcomer->id)->count());
    }
}

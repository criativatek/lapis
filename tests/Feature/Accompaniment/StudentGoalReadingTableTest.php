<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\TestCase;

/**
 * A TABELA DE LEITURA DOS OBJETIVOS (E13, EE10; D6, D7, D8): um teste por linha
 * `GOALS_*` de StudentReadingTable, permitido e negado, contra o que chega de facto ao
 * navegador (as propriedades Inertia, sem escapes).
 */
class StudentGoalReadingTableTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsGoalFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $observer;

    private User $professional;

    private User $colleague;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $mine;

    private Accompaniment $colleagues;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professor da Turma');
        $this->observer = $this->plainUser('Observadora da Turma');
        $this->professional = $this->plainUser('Profissional de Apoio');
        $this->colleague = $this->plainUser('Segunda Profissional');

        $this->school = $this->institution($this->head, [$this->teacher, $this->observer, $this->professional, $this->colleague]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Leitura', number: 1);
        $this->mine = $this->accompany($this->school, $this->student, $this->professional, $this->head);
        $this->colleagues = $this->accompany($this->school, $this->student, $this->colleague, $this->head, ['responsibility' => 'tutoring']);
    }

    private function studentPage(User $viewer): string
    {
        return $this->propsJson($this->actAs($viewer, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk());
    }

    private function evolution(User $viewer): string
    {
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());

        return $this->propsJson($this->actAs($viewer, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")->assertOk());
    }

    #[Test]
    public function the_table_declares_every_goal_row(): void
    {
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::GOALS_ACTIVE));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::GOALS_ACTIVE));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::GOALS_SHARED));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::GOALS_PRIVATE_DETAIL));
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::GOALS_HISTORY));
        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::GOALS_HISTORY_DETAIL));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::GOALS_HISTORY_DETAIL));
    }

    // --- GOALS_ACTIVE -------------------------------------------------------------

    #[Test]
    public function goals_active_everyone_who_accompanies_today_reads_the_whole_goal_of_any_author(): void
    {
        $goal = $this->goalOn($this->school, $this->colleagues);
        $this->observationOn($this->school, $goal, $this->colleague);
        $this->reviewOn($this->school, $goal, $this->colleague);

        $body = $this->studentPage($this->professional);

        foreach (['DESCRICAO-DO-OBJETIVO', 'SITUACAO-INICIAL', 'RESULTADO-PRETENDIDO', 'ESTRATEGIAS-DO-OBJETIVO', 'CRITERIOS-DO-OBJETIVO', 'NOTA-DA-OBSERVACAO'] as $marker) {
            $this->assertStringContainsString($marker, $body, $marker);
        }

        $page = $this->propsJson($this->actAs($this->professional, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertOk());
        $this->assertStringContainsString('FUNDAMENTO-DA-REVISAO', $page);
    }

    #[Test]
    public function goals_active_the_class_teacher_does_not_read_an_unshared_goal(): void
    {
        $this->goalOn($this->school, $this->mine);

        foreach ([$this->teacher, $this->observer] as $viewer) {
            $body = $this->evolution($viewer);

            $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', $body);
            $this->assertStringNotContainsString('sharedGoals', $body);
        }
    }

    // --- GOALS_SHARED --------------------------------------------------------------

    #[Test]
    public function goals_shared_the_class_teachers_read_description_area_deadline_state_and_strategies(): void
    {
        $goal = $this->goalOn($this->school, $this->mine, attributes: ['share_with_class_teachers' => true, 'due_on' => '2026-12-15']);
        $this->observationOn($this->school, $goal, $this->professional);
        $this->reviewOn($this->school, $goal, $this->professional);

        foreach ([$this->teacher, $this->observer] as $viewer) {
            $response = $this->actAs($viewer, $this->school)->get("/classes/{$this->class->ulid}/evolucao/".$this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail()->ulid));
            $props = AssertableInertia::fromTestResponse($response)->toArray()['props'];

            $this->assertCount(1, $props['sharedGoals']);
            $this->assertSame('DESCRICAO-DO-OBJETIVO', $props['sharedGoals'][0]['description']);
            $this->assertSame('ESTRATEGIAS-DO-OBJETIVO', $props['sharedGoals'][0]['strategies']);
            $this->assertSame('2026-12-15', $props['sharedGoals'][0]['due_on']);
            $this->assertSame('Em curso', $props['sharedGoals'][0]['status_label']);
            $this->assertSame('Leitura', $props['sharedGoals'][0]['area_label']);
        }
    }

    #[Test]
    public function goals_shared_nothing_is_shared_without_the_module(): void
    {
        $this->goalOn($this->school, $this->mine, attributes: ['share_with_class_teachers' => true]);
        $this->grantAccompaniment($this->school, false);

        $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', $this->evolution($this->teacher));
    }

    // --- GOALS_PRIVATE_DETAIL ------------------------------------------------------

    #[Test]
    public function goals_private_detail_never_leaves_with_the_sharing(): void
    {
        $goal = $this->goalOn($this->school, $this->mine, attributes: ['share_with_class_teachers' => true]);
        $this->observationOn($this->school, $goal, $this->professional);
        $this->reviewOn($this->school, $goal, $this->professional);

        $body = $this->evolution($this->teacher);

        foreach (['SITUACAO-INICIAL', 'RESULTADO-PRETENDIDO', 'CRITERIOS-DO-OBJETIVO', 'NOTA-DA-OBSERVACAO', 'FUNDAMENTO-DA-REVISAO', 'occasional_support', 'Apoio pontual'] as $marker) {
            $this->assertStringNotContainsString($marker, $body, $marker);
        }
    }

    #[Test]
    public function goals_private_detail_the_responsible_who_does_not_accompany_reads_nothing(): void
    {
        $goal = $this->goalOn($this->school, $this->mine, attributes: ['share_with_class_teachers' => true]);

        $this->actAs($this->head, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertNotFound();
        $this->actAs($this->head, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();

        foreach (['/acompanhamento', '/acompanhamento/objetivos', '/acompanhamento/organizacao'] as $page) {
            $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', $this->propsJson($this->actAs($this->head, $this->school)->get($page)->assertOk()), $page);
        }
    }

    // --- GOALS_HISTORY -------------------------------------------------------------

    #[Test]
    public function goals_history_after_the_anchor_ends_others_read_existence_period_state_and_what_was_shared(): void
    {
        $unshared = $this->goalOn($this->school, $this->mine, attributes: ['description' => 'OBJETIVO-NAO-PARTILHADO', 'due_on' => '2026-12-01']);
        $shared = $this->goalOn($this->school, $this->mine, attributes: ['description' => 'OBJETIVO-PARTILHADO', 'share_with_class_teachers' => true]);
        $this->observationOn($this->school, $unshared, $this->professional);
        $this->reviewOn($this->school, $unshared, $this->professional);

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->mine->ulid}/terminar")->assertRedirect();

        $props = AssertableInertia::fromTestResponse($this->actAs($this->colleague, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}"))->toArray()['props'];
        $goals = collect($props['goals'])->keyBy('ulid');

        $history = $goals[$unshared->ulid];
        $this->assertFalse($history['active']);
        $this->assertFalse($history['full']);
        $this->assertFalse($history['can_write']);
        $this->assertNull($history['description']);
        $this->assertSame('Leitura', $history['area_label']);
        $this->assertSame('2026-12-01', $history['due_on']);
        $this->assertSame('Em curso', $history['status_label']);
        $this->assertSame('Profissional de Apoio', $history['author']);
        $this->assertSame('OBJETIVO-PARTILHADO', $goals[$shared->ulid]['description']);
        $this->assertSame('ESTRATEGIAS-DO-OBJETIVO', $goals[$shared->ulid]['strategies']);

        $body = $this->studentPage($this->colleague);
        foreach (['OBJETIVO-NAO-PARTILHADO', 'SITUACAO-INICIAL', 'NOTA-DA-OBSERVACAO', 'FUNDAMENTO-DA-REVISAO'] as $marker) {
            $this->assertStringNotContainsString($marker, $body, $marker);
        }

        // And no longer reaches the class teachers: what they read is the CURRENT accompaniment.
        $this->assertStringNotContainsString('OBJETIVO-PARTILHADO', $this->evolution($this->teacher));
    }

    // --- GOALS_HISTORY_DETAIL ------------------------------------------------------

    #[Test]
    public function goals_history_detail_the_author_reads_their_own_history_in_full_and_writes_none(): void
    {
        $goal = $this->goalOn($this->school, $this->mine, attributes: ['description' => 'O-MEU-OBJETIVO-ANTIGO']);
        $this->observationOn($this->school, $goal, $this->professional);

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->mine->ulid}/terminar")->assertRedirect();
        // A new accompaniment of the same student by the same professional (D8).
        $this->accompany($this->school, $this->student, $this->professional, $this->head, ['starts_on' => '2026-10-15']);

        $response = $this->actAs($this->professional, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertOk();
        $goalProps = AssertableInertia::fromTestResponse($response)->toArray()['props']['goal'];

        $this->assertTrue($goalProps['full']);
        $this->assertFalse($goalProps['can_write']);
        $this->assertSame('O-MEU-OBJETIVO-ANTIGO', $goalProps['description']);
        $this->assertSame('NOTA-DA-OBSERVACAO', $goalProps['observations'][0]['note']);
        $this->assertFalse($goalProps['observations'][0]['can_remove']);

        $this->actAs($this->professional, $this->school)
            ->post("/acompanhamento/objetivos/{$goal->ulid}/observacoes", ['autonomy_level' => 'independent'])
            ->assertForbidden();
    }

    #[Test]
    public function goals_history_detail_nobody_else_reads_the_unshared_text_of_a_history_goal(): void
    {
        $goal = $this->goalOn($this->school, $this->mine, attributes: ['description' => 'TEXTO-DE-HISTORIA']);
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->mine->ulid}/terminar")->assertRedirect();

        $body = $this->propsJson($this->actAs($this->colleague, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertOk());

        $this->assertStringNotContainsString('TEXTO-DE-HISTORIA', $body);
        $this->assertStringNotContainsString('SITUACAO-INICIAL', $body);
    }

    #[Test]
    public function nothing_of_a_goal_reaches_the_page_title_nor_a_search(): void
    {
        $goal = $this->goalOn($this->school, $this->mine);

        $html = $this->actAs($this->professional, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->getContent();
        preg_match('/<title[^>]*>([^<]*)<\/title>/', (string) $html, $title);
        $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', $title[1] ?? '');
        $this->assertStringNotContainsString('Aluno Fictício Leitura', $title[1] ?? '');

        // Encrypted at rest: the column never holds the text in clear.
        $raw = (string) DB::table('student_goals')->where('id', $goal->id)->value('description');
        $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', $raw);
        $this->assertSame('DESCRICAO-DO-OBJETIVO', $this->inTenant($this->school, fn (): ?string => StudentGoal::query()->find($goal->id)?->description));
    }
}

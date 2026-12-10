<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\TimetableActivity;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsDiaryTagFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A TABELA DE LEITURA DO DIÁRIO COM ETIQUETAS (decisão 4; linhas `DIARY_*` de
 * StudentReadingTable): um teste por tipo, permitido e negado.
 *
 *  - as etiquetas de uma sessão são do autor, como o sumário;
 *  - a apreciação e os objetivos trabalhados de UM aluno são da fatia dele: lê-os quem o
 *    acompanha hoje; os professores da turma não — nem com a observação partilhada;
 *  - as etiquetas pessoais são do dono; as do sistema leem-se por todos.
 *
 * Atores numa instituição: a autora (acompanha o aluno 1), um colega que também o acompanha,
 * a professora da turma, o responsável que não acompanha.
 */
class DiaryReadingTableTest extends TestCase
{
    use BuildsDiaryTagFixtures;
    use BuildsGoalFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $author;

    private User $colleague;

    private User $classTeacher;

    private Organization $school;

    private SchoolClass $class;

    private Student $one;

    private TimetableActivity $support;

    private StudentGoal $goal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Autora do Apoio');
        $this->colleague = $this->plainUser('Colega Que Acompanha');
        $this->classTeacher = $this->plainUser('Professora da Turma');

        $this->school = $this->institution($this->head, [$this->author, $this->colleague, $this->classTeacher]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->classTeacher->id => 'owner']);
        $this->one = $this->enrolled($this->school, $this->class, 'Aluno Um Fictício', number: 1);

        $anchor = $this->accompany($this->school, $this->one, $this->author, $this->head);
        $this->accompany($this->school, $this->one, $this->colleague, $this->head);
        // Partilhado com a turma: a turma lê o objetivo, nunca as sessões em que foi trabalhado.
        $this->goal = $this->goalOn($this->school, $anchor, attributes: ['description' => 'OBJETIVO-TRABALHADO', 'share_with_class_teachers' => true]);

        $tag = $this->personalTag($this->school, $this->author, 'ETIQUETA-DA-AUTORA');

        $this->support = $this->support($this->author, $this->school);
        $this->join($this->school, $this->support, $this->one);

        $this->saveSession($this->author, $this->school, $this->support, '2026-10-13', 'done', [
            'summary' => 'SUMARIO-DA-SESSAO',
            'tags' => [$tag->ulid, $this->systemTag('reading_reeducation')->ulid],
            'participants' => [[
                'student' => $this->one->ulid,
                'appraisal' => 'above_expected',
                'goals' => [$this->goal->ulid],
                // A observação individual PARTILHADA: a apreciação não vai com ela.
                'observation' => 'OBS-PARTILHADA',
                'share' => true,
            ]],
        ])->assertSessionHasNoErrors();
    }

    private function progressUrl(): string
    {
        $enrollment = $this->inTenant($this->school, fn () => Enrollment::query()->where('student_id', $this->one->id)->firstOrFail());

        return "/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}";
    }

    #[Test]
    public function the_declaration_matches_what_is_tested(): void
    {
        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::DIARY_SESSION_TAGS));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::DIARY_SESSION_TAGS));
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::DIARY_APPRAISAL));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::DIARY_APPRAISAL));
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::DIARY_WORKED_GOALS));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::DIARY_WORKED_GOALS));
        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::DIARY_PERSONAL_TAGS));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::DIARY_PERSONAL_TAGS));
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::DIARY_SYSTEM_TAGS));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::DIARY_SYSTEM_TAGS));
    }

    // ------------------------------------------------------------- DIARY_SESSION_TAGS

    #[Test]
    public function the_tags_of_a_session_are_read_by_its_author_only(): void
    {
        $author = $this->propsJson($this->actAs($this->author, $this->school)->get('/acompanhamento/diario?from=2026-09-01&to=2027-06-30')->assertOk());
        $this->assertStringContainsString('ETIQUETA-DA-AUTORA', $author);

        $colleague = $this->propsJson($this->actAs($this->colleague, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")->assertOk());
        $teacher = $this->propsJson($this->actAs($this->classTeacher, $this->school)->get($this->progressUrl())->assertOk());

        foreach ([$colleague, $teacher] as $body) {
            $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $body);
            $this->assertStringNotContainsString('Reeducação da leitura', $body);
            $this->assertStringNotContainsString('SUMARIO-DA-SESSAO', $body);
        }
    }

    // ---------------------------------------------------------------- DIARY_APPRAISAL

    #[Test]
    public function the_appraisal_is_read_by_who_accompanies_the_student_and_never_by_the_class_teacher(): void
    {
        $this->actAs($this->colleague, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('interventions.0.appraisal', 'above_expected')
                ->where('interventions.0.appraisal_label', 'Acima do esperado'));

        $response = $this->actAs($this->classTeacher, $this->school)->get($this->progressUrl())->assertOk();
        $body = $this->propsJson($response);

        // A observação partilhada chega; a apreciação, não.
        $this->assertStringContainsString('OBS-PARTILHADA', $body);
        $this->assertStringNotContainsString('above_expected', $body);
        $this->assertStringNotContainsString('Acima do esperado', $body);
    }

    // ------------------------------------------------------------- DIARY_WORKED_GOALS

    #[Test]
    public function the_worked_goals_are_read_by_who_accompanies_the_student_and_never_with_the_sessions_by_the_class_teacher(): void
    {
        $this->actAs($this->colleague, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('interventions.0.worked_goals.0.description', 'OBJETIVO-TRABALHADO'));

        // A professora da turma lê o objetivo partilhado (bloco «Acompanhamento»), nunca as sessões.
        $this->actAs($this->classTeacher, $this->school)->get($this->progressUrl())
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sharedGoals.0.description', 'OBJETIVO-TRABALHADO')
                ->missing('interventions.0.worked_goals'));
        $this->assertStringNotContainsString('worked_goals', $this->propsJson($this->actAs($this->classTeacher, $this->school)->get($this->progressUrl())));

        // O responsável que não acompanha não abre a ficha.
        $this->actAs($this->head, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")->assertNotFound();
    }

    #[Test]
    public function ending_the_accompaniment_revokes_the_slice_on_the_next_request(): void
    {
        $this->inTenant($this->school, function (): void {
            Accompaniment::query()->where('user_id', $this->colleague->id)->firstOrFail()
                ->forceFill(['ended_at' => now(), 'ended_by' => $this->head->id, 'ends_on' => '2026-10-15'])->save();
        });

        $this->actAs($this->colleague, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")->assertNotFound();
    }

    // ------------------------------------------------- DIARY_PERSONAL_TAGS e DIARY_SYSTEM_TAGS

    #[Test]
    public function personal_tags_are_read_by_their_owner_only_and_system_tags_by_everybody(): void
    {
        foreach ([$this->colleague, $this->classTeacher, $this->head] as $viewer) {
            $response = $this->actAs($viewer, $this->school)->get('/acompanhamento/etiquetas')->assertOk();
            $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $this->propsJson($response));
            $this->assertStringContainsString('Reeducação da leitura', $this->propsJson($response));

            $diary = $this->propsJson($this->actAs($viewer, $this->school)->get('/acompanhamento/diario')->assertOk());
            $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $diary);
        }

        $this->assertStringContainsString('ETIQUETA-DA-AUTORA', $this->propsJson($this->actAs($this->author, $this->school)->get('/acompanhamento/etiquetas')));
    }
}

<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\PedagogicalResource;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsResourceFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A REUTILIZAÇÃO DOS RECURSOS NAS INTERVENÇÕES (E13, EE17; §10.23): referir recursos num objetivo e
 * numa sessão do diário, e a PARTILHA CONTEXTUAL — quem lê o objetivo por inteiro vê o título, o tipo
 * e a ligação de cada recurso referido, só por causa da referência. Linhas `RESOURCES_*` de
 * StudentReadingTable, uma a uma. SÓ DADOS FICTÍCIOS.
 *
 * Atores numa instituição: duas profissionais que acompanham o mesmo aluno, a professora da turma, o
 * responsável.
 */
class PedagogicalResourceLinksTest extends TestCase
{
    use BuildsGoalFixtures;
    use BuildsResourceFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $professional;

    private User $colleague;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $mine;

    private PedagogicalResource $privateOfMine;

    private PedagogicalResource $otherPrivateOfMine;

    private PedagogicalResource $sharedByColleague;

    private PedagogicalResource $privateOfColleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora da Turma');
        $this->professional = $this->plainUser('Profissional de Apoio');
        $this->colleague = $this->plainUser('Segunda Profissional');
        $this->school = $this->institution($this->head, [$this->teacher, $this->professional, $this->colleague]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Recursos', number: 1);
        $this->mine = $this->accompany($this->school, $this->student, $this->professional, $this->head);
        $this->accompany($this->school, $this->student, $this->colleague, $this->head, ['responsibility' => 'tutoring']);

        $this->privateOfMine = $this->resourceOf($this->school, $this->professional, 'TITULO-PRIVADO-REFERIDO', [
            'kind' => 'material', 'url' => 'https://exemplo.test/privado', 'description' => 'DESCRICAO-NUNCA-SAI', 'source' => 'FONTE-NUNCA-SAI',
        ], [['free', 'ETIQUETA-NUNCA-SAI']]);
        $this->otherPrivateOfMine = $this->resourceOf($this->school, $this->professional, 'OUTRO-PRIVADO');
        $this->sharedByColleague = $this->resourceOf($this->school, $this->colleague, 'PARTILHADO-PELA-COLEGA', ['shared_at' => now()]);
        $this->privateOfColleague = $this->resourceOf($this->school, $this->colleague, 'PRIVADO-DA-COLEGA');
    }

    /**
     * @return array<string, mixed>
     */
    private function goalPage(User $viewer, StudentGoal $goal): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertOk())->toArray()['props'];
    }

    private function createGoal(array $resources): StudentGoal
    {
        $this->actAs($this->professional, $this->school)->post("/acompanhamento/alunos/{$this->student->ulid}/objetivos", [
            'description' => 'Ler instruções curtas', 'resources' => $resources,
        ])->assertSessionHasNoErrors();

        return $this->inTenant($this->school, fn () => StudentGoal::query()->latest('id')->firstOrFail());
    }

    // --------------------------------------------------------- objetivos: referir e ler

    #[Test]
    public function a_goal_references_own_and_shared_resources_and_the_audit_carries_only_counts(): void
    {
        $goal = $this->createGoal([$this->privateOfMine->ulid, $this->sharedByColleague->ulid]);

        $this->assertSame(
            [[$this->privateOfMine->id, $this->professional->id], [$this->sharedByColleague->id, $this->professional->id]],
            DB::table('student_goal_resources')->where('student_goal_id', $goal->id)->orderBy('id')->get()->map(fn ($row) => [(int) $row->pedagogical_resource_id, (int) $row->added_by])->all(),
        );

        $event = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'student_goal.resources_changed')->sole());
        $this->assertSame(['added' => 2, 'removed' => 0], $event->properties);
    }

    #[Test]
    public function resources_goal_references_who_reads_the_goal_sees_title_kind_and_link_only(): void
    {
        $goal = $this->createGoal([$this->privateOfMine->ulid]);

        // A colega que acompanha o mesmo aluno lê o objetivo por inteiro — e o recurso referido,
        // mesmo sendo privado da autora: só o título, o tipo e a ligação.
        $props = $this->goalPage($this->colleague, $goal);
        $this->assertSame([[
            'ulid' => $this->privateOfMine->ulid, 'title' => 'TITULO-PRIVADO-REFERIDO', 'kind' => 'material', 'kind_label' => 'Material',
            'url' => 'https://exemplo.test/privado', 'archived' => false, 'private' => true, 'own' => false,
        ]], $props['goal']['resources']);
        $json = (string) json_encode($props, JSON_UNESCAPED_UNICODE);
        foreach (['DESCRICAO-NUNCA-SAI', 'FONTE-NUNCA-SAI', 'ETIQUETA-NUNCA-SAI'] as $never) {
            $this->assertStringNotContainsString($never, $json);
        }

        // Por causa da referência, não da biblioteca: a colega continua sem o ver na sua biblioteca.
        $this->assertStringNotContainsString('TITULO-PRIVADO-REFERIDO', $this->propsJson($this->actAs($this->colleague, $this->school)->get('/acompanhamento/biblioteca')));
        $this->actAs($this->colleague, $this->school)->get("/acompanhamento/biblioteca/{$this->privateOfMine->ulid}/editar")->assertNotFound();

        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::RESOURCES_GOAL_REFERENCES));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::RESOURCES_GOAL_REFERENCES));
    }

    #[Test]
    public function resources_goal_references_never_reach_the_class_teachers_nor_the_head(): void
    {
        $goal = $this->createGoal([$this->privateOfMine->ulid, $this->sharedByColleague->ulid]);
        $this->inTenant($this->school, fn () => $goal->forceFill(['share_with_class_teachers' => true])->save());

        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());
        $evolution = $this->propsJson($this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")->assertOk());
        $this->assertStringContainsString('Ler instruções curtas', $evolution, 'O objetivo partilhado chega à turma…');
        $this->assertStringNotContainsString('TITULO-PRIVADO-REFERIDO', $evolution, '…mas os recursos referidos não.');
        $this->assertStringNotContainsString('PARTILHADO-PELA-COLEGA', $evolution);

        $this->actAs($this->head, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertNotFound();
        $this->actAs($this->teacher, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertNotFound();
    }

    #[Test]
    public function only_own_or_shared_resources_can_be_referenced_and_a_refusal_saves_nothing(): void
    {
        foreach ([$this->privateOfColleague->ulid, '01JZZZZZZZZZZZZZZZZZZZZZZZ'] as $ulid) {
            $this->actAs($this->professional, $this->school)->post("/acompanhamento/alunos/{$this->student->ulid}/objetivos", [
                'description' => 'Objetivo que não se grava', 'resources' => [$ulid],
            ])->assertSessionHasErrors(['resources' => 'O recurso indicado não existe.']);
        }

        $this->assertSame(0, DB::table('student_goals')->count(), 'Um 422 nunca deixa um objetivo meio gravado.');

        // Um recurso de outra organização responde como um que não existe.
        [$stranger, $elsewhere] = $this->personalAccount('Professora de Outra Organização');
        $foreign = $this->resourceOf($elsewhere, $stranger, 'DE-OUTRA-ORGANIZACAO');
        $this->actAs($this->professional, $this->school)->post("/acompanhamento/alunos/{$this->student->ulid}/objetivos", [
            'description' => 'Outro', 'resources' => [$foreign->ulid],
        ])->assertSessionHasErrors('resources');
    }

    #[Test]
    public function a_colleague_keeps_an_existing_private_reference_but_cannot_add_another_private_one(): void
    {
        $goal = $this->createGoal([$this->privateOfMine->ulid]);

        // A colega guarda o objetivo com a referência que já lá estava (privada da autora): fica.
        $this->actAs($this->colleague, $this->school)->put("/acompanhamento/objetivos/{$goal->ulid}", [
            'description' => 'Ler instruções curtas e longas', 'resources' => [$this->privateOfMine->ulid, $this->sharedByColleague->ulid, $this->privateOfColleague->ulid],
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, DB::table('student_goal_resources')->where('student_goal_id', $goal->id)->count());

        // Mas não pode referir OUTRO recurso privado da autora (não o lê).
        $this->actAs($this->colleague, $this->school)->put("/acompanhamento/objetivos/{$goal->ulid}", [
            'description' => 'Texto que não se grava', 'resources' => [$this->otherPrivateOfMine->ulid],
        ])->assertSessionHasErrors('resources');
        $this->assertSame('Ler instruções curtas e longas', $goal->fresh()?->description);

        // Sem `resources` no pedido, as referências não mudam.
        $this->actAs($this->professional, $this->school)->put("/acompanhamento/objetivos/{$goal->ulid}", ['description' => 'Só o texto'])->assertSessionHasNoErrors();
        $this->assertSame(3, DB::table('student_goal_resources')->where('student_goal_id', $goal->id)->count());
    }

    #[Test]
    public function removing_the_reference_stops_the_reading_and_archiving_keeps_it_as_history(): void
    {
        $goal = $this->createGoal([$this->privateOfMine->ulid, $this->sharedByColleague->ulid]);

        // A colega arquiva o seu recurso partilhado: a referência continua legível, marcada.
        $this->actAs($this->colleague, $this->school)->post("/acompanhamento/biblioteca/{$this->sharedByColleague->ulid}/arquivar")->assertSessionHasNoErrors();
        $rows = collect($this->goalPage($this->professional, $goal)['goal']['resources'])->keyBy('title');
        $this->assertTrue($rows['PARTILHADO-PELA-COLEGA']['archived']);
        // …e quem a referiu pode manter a referência, mas um arquivado não se refere de novo.
        $this->actAs($this->professional, $this->school)->put("/acompanhamento/objetivos/{$goal->ulid}", [
            'description' => 'Ler instruções curtas', 'resources' => [$this->privateOfMine->ulid, $this->sharedByColleague->ulid],
        ])->assertSessionHasNoErrors();
        $other = $this->createGoal([]);
        $this->actAs($this->professional, $this->school)->put("/acompanhamento/objetivos/{$other->ulid}", [
            'description' => 'Outro', 'resources' => [$this->sharedByColleague->ulid],
        ])->assertSessionHasErrors('resources');

        // Retirar a referência acaba com a leitura no pedido seguinte.
        $this->actAs($this->professional, $this->school)->put("/acompanhamento/objetivos/{$goal->ulid}", [
            'description' => 'Ler instruções curtas', 'resources' => [$this->sharedByColleague->ulid],
        ])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('TITULO-PRIVADO-REFERIDO', (string) json_encode($this->goalPage($this->colleague, $goal), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, DB::table('pedagogical_resources')->where('id', $this->privateOfMine->id)->count(), 'O recurso nunca se apaga.');
    }

    #[Test]
    public function the_history_of_another_author_does_not_show_the_references(): void
    {
        $goal = $this->createGoal([$this->privateOfMine->ulid]);
        $this->inTenant($this->school, fn () => $this->mine->forceFill(['ends_on' => '2026-10-14', 'ended_at' => now()])->save());

        // A colega continua a acompanhar: lê o objetivo como história de outra autora, sem o texto
        // nem as referências.
        $props = $this->goalPage($this->colleague, $goal);
        $this->assertFalse($props['goal']['full']);
        $this->assertSame([], $props['goal']['resources']);
    }

    // --------------------------------------------------------------------- sessões

    #[Test]
    public function resources_session_references_a_session_references_resources_and_only_its_author_reads_them(): void
    {
        $support = $this->support($this->professional, $this->school);
        $this->join($this->school, $support, $this->student);

        $this->saveSession($this->professional, $this->school, $support, '2026-10-13', 'done', [
            'resources' => [$this->privateOfMine->ulid, $this->sharedByColleague->ulid],
            'participants' => [['student' => $this->student->ulid, 'observation' => 'Comentário fictício', 'share' => true]],
        ])->assertSessionHasNoErrors();

        $session = $this->sessionOf($this->school, $support, '2026-10-13');
        $this->assertSame(2, DB::table('timetable_activity_session_resources')->where('timetable_activity_session_id', $session?->id)->count());

        $this->actAs($this->professional, $this->school)->get('/acompanhamento/diario')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('weekItems.0.resources.0.title', 'TITULO-PRIVADO-REFERIDO')
                ->where('weekItems.0.resources.1.title', 'PARTILHADO-PELA-COLEGA'));

        // Quem acompanha o mesmo aluno lê a fatia dele, não o registo da sessão.
        $this->assertStringNotContainsString('TITULO-PRIVADO-REFERIDO', $this->propsJson($this->actAs($this->colleague, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk()));
        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::RESOURCES_SESSION_REFERENCES));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::RESOURCES_SESSION_REFERENCES));

        // Um recurso privado de outra pessoa nunca se refere; tirar todos não apaga nada da biblioteca.
        $this->actAs($this->professional, $this->school)->put("/acompanhamento/diario/sessoes/{$session?->ulid}", ['action' => 'save', 'resources' => [$this->privateOfColleague->ulid]])
            ->assertSessionHasErrors(['resources' => 'O recurso indicado não existe.']);
        $this->actAs($this->professional, $this->school)->put("/acompanhamento/diario/sessoes/{$session?->ulid}", ['action' => 'save', 'resources' => []])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('timetable_activity_session_resources')->count());
        $this->assertSame(4, DB::table('pedagogical_resources')->count());

        $event = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'like', 'support_session.%')->oldest('id')->firstOrFail());
        $this->assertSame(2, $event->properties['resources']);
        $this->assertStringNotContainsString('TITULO-PRIVADO', (string) json_encode($event->properties, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function a_session_with_only_resources_is_a_session_with_records_and_the_lessons_route_refuses_them(): void
    {
        $support = $this->support($this->professional, $this->school);
        $this->join($this->school, $support, $this->student);

        $this->saveSession($this->professional, $this->school, $support, '2026-10-13', 'save', ['resources' => [$this->privateOfMine->ulid]])->assertSessionHasNoErrors();
        $session = $this->sessionOf($this->school, $support, '2026-10-13');
        $this->assertNotNull($session);
        $this->assertTrue($session->hasRecords());
        $this->assertSame(1, $this->inTenant($this->school, fn () => $session->newQuery()->whereKey($session->id)->withRecords()->count()));

        // Pelas rotas das «outras atividades» (módulo das aulas) os recursos são do Acompanhamento: nunca entram.
        $this->actAs($this->professional, $this->school)->post('/activity-sessions', [
            'activity_ulid' => $support->ulid, 'occurs_on' => '2026-10-20', 'action' => 'done', 'resources' => [$this->sharedByColleague->ulid],
        ]);
        $this->assertSame(1, DB::table('timetable_activity_session_resources')->count());
    }

    // ------------------------------------------------------------------- migração

    #[Test]
    public function the_migration_refuses_to_go_back_with_data_and_goes_back_when_empty(): void
    {
        $migration = require base_path('database/migrations/2026_12_25_000100_create_pedagogical_resources_tables.php');

        try {
            $migration->down();
            $this->fail('A reversão devia recusar-se com recursos gravados.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        DB::table('pedagogical_resource_tags')->delete();
        DB::table('pedagogical_resources')->delete();

        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('pedagogical_resources'));
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('student_goal_resources'));

        $migration->up();
        $migration->up();
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('timetable_activity_session_resources'));
    }
}

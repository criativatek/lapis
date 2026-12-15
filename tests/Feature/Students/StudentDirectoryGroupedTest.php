<?php

namespace Tests\Feature\Students;

use App\Http\Controllers\StudentDirectoryController;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * «Alunos → Por turma» e a correção do nome a partir do painel. Dados fictícios.
 */
class StudentDirectoryGroupedTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $colleague;

    private Organization $school;

    private SchoolClass $classA;

    private SchoolClass $classB;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de criar dados.
        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Fictícia');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->school = $this->institution($this->head, [$this->teacher, $this->colleague]);
        $this->classA = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->classB = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'co_teacher']);
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = [], ?User $user = null): array
    {
        $props = [];

        $this->actAs($user ?? $this->teacher, $this->school)
            ->get('/students?'.http_build_query($query + ['view' => 'class']))
            ->assertOk()
            ->assertInertia(function ($page) use (&$props): void {
                $page->component('students/Index');
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, list<string>> chave do grupo => nomes por ordem
     */
    private function groupNames(array $query = [], ?User $user = null): array
    {
        $out = [];

        foreach ($this->props($query, $user)['groups'] as $group) {
            $out[$group['label']] = array_column($group['students'], 'name');
        }

        return $out;
    }

    // -------------------------------------------------------------- grupos

    #[Test]
    public function every_group_is_complete_in_roll_order_and_the_shared_student_keeps_one_identity(): void
    {
        $ana = $this->enrolled($this->school, $this->classA, 'Ana Fictícia', number: 2);
        $this->enrolled($this->school, $this->classA, 'Bruno Fictício', number: 1);
        $this->enrolled($this->school, $this->classA, 'Sem Número Fictício');
        $this->inTenant($this->school, fn () => Enrollment::factory()->recycle($this->school)->create([
            'class_id' => $this->classB->id, 'student_id' => $ana->id, 'class_number' => 5,
        ]));
        $this->enrolled($this->school, $this->classB, 'Carla Fictícia', number: 1);

        $props = $this->props();

        $this->assertFalse($props['truncated']);
        $this->assertSame('class', $props['view']);
        $this->assertNull($props['students']);

        $byLabel = collect($props['groups'])->keyBy('label');
        $this->assertSame(['Bruno Fictício', 'Ana Fictícia', 'Sem Número Fictício'], array_column($byLabel['7.º A']['students'], 'name'));
        $this->assertSame(3, $byLabel['7.º A']['count']);
        $this->assertSame(['Carla Fictícia', 'Ana Fictícia'], array_column($byLabel['8.º B']['students'], 'name'));

        // Mesma identidade nos dois grupos.
        $anaRows = collect($props['groups'])->flatMap(fn ($g) => $g['students'])->where('name', 'Ana Fictícia');
        $this->assertCount(2, $anaRows);
        $this->assertSame([$ana->ulid], $anaRows->pluck('student_ulid')->unique()->values()->all());
        $this->assertSame(['2026/2027'], collect($props['groups'])->pluck('academic_year')->unique()->all());
    }

    #[Test]
    public function a_colleagues_turma_never_becomes_a_group(): void
    {
        $this->enrolled($this->school, $this->classA, 'Aluno Meu', number: 1);
        $theirs = $this->makeClass($this->school, '9.º C', [$this->colleague->id => 'owner']);
        $this->enrolled($this->school, $theirs, 'Aluno Da Colega', number: 1);

        $names = $this->groupNames();

        $this->assertSame(['7.º A'], array_keys($names));
        $this->assertSame(['9.º C'], array_keys($this->groupNames(user: $this->colleague)));
    }

    #[Test]
    public function the_filters_narrow_the_groups(): void
    {
        $this->enrolled($this->school, $this->classA, 'Ana Fictícia', number: 1);
        $this->enrolled($this->school, $this->classA, 'Saída Fictícia', status: 'transferred_out', number: 2);
        $this->enrolled($this->school, $this->classB, 'Carla Fictícia', number: 1);

        $this->assertSame(['7.º A' => ['Ana Fictícia']], $this->groupNames(['q' => 'Ana Fictícia']));
        $this->assertSame(['7.º A' => ['Ana Fictícia', 'Saída Fictícia']], $this->groupNames(['class' => $this->classA->ulid]));
        $this->assertSame(['7.º A' => ['Saída Fictícia']], $this->groupNames(['status' => 'transferred_out']));
        $this->assertSame([], $this->groupNames(['q' => 'Ninguém Fictício']));
    }

    #[Test]
    public function the_accompanied_without_turma_group_appears_only_when_the_area_is_on_and_nothing_narrows_by_turma(): void
    {
        $this->enrolled($this->school, $this->classA, 'Aluno Da Turma', number: 1);
        $alsoEnrolled = $this->enrolled($this->school, $this->classB, 'Aluno Em Ambos', number: 1);
        $only = $this->unenrolled($this->school, 'Aluno Só Acompanhado');
        $colleaguesStudent = $this->enrolled($this->school, $this->makeClass($this->school, '9.º C', [$this->colleague->id => 'owner']), 'Aluno Da Colega', number: 1);
        $this->accompany($this->school, $only, $this->teacher, $this->head);
        $this->accompany($this->school, $alsoEnrolled, $this->teacher, $this->head);
        $this->accompany($this->school, $colleaguesStudent, $this->teacher, $this->head);

        $groups = collect($this->props()['groups'])->keyBy('label');

        // Quem é acompanhado E está numa turma sua fica na turma; o da turma da colega, sem turma sua, vai para o grupo.
        $this->assertSame(['Aluno Só Acompanhado', 'Aluno Da Colega'], array_column($groups['Acompanhados sem turma']['students'], 'name'));
        $this->assertSame(2, $groups['Acompanhados sem turma']['count']);
        $this->assertSame(
            $only->ulid,
            $groups['Acompanhados sem turma']['students'][0]['student_ulid'],
        );
        $this->assertContains('Aluno Em Ambos', array_column($groups['8.º B']['students'], 'name'));
        $this->assertNotContains('Aluno Em Ambos', array_column($groups['Acompanhados sem turma']['students'], 'name'));
        // Nada identifica a turma da colega.
        $this->assertStringNotContainsString('9.º C', (string) json_encode($groups->all()));

        // Um filtro de turma é uma pergunta sobre turmas: o grupo sai.
        $this->assertArrayNotHasKey('Acompanhados sem turma', $this->groupNames(['class' => $this->classA->ulid]));
        $this->assertArrayNotHasKey('Acompanhados sem turma', $this->groupNames(['status' => 'active']));
    }

    #[Test]
    public function without_the_area_there_is_no_accompanied_group(): void
    {
        $this->grantAccompaniment($this->school, false);
        $this->enrolled($this->school, $this->classA, 'Aluno Da Turma', number: 1);
        $this->accompany($this->school, $this->unenrolled($this->school, 'Aluno Só Acompanhado'), $this->teacher, $this->head);

        $this->assertSame(['7.º A'], array_keys($this->groupNames()));
    }

    #[Test]
    public function a_list_that_does_not_fit_is_cut_between_groups_never_inside_one_and_says_so(): void
    {
        $this->app->bind(StudentDirectoryController::class, fn () => new class(app(CurrentOrganization::class), app(Entitlements::class), app(StudentAccess::class)) extends StudentDirectoryController
        {
            protected function groupedRowCap(): int
            {
                return 3;
            }
        });

        $this->enrolled($this->school, $this->classA, 'Ana Fictícia', number: 1);
        $this->enrolled($this->school, $this->classA, 'Bruno Fictício', number: 2);
        $this->enrolled($this->school, $this->classB, 'Carla Fictícia', number: 1);
        $this->enrolled($this->school, $this->classB, 'Diogo Fictício', number: 2);

        $props = $this->props();

        $this->assertTrue($props['truncated']);
        $this->assertCount(1, $props['groups']);
        $this->assertSame('7.º A', $props['groups'][0]['label']);
        $this->assertCount(2, $props['groups'][0]['students']);
        $this->assertSame(2, $props['groups'][0]['count']);
    }

    #[Test]
    public function a_list_that_fits_is_not_marked_truncated(): void
    {
        $this->enrolled($this->school, $this->classA, 'Ana Fictícia', number: 1);

        $this->assertFalse($this->props()['truncated']);
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_the_students(): void
    {
        $this->enrolled($this->school, $this->classA, 'Ana Fictícia', number: 1);
        $this->actAs($this->teacher, $this->school);

        DB::enableQueryLog();
        $this->props();
        $few = count(DB::getQueryLog());
        DB::flushQueryLog();

        foreach (range(1, 8) as $n) {
            $this->enrolled($this->school, $this->classB, "Aluno Fictício {$n}", number: $n);
        }
        DB::flushQueryLog();
        $this->props();
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Mais uma turma e oito alunos: no máximo as consultas fixas de um grupo a mais, nunca uma por aluno.
        $this->assertLessThanOrEqual($few + 2, $many);
    }

    #[Test]
    public function the_plain_list_is_unchanged_and_asking_for_it_explicitly_works(): void
    {
        $this->enrolled($this->school, $this->classA, 'Ana Fictícia', number: 1);

        $this->actAs($this->teacher, $this->school)->get('/students?view=list')->assertOk()
            ->assertInertia(fn ($page) => $page->where('view', 'list')->where('groups', null)->has('students.data', 1));
        $this->actAs($this->teacher, $this->school)->get('/students')->assertOk()
            ->assertInertia(fn ($page) => $page->where('view', 'list')->has('students.data', 1));
    }

    // ------------------------------------------------------ pode editar?

    #[Test]
    public function the_edit_flag_follows_who_may_edit_through_the_turma(): void
    {
        $observed = $this->makeClass($this->school, '9.º C', [$this->teacher->id => 'observer', $this->colleague->id => 'owner']);
        $archived = $this->makeClass($this->school, '6.º D', [$this->teacher->id => 'owner']);
        $this->inTenant($this->school, fn () => $archived->forceFill(['archived_at' => now()])->save());

        $this->enrolled($this->school, $this->classA, 'Aluno Da Titular', number: 1);
        $this->enrolled($this->school, $observed, 'Aluno Observado', number: 1);
        $this->enrolled($this->school, $archived, 'Aluno Arquivado', number: 1);

        $flags = collect($this->props()['groups'])->flatMap(fn ($g) => $g['students'])->pluck('can_edit_identification', 'name')->all();

        $this->assertTrue($flags['Aluno Da Titular']);
        $this->assertFalse($flags['Aluno Observado']);
        $this->assertFalse($flags['Aluno Arquivado']);

        // Na lista, a mesma resposta.
        $rows = collect($this->actAs($this->teacher, $this->school)->get('/students?view=list')->original->getData()['page']['props']['students']['data'])
            ->pluck('can_edit_identification', 'name')->all();
        $this->assertTrue($rows['Aluno Da Titular']);
        $this->assertFalse($rows['Aluno Observado']);
    }

    // ------------------------------------------------- editar a identificação

    private function nameOf(Student $student): ?string
    {
        return StudentIdentity::withoutGlobalScope('organization')->where('student_id', $student->id)->value('display_name');
    }

    #[Test]
    public function a_teacher_who_edits_the_roster_renames_the_student_and_returns_to_the_directory(): void
    {
        $student = $this->enrolled($this->school, $this->classA, 'Nome Antigo Fictício', number: 1);
        $pseudonym = $student->pseudonym_code;
        $backTo = '/students?view=class&q=Nome';

        $this->actAs($this->teacher, $this->school)->get("/students/{$student->ulid}/identificacao?voltar=".urlencode($backTo))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('students/Identification')->where('student.name', 'Nome Antigo Fictício')->where('voltar', $backTo));

        $this->actAs($this->teacher, $this->school)->put("/students/{$student->ulid}/identificacao", ['name' => 'Nome Novo Fictício', 'voltar' => $backTo])
            ->assertRedirect($backTo);

        $this->assertSame('Nome Novo Fictício', $this->nameOf($student));
        $this->assertSame($pseudonym, $student->fresh()->pseudonym_code);
        $this->assertSame(1, DB::table('enrollments')->where('student_id', $student->id)->count());
        $this->assertSame(1, AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.student_identification_updated')->count());

        // E aparece já com o nome novo, no painel, nas duas vistas.
        $this->assertSame(['7.º A' => ['Nome Novo Fictício']], $this->groupNames());
    }

    #[Test]
    public function the_return_parameter_only_ever_leads_back_to_the_directory(): void
    {
        $student = $this->enrolled($this->school, $this->classA, 'Nome Antigo Fictício', number: 1);

        foreach (['https://exemplo.invalid/x', '//exemplo.invalid', '/classes', '/students/../admin', '/studentsX', '/students\\evil'] as $evil) {
            $this->actAs($this->teacher, $this->school)->put("/students/{$student->ulid}/identificacao", ['name' => 'Nome Fictício', 'voltar' => $evil])
                ->assertRedirect('/students');
        }
    }

    #[Test]
    public function an_empty_name_is_refused_and_nothing_changes(): void
    {
        $student = $this->enrolled($this->school, $this->classA, 'Nome Antigo Fictício', number: 1);

        $this->actAs($this->teacher, $this->school)->put("/students/{$student->ulid}/identificacao", ['name' => '   '])
            ->assertSessionHasErrors('name');

        $this->assertSame('Nome Antigo Fictício', $this->nameOf($student));
    }

    #[Test]
    public function an_observer_a_colleague_and_an_archived_turma_get_404_and_nothing_changes(): void
    {
        $student = $this->enrolled($this->school, $this->classA, 'Nome Antigo Fictício', number: 1);
        $observed = $this->makeClass($this->school, '9.º C', [$this->colleague->id => 'owner', $this->teacher->id => 'observer']);
        $viewOnly = $this->enrolled($this->school, $observed, 'Aluno Do Observador', number: 1);

        // Controlo negativo: uma colega sem relação com o aluno.
        $this->actAs($this->colleague, $this->school)->get("/students/{$student->ulid}/identificacao")->assertNotFound();
        $this->actAs($this->colleague, $this->school)->put("/students/{$student->ulid}/identificacao", ['name' => 'Intruso'])->assertNotFound();

        // Quem só observa a turma não corrige: pela turma também não corrige.
        $this->actAs($this->teacher, $this->school)->get("/students/{$viewOnly->ulid}/identificacao")->assertNotFound();
        $this->actAs($this->teacher, $this->school)->put("/students/{$viewOnly->ulid}/identificacao", ['name' => 'Intruso'])->assertNotFound();

        // Turma arquivada: só se consulta.
        $this->inTenant($this->school, fn () => $this->classA->forceFill(['archived_at' => now()])->save());
        $this->actAs($this->teacher, $this->school)->put("/students/{$student->ulid}/identificacao", ['name' => 'Intruso'])->assertNotFound();

        $this->assertSame('Nome Antigo Fictício', $this->nameOf($student));
        $this->assertSame('Aluno Do Observador', $this->nameOf($viewOnly));
    }

    #[Test]
    public function an_accompanied_student_without_turma_is_not_renamed_through_the_directory(): void
    {
        $only = $this->unenrolled($this->school, 'Só Acompanhado Fictício');
        $this->accompany($this->school, $only, $this->teacher, $this->head);

        $this->actAs($this->teacher, $this->school)->put("/students/{$only->ulid}/identificacao", ['name' => 'Intruso'])->assertNotFound();

        $this->assertSame('Só Acompanhado Fictício', $this->nameOf($only));
    }
}

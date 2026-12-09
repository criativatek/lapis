<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * O diretório «Alunos» com a segunda origem (E13): «alunos das minhas turmas ∪
 * os meus acompanhamentos vigentes», cada linha com a origem, sem entregar as
 * inscrições dos colegas como ligações navegáveis.
 */
class AccompanimentDirectoryTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $professional;

    private Organization $school;

    private SchoolClass $mine;

    private SchoolClass $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Fictícia');
        $this->professional = $this->plainUser('Profissional Fictícia');
        $this->school = $this->institution($this->head, [$this->teacher, $this->professional]);
        $this->mine = $this->makeClass($this->school, '7.º A', [$this->professional->id => 'owner']);
        $this->theirs = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'owner']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(User $user): array
    {
        $rows = [];

        $this->actAs($user, $this->school)->get('/students')->assertOk()
            ->assertInertia(function ($page) use (&$rows): void {
                $rows = $page->toArray()['props']['students']['data'];
            });

        return $rows;
    }

    #[Test]
    public function the_directory_is_the_union_of_own_classes_and_current_accompaniments(): void
    {
        $own = $this->enrolled($this->school, $this->mine, 'Aluno da Minha Turma', number: 1);
        $accompanied = $this->enrolled($this->school, $this->theirs, 'Aluno da Turma da Colega', number: 1);
        $unrelated = $this->enrolled($this->school, $this->theirs, 'Aluno Sem Relação', number: 2);
        $this->accompany($this->school, $accompanied, $this->professional, $this->head);

        $rows = collect($this->rows($this->professional))->keyBy('student_ulid');

        $this->assertEqualsCanonicalizing([$own->ulid, $accompanied->ulid], $rows->keys()->all());
        $this->assertNotContains($unrelated->ulid, $rows->keys()->all());
        $this->assertSame(['class'], $rows[$own->ulid]['origins']);
        $this->assertSame(['accompaniment'], $rows[$accompanied->ulid]['origins']);
    }

    #[Test]
    public function a_student_reached_both_ways_is_one_row_with_both_origins(): void
    {
        $student = $this->enrolled($this->school, $this->mine, 'Aluno Pelas Duas Vias', number: 1);
        $this->accompany($this->school, $student, $this->professional, $this->head);

        $rows = $this->rows($this->professional);

        $this->assertCount(1, $rows);
        $this->assertEqualsCanonicalizing(['class', 'accompaniment'], $rows[0]['origins']);
        $this->assertCount(1, $rows[0]['enrollments']);
    }

    #[Test]
    public function colleagues_enrolments_are_not_listed_or_linked(): void
    {
        $student = $this->enrolled($this->school, $this->theirs, 'Aluno da Colega', number: 1);
        $this->accompany($this->school, $student, $this->professional, $this->head);

        $row = $this->rows($this->professional)[0];

        $this->assertSame([], $row['enrollments']);
        $this->assertSame("/acompanhamento/alunos/{$student->ulid}", parse_url($row['accompaniment_href'], PHP_URL_PATH));
        $this->assertStringNotContainsString($this->theirs->ulid, (string) json_encode($row));
    }

    #[Test]
    public function an_ended_accompaniment_leaves_the_directory(): void
    {
        $student = $this->enrolled($this->school, $this->theirs, 'Aluno da Colega', number: 1);
        $this->accompany($this->school, $student, $this->professional, $this->head, ['ended_at' => now(), 'ends_on' => '2026-10-01']);

        $this->assertSame([], $this->rows($this->professional));
    }

    #[Test]
    public function a_class_filter_leaves_the_accompanied_only_students_out(): void
    {
        $this->enrolled($this->school, $this->mine, 'Aluno da Minha Turma', number: 1);
        $accompanied = $this->enrolled($this->school, $this->theirs, 'Aluno da Colega', number: 1);
        $this->accompany($this->school, $accompanied, $this->professional, $this->head);

        $this->actAs($this->professional, $this->school)->get('/students?class='.$this->mine->ulid)
            ->assertInertia(fn ($page) => $page->has('students.data', 1));
    }

    #[Test]
    public function the_responsible_and_class_neighbours_see_nobody_extra(): void
    {
        $student = $this->enrolled($this->school, $this->theirs, 'Aluno da Colega', number: 1);
        $this->accompany($this->school, $student, $this->professional, $this->head);

        $this->assertSame([], $this->rows($this->head));
        // The class teacher of the student's class sees it, through the class, with no accompaniment origin of her own.
        $rows = $this->rows($this->teacher);
        $this->assertSame(['class'], $rows[0]['origins']);
        $this->assertNull($rows[0]['accompaniment_href']);
    }

    #[Test]
    public function the_search_by_exact_name_and_pseudonym_reaches_an_accompanied_student(): void
    {
        $student = $this->enrolled($this->school, $this->theirs, 'Aluno Nome Exato', number: 1);
        $this->accompany($this->school, $student, $this->professional, $this->head);

        $this->actAs($this->professional, $this->school)->get('/students?q='.urlencode('Aluno Nome Exato'))
            ->assertInertia(fn ($page) => $page->has('students.data', 1));
        $this->actAs($this->professional, $this->school)->get('/students?q='.$student->pseudonym_code)
            ->assertInertia(fn ($page) => $page->has('students.data', 1));
    }

    #[Test]
    public function the_query_count_does_not_grow_with_the_number_of_accompanied_students(): void
    {
        $this->enrolled($this->school, $this->mine, 'Aluno Um', number: 1);
        $this->actAs($this->professional, $this->school)->get('/students')->assertOk();

        $count = function (): int {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $this->actAs($this->professional, $this->school)->get('/students')->assertOk();

            return $queries;
        };

        $first = $this->enrolled($this->school, $this->theirs, 'Aluno Acompanhado 1', number: 1);
        $this->accompany($this->school, $first, $this->professional, $this->head);
        $one = $count();

        foreach (range(2, 12) as $index) {
            $student = $this->enrolled($this->school, $this->theirs, "Aluno Acompanhado {$index}", number: $index);
            $this->accompany($this->school, $student, $this->professional, $this->head);
            $this->enrolled($this->school, $this->mine, "Aluno Próprio {$index}", number: $index);
        }

        $this->assertSame($one, $count());
    }
}

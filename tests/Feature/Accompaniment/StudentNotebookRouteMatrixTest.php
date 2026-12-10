<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentNotebookEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A MATRIZ DAS ROTAS DA CADERNETA PEDAGÓGICA (§10.21), contra cada ator: o autor; quem acompanha
 * o aluno; outro professor do aluno; o observador da turma; o professor de outra turma; o
 * responsável que não leciona nem acompanha; quem já acompanhou (terminado, ou com a data de
 * fim já passada); outra organização. Quem não abre a caderneta recebe 404 — nunca 403, nunca
 * um erro de validação que confirme que o aluno existe — e nada se escreve.
 */
class StudentNotebookRouteMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $author;

    private User $colleague;

    private User $observer;

    private User $professional;

    private User $otherClassTeacher;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $accompaniment;

    private StudentNotebookEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Professora Autora Fictícia');
        $this->colleague = $this->plainUser('Professor Coadjuvante Fictício');
        $this->observer = $this->plainUser('Observadora da Turma');
        $this->professional = $this->plainUser('Profissional de Apoio');
        $this->otherClassTeacher = $this->plainUser('Professora de Outra Turma');

        $this->school = $this->institution($this->head, [$this->author, $this->colleague, $this->observer, $this->professional, $this->otherClassTeacher]);
        $this->class = $this->makeClass($this->school, '7.º A', [
            $this->author->id => 'owner',
            $this->colleague->id => 'co_teacher',
            $this->observer->id => 'observer',
        ]);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Matriz', number: 1);
        $other = $this->makeClass($this->school, '9.º B', [$this->otherClassTeacher->id => 'owner']);
        $this->enrolled($this->school, $other, 'Aluna Fictícia de Outra Turma', number: 1);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->professional, $this->head);

        $this->actAs($this->author, $this->school)->post($this->base(), $this->payload('REGISTO-DA-MATRIZ', 'student_teachers'))->assertSessionHasNoErrors();
        $this->entry = $this->inTenant($this->school, fn () => StudentNotebookEntry::query()->sole());
    }

    private function base(?string $student = null): string
    {
        return '/acompanhamento/alunos/'.($student ?? $this->student->ulid).'/caderneta';
    }

    /** @return array<string, mixed> */
    private function payload(string $body, string $scope = 'private'): array
    {
        return ['kind' => 'achievement', 'body' => $body, 'occurred_on' => '2026-10-15', 'context' => 'general', 'scope' => $scope];
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    private function routes(?string $student = null, ?string $entry = null): array
    {
        $base = $this->base($student);
        $entry ??= $this->entry->ulid;

        return [
            'index' => ['GET', $base, []],
            'store' => ['POST', $base, $this->payload('TEXTO-DE-INTRUSO')],
            // Um pedido inválido: a quem não abre a caderneta, 404 antes da validação (sem eco).
            'invalid store' => ['POST', $base, ['kind' => 'nada']],
            'update' => ['PUT', "{$base}/{$entry}", $this->payload('TEXTO-DE-INTRUSO') + ['lock_version' => 0]],
            'destroy' => ['DELETE', "{$base}/{$entry}", []],
        ];
    }

    private function statusOf(User $actor, Organization $organization, string $method, string $uri, array $data = []): int
    {
        return $this->actAs($actor, $organization)->call($method, $uri, $data)->getStatusCode();
    }

    private function assertNotFoundEverywhere(User $actor, Organization $organization, ?string $student = null, ?string $entry = null): void
    {
        foreach ($this->routes($student, $entry) as $name => [$method, $uri, $data]) {
            $this->assertSame(404, $this->statusOf($actor, $organization, $method, $uri, $data), "{$name} como {$actor->name}");
        }

        $this->assertUntouched($actor);
    }

    private function assertUntouched(User $actor): void
    {
        $entries = StudentNotebookEntry::withoutGlobalScope('organization')->withTrashed()->get();
        $this->assertFalse($entries->contains(fn (StudentNotebookEntry $entry): bool => $entry->body === 'TEXTO-DE-INTRUSO'), "{$actor->name} escreveu ou mudou um registo.");
        $original = $entries->firstWhere('ulid', $this->entry->ulid);
        $this->assertSame('REGISTO-DA-MATRIZ', $original?->body, "{$actor->name} mudou o registo.");
        $this->assertNull($original->deleted_at, "{$actor->name} eliminou o registo.");
    }

    #[Test]
    public function another_organization_gets_404(): void
    {
        [$outsider, $own] = $this->personalAccount('Profissional de Fora');

        $this->assertNotFoundEverywhere($outsider, $own);
    }

    #[Test]
    public function the_responsible_who_does_not_teach_an_observer_and_a_teacher_of_another_class_get_404(): void
    {
        foreach ([$this->head, $this->observer, $this->otherClassTeacher] as $actor) {
            $this->assertNotFoundEverywhere($actor, $this->school);
        }
    }

    #[Test]
    public function another_teacher_of_the_student_and_who_accompanies_read_and_write_but_never_change_the_authors_entry(): void
    {
        foreach ([$this->colleague, $this->professional] as $actor) {
            [$method, $uri] = $this->routes()['index'];
            $this->assertSame(200, $this->statusOf($actor, $this->school, $method, $uri), $actor->name);

            foreach (['update', 'destroy'] as $name) {
                [$method, $uri, $data] = $this->routes()[$name];
                $this->assertSame(404, $this->statusOf($actor, $this->school, $method, $uri, $data), "{$name} como {$actor->name}");
            }

            $this->assertUntouched($actor);

            // O pedido inválido chega à validação (302 com erros), nunca grava.
            $this->actAs($actor, $this->school)->post($this->base(), ['kind' => 'nada'])->assertSessionHasErrors();
            $this->actAs($actor, $this->school)->post($this->base(), $this->payload("REGISTO-DE-{$actor->id}"))->assertSessionHasNoErrors();
        }

        $this->assertSame(3, StudentNotebookEntry::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function the_author_opens_edits_and_deletes(): void
    {
        $this->assertSame(200, $this->statusOf($this->author, $this->school, 'GET', $this->base()));
        $this->actAs($this->author, $this->school)->put("{$this->base()}/{$this->entry->ulid}", $this->payload('EDITADO', 'private') + ['lock_version' => 0])->assertSessionHasNoErrors();
        $this->actAs($this->author, $this->school)->delete("{$this->base()}/{$this->entry->ulid}")->assertRedirect();

        $this->assertNotNull(StudentNotebookEntry::withoutGlobalScope('organization')->withTrashed()->sole()->deleted_at);
        // Eliminado: já não se alcança por nenhuma rota.
        $this->assertSame(404, $this->statusOf($this->author, $this->school, 'DELETE', "{$this->base()}/{$this->entry->ulid}"));
    }

    #[Test]
    public function an_ended_accompaniment_closes_the_notebook_on_the_next_request(): void
    {
        $this->assertSame(200, $this->statusOf($this->professional, $this->school, 'GET', $this->base()));

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        $this->assertNotFoundEverywhere($this->professional, $this->school);
    }

    #[Test]
    public function an_end_date_that_passes_withdraws_access_with_no_cache(): void
    {
        $this->accompaniment->forceFill(['ends_on' => '2026-10-20'])->save();
        $this->assertSame(200, $this->statusOf($this->professional, $this->school, 'GET', $this->base()));

        $this->freezeToday('2026-10-21');

        $this->assertNotFoundEverywhere($this->professional, $this->school);
    }

    #[Test]
    public function an_ended_accompanier_with_entries_of_their_own_opens_the_notebook_but_not_to_write(): void
    {
        $this->actAs($this->professional, $this->school)->post($this->base(), $this->payload('DA-PROFISSIONAL'))->assertSessionHasNoErrors();
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        $this->assertSame(200, $this->statusOf($this->professional, $this->school, 'GET', $this->base()));
        $this->assertSame(404, $this->statusOf($this->professional, $this->school, 'POST', $this->base(), $this->payload('NOVO')));
        $this->assertSame(404, $this->statusOf($this->professional, $this->school, 'DELETE', "{$this->base()}/{$this->entry->ulid}"));
    }

    #[Test]
    public function forged_ulids_are_a_404_whoever_asks(): void
    {
        $forged = Str::lower((string) Str::ulid());

        foreach ([$this->author, $this->professional, $this->head, $this->otherClassTeacher] as $actor) {
            $this->assertNotFoundEverywhere($actor, $this->school, $forged);

            foreach (['update', 'destroy'] as $name) {
                [$method, $uri, $data] = $this->routes(null, $forged)[$name];
                $this->assertSame(404, $this->statusOf($actor, $this->school, $method, $uri, $data), "{$name} forjado como {$actor->name}");
            }
        }
    }

    #[Test]
    public function without_the_module_the_routes_are_closed_even_to_the_author(): void
    {
        $this->grantAccompaniment($this->school, enabled: false);

        foreach ([$this->author, $this->professional] as $actor) {
            foreach ($this->routes() as $name => [$method, $uri, $data]) {
                $this->assertContains($this->statusOf($actor, $this->school, $method, $uri, $data), [403, 404], "{$name} como {$actor->name}");
            }
        }

        $this->assertUntouched($this->author);
    }
}

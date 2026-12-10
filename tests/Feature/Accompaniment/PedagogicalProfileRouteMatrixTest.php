<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentPedagogicalProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A MATRIZ DAS ROTAS DO PERFIL PEDAGÓGICO (§10.20), contra cada ator: outra organização; membro
 * sem relação; o responsável que não leciona nem acompanha; professor da turma; observador da
 * turma; quem acompanha (vigente, terminado, com a data de fim já passada); professor de uma
 * turma arquivada; aluno que saiu da turma. Quem não tem hoje relação recebe 404 — nunca 403,
 * nunca um erro de validação que confirme que o aluno existe — e nada se escreve.
 */
class PedagogicalProfileRouteMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $observer;

    private User $professional;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professor da Turma');
        $this->observer = $this->plainUser('Observadora da Turma');
        $this->professional = $this->plainUser('Profissional de Apoio');
        $this->unrelated = $this->plainUser('Colega Sem Relação');

        $this->school = $this->institution($this->head, [$this->teacher, $this->observer, $this->professional, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '7.º A', [
            $this->teacher->id => 'owner',
            $this->observer->id => 'observer',
        ]);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Matriz', number: 1);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->professional, $this->head);
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    private function routes(?string $student = null): array
    {
        $stu = $student ?? $this->student->ulid;

        return [
            'edit' => ['GET', "/acompanhamento/alunos/{$stu}/perfil", []],
            'update' => ['PUT', "/acompanhamento/alunos/{$stu}/perfil", ['interests' => 'TEXTO-DA-MATRIZ', 'lock_version' => 0]],
            // Um pedido inválido: a quem não tem relação, 404 antes da validação (sem eco).
            'invalid update' => ['PUT', "/acompanhamento/alunos/{$stu}/perfil", ['activities' => [['kind' => 'technical_intervention']]]],
        ];
    }

    private function statusOf(User $actor, Organization $organization, string $method, string $uri, array $data = []): int
    {
        return $this->actAs($actor, $organization)->call($method, $uri, $data)->getStatusCode();
    }

    private function assertNotFoundEverywhere(User $actor, Organization $organization, ?string $student = null): void
    {
        foreach ($this->routes($student) as $name => [$method, $uri, $data]) {
            $this->assertSame(404, $this->statusOf($actor, $organization, $method, $uri, $data), "{$name} como {$actor->name}");
        }

        $this->assertSame(0, StudentPedagogicalProfile::withoutGlobalScope('organization')->count(), "{$actor->name} escreveu um perfil.");
    }

    #[Test]
    public function another_organization_gets_404(): void
    {
        [$outsider, $own] = $this->personalAccount('Profissional de Fora');

        $this->assertNotFoundEverywhere($outsider, $own);
    }

    #[Test]
    public function an_unrelated_member_and_the_responsible_who_does_not_teach_get_404(): void
    {
        $this->assertNotFoundEverywhere($this->unrelated, $this->school);
        $this->assertNotFoundEverywhere($this->head, $this->school);
    }

    #[Test]
    public function an_observer_of_the_class_gets_404(): void
    {
        $this->assertNotFoundEverywhere($this->observer, $this->school);
    }

    #[Test]
    public function the_class_teacher_and_who_accompanies_open_and_save(): void
    {
        foreach ([$this->teacher, $this->professional] as $actor) {
            [$method, $uri] = $this->routes()['edit'];
            $this->assertSame(200, $this->statusOf($actor, $this->school, $method, $uri), $actor->name);

            $version = (int) (StudentPedagogicalProfile::withoutGlobalScope('organization')->value('lock_version') ?? 0);
            $response = $this->actAs($actor, $this->school)->put($uri, ['interests' => "TEXTO-DE-{$actor->id}", 'lock_version' => $version]);
            $response->assertRedirect()->assertSessionHasNoErrors();

            // O pedido inválido chega à validação (302 com erros), nunca grava.
            $this->actAs($actor, $this->school)->put($uri, $this->routes()['invalid update'][2])->assertSessionHasErrors();
        }

        $this->assertSame(2, StudentPedagogicalProfile::withoutGlobalScope('organization')->value('lock_version'));
    }

    #[Test]
    public function an_ended_accompaniment_gives_404_on_the_next_request(): void
    {
        $this->assertSame(200, $this->statusOf($this->professional, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}/perfil"));

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        $this->assertNotFoundEverywhere($this->professional, $this->school);
    }

    #[Test]
    public function an_end_date_that_passes_withdraws_access_with_no_cache(): void
    {
        $this->accompaniment->forceFill(['ends_on' => '2026-10-20'])->save();
        $this->assertSame(200, $this->statusOf($this->professional, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}/perfil"));

        $this->freezeToday('2026-10-21');

        $this->assertNotFoundEverywhere($this->professional, $this->school);
    }

    #[Test]
    public function a_teacher_of_an_archived_class_or_of_a_student_who_left_gets_404(): void
    {
        $this->inTenant($this->school, fn () => $this->class->forceFill(['archived_at' => now()])->save());
        $this->assertNotFoundEverywhere($this->teacher, $this->school);

        $this->inTenant($this->school, fn () => $this->class->forceFill(['archived_at' => null])->save());
        $this->assertSame(200, $this->statusOf($this->teacher, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}/perfil"));

        $this->inTenant($this->school, fn () => $this->student->enrollments()->update(['status' => 'left']));
        $this->assertNotFoundEverywhere($this->teacher, $this->school);
    }

    #[Test]
    public function forged_ulids_are_a_404_whoever_asks(): void
    {
        $forged = Str::lower((string) Str::ulid());

        foreach ([$this->professional, $this->teacher, $this->head, $this->unrelated] as $actor) {
            $this->assertNotFoundEverywhere($actor, $this->school, $forged);
        }
    }

    #[Test]
    public function without_the_module_the_routes_are_closed_even_to_who_works_with_the_student(): void
    {
        $this->grantAccompaniment($this->school, enabled: false);

        foreach ([$this->teacher, $this->professional] as $actor) {
            foreach ($this->routes() as $name => [$method, $uri, $data]) {
                $this->assertContains($this->statusOf($actor, $this->school, $method, $uri, $data), [403, 404], "{$name} como {$actor->name}");
            }
        }

        $this->assertSame(0, StudentPedagogicalProfile::withoutGlobalScope('organization')->count());
    }
}

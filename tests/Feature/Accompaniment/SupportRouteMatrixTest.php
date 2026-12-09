<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A MATRIZ DAS ROTAS DOS APOIOS E DO DIÁRIO (E13, incremento D): cada rota nova
 * percorrida contra cada ator. As que levam `{timetableActivity}` ou
 * `{timetableActivitySession}` são só do autor: quem não o é recebe 404 — nunca
 * 403, nunca um corpo que confirme que existem.
 *
 * Atores: outra organização; membro sem relação; o responsável que não
 * acompanha; professor da turma; observador; o autor; um profissional que passa
 * a acompanhar o aluno (e, depois, deixa de o acompanhar).
 */
class SupportRouteMatrixTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $author;

    private User $later;

    private User $teacher;

    private User $observer;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private TimetableActivity $support;

    private TimetableActivitySession $session;

    private Accompaniment $laterAccompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Autora do Apoio');
        $this->later = $this->plainUser('Profissional Posterior');
        $this->teacher = $this->plainUser('Professor da Turma');
        $this->observer = $this->plainUser('Observadora da Turma');
        $this->unrelated = $this->plainUser('Colega Sem Relação');

        $this->school = $this->institution($this->head, [$this->author, $this->later, $this->teacher, $this->observer, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Matriz', number: 1);
        $this->accompany($this->school, $this->student, $this->author, $this->head);
        $this->laterAccompaniment = $this->accompany($this->school, $this->student, $this->later, $this->head);

        $this->support = $this->support($this->author, $this->school);
        $this->join($this->school, $this->support, $this->student);
        $this->saveSession($this->author, $this->school, $this->support, '2026-10-13', 'done', ['summary' => 'SUMARIO-MATRIZ'])->assertSessionHasNoErrors();
        $this->session = $this->sessionOf($this->school, $this->support, '2026-10-13');
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    private function routes(): array
    {
        $body = ['kind' => 'student_support', 'title' => 'Apoio Tutorial', 'day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:45'];

        return [
            'supports page' => ['GET', '/acompanhamento/horarios', []],
            'diary page' => ['GET', '/acompanhamento/diario', []],
            'diary export' => ['GET', '/acompanhamento/diario/exportar', []],
            'update session' => ['PUT', "/acompanhamento/diario/sessoes/{$this->session->ulid}", ['action' => 'save', 'summary' => 'novo']],
            'update support' => ['PUT', "/acompanhamento/horarios/atividades/{$this->support->ulid}", array_merge($body, ['title' => 'Renomeado'])],
            'delete support' => ['DELETE', "/acompanhamento/horarios/atividades/{$this->support->ulid}", []],
        ];
    }

    private function statusOf(User $actor, Organization $organization, string $method, string $uri, array $data = []): int
    {
        return $this->actAs($actor, $organization)->call($method, $uri, $data)->getStatusCode();
    }

    /**
     * Os que não são o autor: as páginas são as SUAS (200, vazias) e tudo o que leva a ulid do apoio ou da sessão é 404.
     */
    private function assertNotTheAuthor(User $actor, Organization $organization): void
    {
        foreach (['supports page', 'diary page', 'diary export'] as $name) {
            [$method, $uri, $data] = $this->routes()[$name];
            $this->assertSame(200, $this->statusOf($actor, $organization, $method, $uri, $data), "{$name} como {$actor->name}.");
        }

        foreach (['update session', 'update support', 'delete support'] as $name) {
            [$method, $uri, $data] = $this->routes()[$name];
            $this->assertSame(404, $this->statusOf($actor, $organization, $method, $uri, $data), "{$name} como {$actor->name}.");
        }

        // Nada mudou.
        $this->assertSame('SUMARIO-MATRIZ', $this->session->fresh()->summary);
        $this->assertSame('Apoio Tutorial', $this->support->fresh()->title);
    }

    #[Test]
    public function another_organization_gets_nothing_and_404_on_the_ulids(): void
    {
        [$outsider, $own] = $this->personalAccount('Profissional de Fora');

        $this->assertNotTheAuthor($outsider, $own);
    }

    #[Test]
    public function an_unrelated_member_gets_their_own_empty_pages_and_404_on_the_ulids(): void
    {
        $this->assertNotTheAuthor($this->unrelated, $this->school);
    }

    #[Test]
    public function the_responsible_who_does_not_accompany_gets_nothing_of_the_content(): void
    {
        $this->assertNotTheAuthor($this->head, $this->school);
    }

    #[Test]
    public function the_class_teacher_and_the_observer_get_404_on_the_ulids(): void
    {
        $this->assertNotTheAuthor($this->teacher, $this->school);
        $this->assertNotTheAuthor($this->observer, $this->school);
    }

    #[Test]
    public function a_professional_who_accompanies_the_student_is_not_the_author_either(): void
    {
        $this->assertNotTheAuthor($this->later, $this->school);
        // E depois de deixar de acompanhar o aluno, a página dele é 404 no pedido seguinte.
        $this->assertSame(200, $this->statusOf($this->later, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}"));

        $this->inTenant($this->school, fn () => $this->laterAccompaniment->forceFill(['ended_at' => now(), 'ended_by' => $this->head->id, 'ends_on' => '2026-10-15'])->save());

        $this->assertSame(404, $this->statusOf($this->later, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}"));
    }

    #[Test]
    public function the_author_opens_and_edits_everything_of_their_own(): void
    {
        foreach (['supports page', 'diary page', 'diary export'] as $name) {
            [$method, $uri, $data] = $this->routes()[$name];
            $this->assertSame(200, $this->statusOf($this->author, $this->school, $method, $uri, $data), $name);
        }

        $this->assertSame(302, $this->statusOf($this->author, $this->school, 'PUT', "/acompanhamento/diario/sessoes/{$this->session->ulid}", ['action' => 'save', 'summary' => 'novo']));
        $this->assertSame('novo', $this->session->fresh()->summary);
        $this->assertSame(302, $this->statusOf($this->author, $this->school, 'PUT', "/acompanhamento/horarios/atividades/{$this->support->ulid}", $this->routes()['update support'][2]));
        $this->assertSame('Renomeado', $this->support->fresh()->title);
    }

    #[Test]
    public function forged_ulids_are_a_404_whoever_asks(): void
    {
        $forged = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        foreach ([$this->author, $this->head, $this->teacher, $this->unrelated] as $actor) {
            $this->assertSame(404, $this->statusOf($actor, $this->school, 'PUT', "/acompanhamento/diario/sessoes/{$forged}", ['action' => 'done']));
            $this->assertSame(404, $this->statusOf($actor, $this->school, 'PUT', "/acompanhamento/horarios/atividades/{$forged}", $this->routes()['update support'][2]));
            $this->assertSame(404, $this->statusOf($actor, $this->school, 'DELETE', "/acompanhamento/horarios/atividades/{$forged}"));
        }
    }

    #[Test]
    public function the_old_routes_of_the_horario_keep_the_same_answer_to_a_stranger(): void
    {
        $this->subscribeOrganizationTo($this->school, 'institutional');

        $this->assertSame(404, $this->statusOf($this->unrelated, $this->school, 'PUT', "/activity-sessions/{$this->session->ulid}", ['action' => 'save', 'summary' => 'x']));
        $this->assertSame(404, $this->statusOf($this->unrelated, $this->school, 'DELETE', "/timetable-activities/{$this->support->ulid}"));
    }

    #[Test]
    public function every_new_route_sits_behind_the_accompaniment_module_and_takes_the_session_from_the_author_only(): void
    {
        $this->grantAccompaniment($this->school, false);

        foreach ($this->routes() as $name => [$method, $uri, $data]) {
            $this->assertSame(403, $this->statusOf($this->author, $this->school, $method, $uri, $data), "{$name} sem o módulo.");
        }
    }
}

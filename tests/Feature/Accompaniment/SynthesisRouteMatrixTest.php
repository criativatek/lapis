<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Organization;
use App\Models\Report;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * QUEM ABRE UMA SÍNTESE DE AVALIAÇÃO (E13; ReportPolicy, D6–D8): a matriz das rotas
 * `accompaniment.syntheses.*` contra todos os atores. Ler, exportar e derivar — quem
 * acompanha HOJE o aluno; escrever, regenerar, finalizar e eliminar — só o autor, enquanto
 * acompanha. Todos os outros recebem 404: quem deixou de acompanhar (também a síntese que
 * escreveu), os professores da turma, o responsável da organização, um membro sem relação,
 * outra organização e um ULID forjado.
 */
class SynthesisRouteMatrixTest extends TestCase
{
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $head;

    private User $author;

    private User $colleague;

    private User $former;

    private User $classTeacher;

    private User $unrelated;

    private User $outsider;

    private Organization $school;

    private Organization $elsewhere;

    private Student $student;

    private Report $draft;

    private Report $formersOwn;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Autora Fictícia');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->former = $this->plainUser('Antiga Profissional');
        $this->classTeacher = $this->plainUser('Professor da Turma');
        $this->unrelated = $this->plainUser('Membro Sem Relação');

        $this->school = $this->institution($this->head, [$this->author, $this->colleague, $this->former, $this->classTeacher, $this->unrelated]);
        $class = $this->makeClass($this->school, '7.º A', [$this->classTeacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $class, 'Aluno Fictício Matriz', number: 1);

        $this->accompany($this->school, $this->student, $this->author, $this->head);
        $this->accompany($this->school, $this->student, $this->colleague, $this->head, ['responsibility' => 'tutoring']);
        $formers = $this->accompany($this->school, $this->student, $this->former, $this->head);

        // A antiga profissional preparou uma síntese enquanto acompanhava; depois saiu.
        $this->formersOwn = $this->synthesisBy($this->former, $this->school, $this->student);
        $this->inTenant($this->school, fn () => $formers->forceFill(['ends_on' => '2026-10-14', 'ended_at' => now(), 'ended_by' => $this->head->id])->save());

        $this->draft = $this->synthesisBy($this->author, $this->school, $this->student);

        [$this->outsider, $this->elsewhere] = $this->personalAccount('Professora de Outra Conta');
    }

    /**
     * @return array<string, array{string, int, int}> ator → [estado ao ler, estado ao escrever]
     */
    public static function readers(): array
    {
        return [
            'autora' => ['author', 200, 302],
            'outra profissional que acompanha hoje' => ['colleague', 200, 403],
            'antiga profissional' => ['former', 404, 404],
            'professor da turma' => ['classTeacher', 404, 404],
            'responsável da organização' => ['head', 404, 404],
            'membro sem relação' => ['unrelated', 404, 404],
        ];
    }

    #[Test]
    #[DataProvider('readers')]
    public function each_actor_reads_and_writes_only_what_the_policy_allows(string $actor, int $read, int $write): void
    {
        /** @var User $user */
        $user = $this->{$actor};
        $ulid = $this->draft->ulid;
        $section = $this->draft->sections->firstWhere('key', 'synthesis_next_steps');

        $this->actAs($user, $this->school)->get("/acompanhamento/sinteses/{$ulid}")->assertStatus($read);
        $this->actAs($user, $this->school)->get("/acompanhamento/sinteses/{$ulid}/pdf")->assertStatus($read);
        $this->actAs($user, $this->school)->get("/acompanhamento/sinteses/{$ulid}/word")->assertStatus($read);

        $this->actAs($user, $this->school)->put("/acompanhamento/sinteses/{$ulid}/seccoes/{$section->ulid}", ['body' => 'TEXTO-NOVO'])->assertStatus($write);
        $this->actAs($user, $this->school)->post("/acompanhamento/sinteses/{$ulid}/gerar")->assertStatus($write);
        $this->actAs($user, $this->school)->post("/acompanhamento/sinteses/{$ulid}/seccoes/{$section->ulid}/restaurar")->assertStatus($write);

        // Derivar é ler: quem lê cria o SEU rascunho (o original nunca muda).
        $this->actAs($user, $this->school)->post("/acompanhamento/sinteses/{$ulid}/derivar")->assertStatus($read === 200 ? 302 : 404);

        $this->actAs($user, $this->school)->post("/acompanhamento/sinteses/{$ulid}/finalizar")->assertStatus($write);

        // Preparar uma síntese: só quem acompanha hoje o aluno.
        $this->prepareSynthesis($user, $this->school, $this->student)->assertStatus($read === 200 ? 302 : 404);
    }

    #[Test]
    public function only_the_author_deletes_the_draft_and_nobody_deletes_a_finalized_one(): void
    {
        $ulid = $this->draft->ulid;

        $this->actAs($this->colleague, $this->school)->delete("/acompanhamento/sinteses/{$ulid}")->assertForbidden();
        $this->actAs($this->classTeacher, $this->school)->delete("/acompanhamento/sinteses/{$ulid}")->assertNotFound();

        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$ulid}/finalizar")->assertRedirect();
        $this->actAs($this->author, $this->school)->delete("/acompanhamento/sinteses/{$ulid}")->assertForbidden();

        $other = $this->synthesisBy($this->author, $this->school, $this->student);
        $this->actAs($this->author, $this->school)->delete("/acompanhamento/sinteses/{$other->ulid}")->assertRedirect();
        $this->assertNull($this->inTenant($this->school, fn () => Report::query()->find($other->id)));
    }

    #[Test]
    public function a_professional_who_stops_accompanying_loses_even_the_synthesis_they_wrote(): void
    {
        $this->actAs($this->former, $this->school)->get("/acompanhamento/sinteses/{$this->formersOwn->ulid}")->assertNotFound();
        $this->actAs($this->former, $this->school)->get("/acompanhamento/sinteses/{$this->formersOwn->ulid}/pdf")->assertNotFound();

        // Quem acompanha hoje lê-a — a história fica para quem continua (D8) —, sem a editar.
        $this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$this->formersOwn->ulid}")->assertOk();
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$this->formersOwn->ulid}/finalizar")->assertForbidden();
    }

    #[Test]
    public function another_organization_and_a_forged_ulid_get_the_same_404(): void
    {
        $this->actAs($this->outsider, $this->elsewhere)->get("/acompanhamento/sinteses/{$this->draft->ulid}")->assertNotFound();
        $this->actAs($this->outsider, $this->elsewhere)->get("/acompanhamento/sinteses/{$this->draft->ulid}/pdf")->assertNotFound();
        $this->actAs($this->outsider, $this->elsewhere)->post("/acompanhamento/alunos/{$this->student->ulid}/sinteses", ['preset' => 'last_30_days'])->assertNotFound();

        $forged = (string) Str::ulid();
        $this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$forged}")->assertNotFound();
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$forged}/finalizar")->assertNotFound();
        $section = $this->draft->sections->first();
        $this->actAs($this->author, $this->school)->put("/acompanhamento/sinteses/{$this->draft->ulid}/seccoes/{$forged}", ['body' => 'X'])->assertNotFound();
        // Uma secção de outra síntese não se alcança pelo ULID desta.
        $this->actAs($this->author, $this->school)->put("/acompanhamento/sinteses/{$this->formersOwn->ulid}/seccoes/{$section->ulid}", ['body' => 'X'])->assertStatus(403);
    }

    #[Test]
    public function the_reports_routes_never_resolve_a_synthesis(): void
    {
        $ulid = $this->draft->ulid;
        $section = $this->draft->sections->firstWhere('key', 'synthesis_goals');

        $this->actAs($this->author, $this->school)->get("/reports/{$ulid}")->assertNotFound();
        $this->actAs($this->author, $this->school)->get("/reports/{$ulid}/pdf")->assertNotFound();
        $this->actAs($this->author, $this->school)->get("/reports/{$ulid}/word")->assertNotFound();
        $this->actAs($this->author, $this->school)->post("/reports/{$ulid}/finalizar")->assertNotFound();
        $this->actAs($this->author, $this->school)->post("/reports/{$ulid}/derivar")->assertNotFound();
        $this->actAs($this->author, $this->school)->put("/reports/{$ulid}/seccoes/{$section->ulid}", ['body' => 'X'])->assertNotFound();
        // «Aperfeiçoar redação» (IA) nunca chega a uma síntese.
        $this->actAs($this->author, $this->school)->post("/reports/{$ulid}/seccoes/{$section->ulid}/aperfeicoar", ['mode' => 'clarity'])->assertNotFound();

        // Nem a lista de Relatórios a mostra, nem a criação de Relatórios a aceita.
        $this->assertStringNotContainsString($ulid, $this->propsJson($this->actAs($this->author, $this->school)->get('/reports')->assertOk()));
        $this->actAs($this->author, $this->school)->post('/reports', ['type' => 'accompaniment_synthesis'])->assertSessionHasErrors('type');
    }
}

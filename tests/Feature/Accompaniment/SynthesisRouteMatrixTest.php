<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\Report;
use App\Models\Student;
use App\Models\User;
use App\Services\Accompaniment\AccompanimentNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * QUEM ABRE UMA SÍNTESE DE AVALIAÇÃO (E13; ReportPolicy, D6–D8 e adenda C1): a matriz das
 * rotas `accompaniment.syntheses.*` contra todos os atores. Ler, exportar e derivar — quem
 * acompanha HOJE o aluno; escrever, regenerar e finalizar — só o autor, enquanto o
 * acompanhamento em que preparou o rascunho estiver em vigor.
 *
 * O AUTOR CUJO ACOMPANHAMENTO TERMINOU continua a abrir as SUAS, só para ler, enquanto a
 * história dos acompanhamentos do aluno lhe for visível (leciona uma turma do aluno):
 * exporta as finalizadas, elimina os seus rascunhos, nunca edita, finaliza nem deriva.
 * Todos os outros recebem 404: o antigo profissional sem essa história (também a síntese
 * que escreveu), o antigo profissional que não é o autor, os professores da turma, o
 * responsável da organização, um membro sem relação, outra organização e um ULID forjado.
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

    /** Antiga profissional que leciona (como observadora) a turma do aluno: lê a história. */
    private User $formerTeacher;

    private User $unrelated;

    private User $outsider;

    private Organization $school;

    private Organization $elsewhere;

    private Student $student;

    private Report $draft;

    private Report $formersOwn;

    private Report $formerTeachersFinalized;

    private Report $formerTeachersDraft;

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
        $this->formerTeacher = $this->plainUser('Antiga Profissional Que Leciona');

        $this->school = $this->institution($this->head, [$this->author, $this->colleague, $this->former, $this->classTeacher, $this->unrelated, $this->formerTeacher]);
        $class = $this->makeClass($this->school, '7.º A', [$this->classTeacher->id => 'owner', $this->formerTeacher->id => 'observer']);
        $this->student = $this->enrolled($this->school, $class, 'Aluno Fictício Matriz', number: 1);

        $this->accompany($this->school, $this->student, $this->author, $this->head);
        $this->accompany($this->school, $this->student, $this->colleague, $this->head, ['responsibility' => 'tutoring']);
        $formers = $this->accompany($this->school, $this->student, $this->former, $this->head);

        // A antiga profissional preparou uma síntese enquanto acompanhava; depois saiu.
        $this->formersOwn = $this->synthesisBy($this->former, $this->school, $this->student);
        $this->inTenant($this->school, fn () => $formers->forceFill(['ends_on' => '2026-10-14', 'ended_at' => now(), 'ended_by' => $this->head->id])->save());

        // Outra antiga profissional, que leciona a turma: uma síntese finalizada e um rascunho.
        $formerTeachers = $this->accompany($this->school, $this->student, $this->formerTeacher, $this->head, ['responsibility' => 'tutoring']);
        $this->formerTeachersFinalized = $this->synthesisBy($this->formerTeacher, $this->school, $this->student);
        $this->actAs($this->formerTeacher, $this->school)->post("/acompanhamento/sinteses/{$this->formerTeachersFinalized->ulid}/finalizar")->assertRedirect();
        $this->formerTeachersDraft = $this->synthesisBy($this->formerTeacher, $this->school, $this->student);
        $this->inTenant($this->school, fn () => $formerTeachers->forceFill(['ends_on' => '2026-10-14', 'ended_at' => now(), 'ended_by' => $this->head->id])->save());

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
            'antiga profissional que leciona a turma (não é a autora)' => ['formerTeacher', 404, 404],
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
    public function without_the_history_a_former_professional_does_not_open_even_their_own_synthesis(): void
    {
        // Não leciona nenhuma turma do aluno: a história dos acompanhamentos não lhe é visível.
        $this->actAs($this->former, $this->school)->get("/acompanhamento/sinteses/{$this->formersOwn->ulid}")->assertNotFound();
        $this->actAs($this->former, $this->school)->get("/acompanhamento/sinteses/{$this->formersOwn->ulid}/pdf")->assertNotFound();
        $this->actAs($this->former, $this->school)->delete("/acompanhamento/sinteses/{$this->formersOwn->ulid}")->assertNotFound();

        // Quem acompanha hoje lê as FINALIZADAS de quem saiu — a história fica para quem continua
        // (D8) —, sem as editar. Um RASCUNHO de quem saiu não passa para ninguém (continuidade,
        // §10.19): não é um documento, é trabalho do autor.
        $this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$this->formerTeachersFinalized->ulid}")->assertOk();
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$this->formerTeachersFinalized->ulid}/finalizar")->assertForbidden();
        $this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$this->formersOwn->ulid}")->assertNotFound();
        $this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$this->formersOwn->ulid}/pdf")->assertNotFound();
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$this->formersOwn->ulid}/derivar")->assertNotFound();
    }

    #[Test]
    public function the_author_reads_and_exports_their_finalized_synthesis_after_the_accompaniment_ended(): void
    {
        $ulid = $this->formerTeachersFinalized->ulid;
        $url = "/acompanhamento/sinteses/{$ulid}";

        $this->actAs($this->formerTeacher, $this->school)->get($url)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('accompaniment/Synthesis')
                ->where('synthesis.status', 'finalized')
                ->where('student.href', null)
                ->where('readOnlyNote', 'Já não acompanha este aluno: a síntese fica para consulta, só de leitura.')
                ->where('can.update', false)
                ->where('can.finalize', false)
                ->where('can.delete', false)
                ->where('can.derive', false)
                ->where('can.export', true));

        $this->actAs($this->formerTeacher, $this->school)->get("{$url}/pdf")->assertOk();
        $this->actAs($this->formerTeacher, $this->school)->get("{$url}/word")->assertOk();

        // Só leitura: nem nova versão (precisa de um acompanhamento vigente), nem apagar.
        $this->actAs($this->formerTeacher, $this->school)->post("{$url}/derivar")->assertForbidden();
        $this->actAs($this->formerTeacher, $this->school)->delete($url)->assertForbidden();

        // A ficha do aluno acompanhado continua fechada; preparar uma nova também.
        $this->actAs($this->formerTeacher, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();
        $this->prepareSynthesis($this->formerTeacher, $this->school, $this->student)->assertNotFound();

        // Encontra-a na história: só na linha do seu acompanhamento, e só as suas.
        $previous = $this->inTenant($this->school, fn (): array => app(AccompanimentNotice::class)->previous($this->student, $this->formerTeacher));
        $own = collect($previous)->firstWhere('is_own', true);
        $this->assertNotNull($own);
        $this->assertEqualsCanonicalizing(
            [$this->formerTeachersFinalized->ulid, $this->formerTeachersDraft->ulid],
            array_column($own['syntheses'], 'ulid'),
        );
        foreach ($previous as $row) {
            if (! $row['is_own']) {
                $this->assertArrayNotHasKey('syntheses', $row);
            }
        }
    }

    #[Test]
    public function the_draft_of_an_ended_accompaniment_stays_read_only_and_its_author_may_delete_it(): void
    {
        $ulid = $this->formerTeachersDraft->ulid;
        $url = "/acompanhamento/sinteses/{$ulid}";
        $section = $this->formerTeachersDraft->sections->firstWhere('key', 'synthesis_next_steps');

        $this->actAs($this->formerTeacher, $this->school)->get($url)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('synthesis.status', 'draft')
                ->where('can.update', false)
                ->where('can.finalize', false)
                ->where('can.delete', true)
                ->where('can.export', false));

        $this->actAs($this->formerTeacher, $this->school)->put("{$url}/seccoes/{$section->ulid}", ['body' => 'TEXTO-NOVO'])->assertForbidden();
        $this->actAs($this->formerTeacher, $this->school)->post("{$url}/gerar")->assertForbidden();
        $this->actAs($this->formerTeacher, $this->school)->post("{$url}/seccoes/{$section->ulid}/restaurar")->assertForbidden();
        $this->actAs($this->formerTeacher, $this->school)->post("{$url}/finalizar")->assertForbidden();
        // Um rascunho já não acompanhado não sai como ficheiro.
        $this->actAs($this->formerTeacher, $this->school)->get("{$url}/pdf")->assertForbidden();

        $this->actAs($this->formerTeacher, $this->school)->delete($url)->assertRedirect();
        $this->assertNull($this->inTenant($this->school, fn () => Report::query()->find($this->formerTeachersDraft->id)));
    }

    /**
     * ELIMINAR VOLTA A UMA PÁGINA QUE ABRE: quem acompanha hoje volta à ficha do aluno; o
     * autor que já não acompanha (a ficha dava-lhe 404) volta a «Alunos acompanhados →
     * Terminados», onde encontra as suas sínteses. Em ambos, a confirmação.
     */
    #[Test]
    public function deleting_a_draft_returns_to_a_page_the_user_can_open(): void
    {
        $other = $this->synthesisBy($this->author, $this->school, $this->student);
        $back = $this->actAs($this->author, $this->school)->delete("/acompanhamento/sinteses/{$other->ulid}")
            ->assertRedirect("/acompanhamento/alunos/{$this->student->ulid}");
        $this->assertSame('Rascunho eliminado.', session('inertia.flash_data')['toast']['message'] ?? null);
        $this->actAs($this->author, $this->school)->get((string) $back->headers->get('Location'))->assertOk();

        $back = $this->actAs($this->formerTeacher, $this->school)->delete("/acompanhamento/sinteses/{$this->formerTeachersDraft->ulid}")
            ->assertRedirect('/acompanhamento/alunos?estado=terminados');
        $this->assertSame('Rascunho eliminado.', session('inertia.flash_data')['toast']['message'] ?? null);
        $this->actAs($this->formerTeacher, $this->school)->get((string) $back->headers->get('Location'))->assertOk();
    }

    /**
     * O CAMINHO NA INTERFACE ATÉ ÀS SUAS SÍNTESES: na lista «Terminados», a linha do
     * acompanhamento terminado leva as sínteses que o PRÓPRIO preparou nele — só quando as
     * pode abrir (lê a história do aluno). Quem não pode não vê a ligação nem o conteúdo, e
     * a ficha do aluno continua fechada a antigos profissionais.
     */
    #[Test]
    public function the_ended_list_links_to_the_own_syntheses_only_when_they_can_be_opened(): void
    {
        // Quem lê a história: as suas, finalizada e rascunho, e cada ligação abre.
        $row = $this->endedRow($this->formerTeacher);
        $this->assertNull($row['student_ulid']);
        $this->assertEqualsCanonicalizing(
            [$this->formerTeachersFinalized->ulid, $this->formerTeachersDraft->ulid],
            array_column($row['syntheses'], 'ulid'),
        );
        foreach ($row['syntheses'] as $synthesis) {
            $this->actAs($this->formerTeacher, $this->school)->get($synthesis['href'])->assertOk();
        }
        $this->actAs($this->formerTeacher, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();

        // Sem a história: nem a ligação, nem o título, nem o ulid — e a síntese dá 404.
        $row = $this->endedRow($this->former);
        $this->assertSame([], $row['syntheses']);
        $page = $this->propsJson($this->actAs($this->former, $this->school)->get('/acompanhamento/alunos?estado=terminados')->assertOk());
        $this->assertStringNotContainsString($this->formersOwn->ulid, $page);
        $this->assertStringNotContainsString('Síntese de avaliação', $page);
        $this->actAs($this->former, $this->school)->get("/acompanhamento/sinteses/{$this->formersOwn->ulid}")->assertNotFound();

        // Nunca as de outro profissional: a antiga profissional que leciona não vê a da outra.
        $this->assertStringNotContainsString(
            $this->formersOwn->ulid,
            $this->propsJson($this->actAs($this->formerTeacher, $this->school)->get('/acompanhamento/alunos?estado=terminados')->assertOk()),
        );
    }

    #[Test]
    public function the_overview_of_someone_without_current_accompaniments_points_to_the_ended_ones(): void
    {
        $this->actAs($this->formerTeacher, $this->school)->get('/acompanhamento')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('endedHref', route('accompaniment.list', ['estado' => 'terminados'])));

        // Quem nunca acompanhou ninguém não recebe o atalho.
        $this->actAs($this->unrelated, $this->school)->get('/acompanhamento')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('endedHref', null));
    }

    /**
     * @return array<string, mixed>
     */
    private function endedRow(User $user): array
    {
        $rows = $this->actAs($user, $this->school)->get('/acompanhamento/alunos?estado=terminados')->assertOk()->viewData('page')['props']['accompaniments'];
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    #[Test]
    public function a_draft_is_read_only_once_its_own_accompaniment_ended_even_if_the_author_still_accompanies(): void
    {
        // A autora tem um segundo acompanhamento do mesmo aluno; termina o primeiro, em que
        // preparou o rascunho.
        $this->accompany($this->school, $this->student, $this->author, $this->head, ['responsibility' => 'class_direction']);
        $this->inTenant($this->school, fn () => Accompaniment::query()->whereKey($this->draft->accompaniment_id)->firstOrFail()
            ->forceFill(['ends_on' => '2026-10-14', 'ended_at' => now(), 'ended_by' => $this->head->id])->save());

        $url = "/acompanhamento/sinteses/{$this->draft->ulid}";
        $section = $this->draft->sections->firstWhere('key', 'synthesis_next_steps');

        $this->actAs($this->author, $this->school)->get($url)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.update', false)
                ->where('can.finalize', false)
                ->where('can.delete', true)
                ->where('readOnlyNote', fn (?string $note): bool => str_contains((string) $note, 'terminou')));
        $this->actAs($this->author, $this->school)->put("{$url}/seccoes/{$section->ulid}", ['body' => 'TEXTO-NOVO'])->assertForbidden();
        $this->actAs($this->author, $this->school)->post("{$url}/finalizar")->assertForbidden();

        // Uma síntese nova ancora-se no acompanhamento que continua.
        $fresh = $this->synthesisBy($this->author, $this->school, $this->student);
        $this->assertNotSame((int) $this->draft->accompaniment_id, (int) $fresh->accompaniment_id);
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$fresh->ulid}/finalizar")->assertRedirect();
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
        $this->actAs($this->author, $this->school)->put("/acompanhamento/sinteses/{$this->formerTeachersFinalized->ulid}/seccoes/{$section->ulid}", ['body' => 'X'])->assertStatus(403);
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

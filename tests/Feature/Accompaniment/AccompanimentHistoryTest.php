<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Accompaniment\AccompanimentNotice;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * OS ACOMPANHAMENTOS ANTERIORES (decisão de 2026-12-09): os professores da turma do
 * aluno (observadores incluídos) e quem o acompanha hoje veem que houve
 * acompanhamentos já terminados — quem, com que responsabilidade, de quando a
 * quando, a informação partilhada e o que foi partilhado item a item enquanto
 * vigorava. Nunca a finalidade, o diário, observações por partilhar nem nada de
 * outro autor. Consultar a história nunca dá o direito de agir. Um membro sem
 * relação não lê nada; outra organização recebe 404.
 *
 * SÓ DADOS FICTÍCIOS.
 */
class AccompanimentHistoryTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $former;

    private User $current;

    private User $classTeacher;

    private User $observer;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $ended;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->former = $this->plainUser('Profissional Anterior Fictícia');
        $this->current = $this->plainUser('Profissional Atual Fictícia');
        $this->classTeacher = $this->plainUser('Professor da Turma Fictício');
        $this->observer = $this->plainUser('Observadora da Turma Fictícia');
        $this->unrelated = $this->plainUser('Colega Sem Relação Fictícia');

        $this->school = $this->institution($this->head, [$this->former, $this->current, $this->classTeacher, $this->observer, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->classTeacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Histórico', number: 3);

        // O acompanhamento ANTERIOR, com um apoio e duas sessões: uma com tudo partilhado, outra sem nada.
        $this->ended = $this->accompany($this->school, $this->student, $this->former, $this->head, [
            'purpose' => 'FINALIDADE-ANTERIOR',
            'shared_note' => 'NOTA-PARTILHADA-ANTERIOR',
        ]);
        $support = $this->support($this->former, $this->school);
        $this->join($this->school, $support, $this->student);

        $this->saveSession($this->former, $this->school, $support, '2026-09-22', 'done', [
            'summary' => 'SUMARIO-PRIVADO-ANTERIOR',
            'next_steps' => 'PASSOS-PARTILHADOS-ANTERIOR',
            'share_next_steps' => true,
            'participants' => [['student' => $this->student->ulid, 'observation' => 'OBS-PARTILHADA-ANTERIOR', 'share' => true]],
        ])->assertSessionHasNoErrors();
        $this->saveSession($this->former, $this->school, $support, '2026-09-29', 'done', [
            'next_steps' => 'PASSOS-PRIVADOS-ANTERIOR',
            'participants' => [['student' => $this->student->ulid, 'observation' => 'OBS-PRIVADA-ANTERIOR']],
        ])->assertSessionHasNoErrors();

        // O acompanhamento ATUAL, de outra profissional, que também partilha: nada disto é da linha anterior.
        $this->accompany($this->school, $this->student, $this->current, $this->head, [
            'responsibility' => AccompanimentResponsibility::Consultation,
            'starts_on' => '2026-10-01',
            'purpose' => 'FINALIDADE-ATUAL',
        ]);
        $currentSupport = $this->support($this->current, $this->school, ['title' => 'Apoio Atual', 'starts_at' => '11:00', 'ends_at' => '11:45']);
        $this->join($this->school, $currentSupport, $this->student, '2026-10-01');
        $this->saveSession($this->current, $this->school, $currentSupport, '2026-10-13', 'done', [
            'participants' => [['student' => $this->student->ulid, 'observation' => 'OBS-PARTILHADA-ATUAL', 'share' => true]],
        ])->assertSessionHasNoErrors();

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->ended->ulid}/terminar")->assertRedirect();
    }

    private function progressUrl(): string
    {
        $enrollment = $this->inTenant($this->school, fn () => Enrollment::query()->where('student_id', $this->student->id)->firstOrFail());

        return "/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}";
    }

    /**
     * @param  list<string>  $own  o que é do próprio leitor (a sua finalidade lê-a ele)
     */
    private function assertNothingPrivate(string $body, array $own = []): void
    {
        foreach (array_diff(['FINALIDADE-ANTERIOR', 'FINALIDADE-ATUAL', 'SUMARIO-PRIVADO-ANTERIOR', 'PASSOS-PRIVADOS-ANTERIOR', 'OBS-PRIVADA-ANTERIOR'], $own) as $private) {
            $this->assertStringNotContainsString($private, $body, "{$private} nunca devia chegar aqui.");
        }
    }

    #[Test]
    public function the_reading_table_declares_the_history(): void
    {
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::PREVIOUS_ACCOMPANIMENTS));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::PREVIOUS_ACCOMPANIMENTS));
    }

    #[Test]
    public function the_class_teacher_reads_the_previous_accompaniment_and_what_was_shared_while_it_was_current(): void
    {
        $response = $this->actAs($this->classTeacher, $this->school)->get($this->progressUrl());
        $response->assertOk()->assertInertia(fn ($page) => $page
            ->has('accompaniments', 1)
            ->where('accompaniments.0.professional', 'Profissional Atual Fictícia')
            ->has('previousAccompaniments', 1)
            ->where('previousAccompaniments.0.professional', 'Profissional Anterior Fictícia')
            ->where('previousAccompaniments.0.responsibility_label', 'Apoio direto')
            ->where('previousAccompaniments.0.starts_on', '2026-09-14')
            ->where('previousAccompaniments.0.ends_on', '2026-10-15')
            ->where('previousAccompaniments.0.shared_note', 'NOTA-PARTILHADA-ANTERIOR')
            ->has('previousAccompaniments.0.shared', 1)
            ->where('previousAccompaniments.0.shared.0.occurs_on', '2026-09-22')
            ->where('previousAccompaniments.0.shared.0.observation', 'OBS-PARTILHADA-ANTERIOR')
            ->where('previousAccompaniments.0.shared.0.next_steps', 'PASSOS-PARTILHADOS-ANTERIOR')
            ->missing('previousAccompaniments.0.ulid'));

        $this->assertNothingPrivate($this->propsJson($response));
    }

    #[Test]
    public function an_observer_of_the_class_reads_the_history_too(): void
    {
        $response = $this->actAs($this->observer, $this->school)->get($this->progressUrl());
        $response->assertOk()->assertInertia(fn ($page) => $page
            ->has('previousAccompaniments', 1)
            ->where('previousAccompaniments.0.shared_note', 'NOTA-PARTILHADA-ANTERIOR'));

        $this->assertNothingPrivate($this->propsJson($response));
    }

    #[Test]
    public function the_current_professional_reads_the_history_in_the_student_page_without_any_way_to_act_on_it(): void
    {
        $response = $this->actAs($this->current, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}");
        $response->assertOk();

        $rows = collect($response->viewData('page')['props']['accompaniments']);
        $previous = $rows->firstWhere('ulid', $this->ended->ulid);

        $this->assertNotNull($previous);
        $this->assertFalse($previous['current']);
        $this->assertSame('2026-10-15', $previous['ends_on']);
        $this->assertSame('NOTA-PARTILHADA-ANTERIOR', $previous['shared_note']);
        $this->assertSame([['occurs_on' => '2026-09-22', 'observation' => 'OBS-PARTILHADA-ANTERIOR', 'next_steps' => 'PASSOS-PARTILHADOS-ANTERIOR']], $previous['shared']);

        // A história em si só leva o que foi partilhado.
        $this->assertNothingPrivate((string) json_encode($rows->all(), JSON_UNESCAPED_UNICODE));
        // Na ficha: a finalidade dela é dela, e a fatia do aluno nas sessões de outros autores
        // (presença e observação sobre ele) já era lida por quem o acompanha hoje (D8,
        // StudentReadingTable::SUPPORT_STUDENT_SLICE). A finalidade, o sumário e os próximos
        // passos por partilhar do acompanhamento anterior, nunca.
        $this->assertNothingPrivate($this->propsJson($response), own: ['FINALIDADE-ATUAL', 'OBS-PRIVADA-ANTERIOR']);

        // Consultar a história não dá o direito de agir sobre o acompanhamento terminado.
        $this->actAs($this->current, $this->school)->get("/acompanhamento/{$this->ended->ulid}/editar")->assertNotFound();
        $this->actAs($this->current, $this->school)->post("/acompanhamento/{$this->ended->ulid}/terminar")->assertNotFound();
        $this->actAs($this->current, $this->school)->put("/acompanhamento/{$this->ended->ulid}", ['purpose' => 'x'])->assertNotFound();
    }

    #[Test]
    public function the_former_professional_an_unrelated_member_and_the_head_read_nothing(): void
    {
        $notice = app(AccompanimentNotice::class);

        foreach ([$this->former, $this->unrelated, $this->head] as $viewer) {
            $this->assertSame([], $this->inTenant($this->school, fn () => $notice->previous($this->student, $viewer)), "{$viewer->name} não devia ler a história.");
            $this->actAs($viewer, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();
        }

        $this->assertContains($this->actAs($this->unrelated, $this->school)->get($this->progressUrl())->status(), [403, 404]);
    }

    #[Test]
    public function another_organization_gets_404(): void
    {
        [$outsider, $own] = $this->personalAccount('Profissional de Fora Fictícia');

        $this->actAs($outsider, $own)->get($this->progressUrl())->assertNotFound();
        $this->actAs($outsider, $own)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();
    }

    #[Test]
    public function a_student_without_ended_accompaniments_keeps_the_page_as_it_was(): void
    {
        $alone = $this->enrolled($this->school, $this->class, 'Aluno Sem Histórico', number: 8);
        $enrollment = $this->inTenant($this->school, fn () => $alone->enrollments()->firstOrFail());

        $this->actAs($this->classTeacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->missing('previousAccompaniments')->missing('accompaniments'));
    }

    #[Test]
    public function an_accompaniment_cancelled_before_it_started_is_not_history(): void
    {
        $scheduled = $this->accompany($this->school, $this->student, $this->unrelated, $this->head, ['starts_on' => '2026-11-02', 'shared_note' => 'NOTA-NUNCA-VIGOROU']);
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$scheduled->ulid}/terminar")->assertRedirect();

        $response = $this->actAs($this->classTeacher, $this->school)->get($this->progressUrl());
        $response->assertInertia(fn ($page) => $page->has('previousAccompaniments', 1));
        $this->assertStringNotContainsString('NOTA-NUNCA-VIGOROU', $this->propsJson($response));
    }

    #[Test]
    public function without_the_module_there_is_no_history_either(): void
    {
        $this->grantAccompaniment($this->school, enabled: false);

        $this->actAs($this->classTeacher, $this->school)->get($this->progressUrl())
            ->assertOk()
            ->assertInertia(fn ($page) => $page->missing('previousAccompaniments'));
    }
}

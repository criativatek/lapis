<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Organizations\LeaveOrganization;
use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A TABELA DE LEITURA DOS APOIOS E DO DIÁRIO (E13, incremento D; D6, D7, D8):
 * um teste por tipo de informação, permitido e negado, para cada relação com o
 * aluno. Marcas reconhecíveis no texto («OBS-…», «SUMARIO-…») deixam provar que
 * uma frase NÃO chegou ao navegador, no JSON das propriedades da página.
 *
 * Atores numa instituição: o autor do apoio (que acompanha os dois alunos), um
 * colega que mais tarde passa a acompanhar só o aluno 1, o professor da turma, o
 * observador da turma, o responsável que não acompanha, um membro sem relação, e
 * alguém de outra organização.
 */
class SupportReadingTableTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $author;

    private User $later;

    private User $classTeacher;

    private User $observer;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $one;

    private Student $two;

    private TimetableActivity $support;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Autora do Apoio');
        $this->later = $this->plainUser('Profissional Posterior');
        $this->classTeacher = $this->plainUser('Professor da Turma');
        $this->observer = $this->plainUser('Observadora da Turma');
        $this->unrelated = $this->plainUser('Colega Sem Relação');

        $this->school = $this->institution($this->head, [$this->author, $this->later, $this->classTeacher, $this->observer, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->classTeacher->id => 'owner', $this->observer->id => 'observer']);
        $this->one = $this->enrolled($this->school, $this->class, 'Aluno Um Fictício', number: 1);
        $this->two = $this->enrolled($this->school, $this->class, 'Aluna Dois Fictícia', number: 2);

        $this->accompany($this->school, $this->one, $this->author, $this->head);
        $this->accompany($this->school, $this->two, $this->author, $this->head);

        $this->support = $this->support($this->author, $this->school, ['modality' => 'group_support', 'location' => 'LOCAL-SALA-SECRETA']);
        $this->join($this->school, $this->support, $this->one);
        $this->join($this->school, $this->support, $this->two);

        // 06/10: observações NÃO partilhadas, próximos passos NÃO partilhados.
        $this->saveSession($this->author, $this->school, $this->support, '2026-10-06', 'done', [
            'summary' => 'SUMARIO-PRIVADO-1',
            'next_steps' => 'PASSOS-PRIVADOS',
            'participants' => [
                ['student' => $this->one->ulid, 'observation' => 'OBS-UM-PRIVADA'],
                ['student' => $this->two->ulid, 'observation' => 'OBS-DOIS-PRIVADA'],
            ],
        ])->assertSessionHasNoErrors();

        // 13/10: a observação do aluno 1 e os próximos passos PARTILHADOS; a do aluno 2 não.
        $this->saveSession($this->author, $this->school, $this->support, '2026-10-13', 'done', [
            'summary' => 'SUMARIO-PRIVADO-2',
            'next_steps' => 'PASSOS-PARTILHADOS',
            'share_next_steps' => true,
            'participants' => [
                ['student' => $this->one->ulid, 'observation' => 'OBS-UM-PARTILHADA', 'share' => true],
                ['student' => $this->two->ulid, 'observation' => 'OBS-DOIS-NAO-PARTILHADA'],
            ],
        ])->assertSessionHasNoErrors();

        // O colega passa a acompanhar o aluno 1 DEPOIS de estas sessões existirem (D8).
        $this->accompany($this->school, $this->one, $this->later, $this->head, ['starts_on' => '2026-10-14']);
    }

    private function progressUrl(): string
    {
        $enrollment = $this->inTenant($this->school, fn () => Enrollment::query()->where('student_id', $this->one->id)->firstOrFail());

        return "/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}";
    }

    private function body($response): string
    {
        return $this->propsJson($response);
    }

    // ------------------------------------------------------------------ autor

    #[Test]
    public function the_author_reads_every_note_of_every_participant_of_their_own_sessions(): void
    {
        $response = $this->actAs($this->author, $this->school)->get('/acompanhamento/diario?from=2026-09-01&to=2027-06-30');
        $response->assertOk();

        $body = $this->body($response);

        foreach (['SUMARIO-PRIVADO-1', 'SUMARIO-PRIVADO-2', 'PASSOS-PRIVADOS', 'PASSOS-PARTILHADOS', 'OBS-UM-PRIVADA', 'OBS-DOIS-PRIVADA', 'OBS-UM-PARTILHADA', 'OBS-DOIS-NAO-PARTILHADA'] as $text) {
            $this->assertStringContainsString($text, $body, "O autor devia ler {$text}.");
        }
    }

    // --------------------------------------------- acompanhante posterior (D8)

    #[Test]
    public function a_later_professional_reads_only_the_slice_of_the_student_they_accompany(): void
    {
        $response = $this->actAs($this->later, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}");
        $response->assertOk();
        $body = $this->body($response);

        // O que ELE lê: a fatia do aluno 1 — as observações individuais de OUTRO autor, de antes de acompanhar.
        $this->assertStringContainsString('OBS-UM-PRIVADA', $body);
        $this->assertStringContainsString('OBS-UM-PARTILHADA', $body);
        // E que o aluno tem um apoio, quando e com quem.
        $response->assertInertia(fn ($page) => $page->has('supports', 1)->where('supports.0.modality_label', 'Apoio em grupo')->where('supports.0.professional', 'Autora do Apoio')
            ->has('interventions', 2));

        // E os próximos passos que o autor marcou como partilhados — nunca os outros.
        $this->assertStringContainsString('PASSOS-PARTILHADOS', $body);

        // O que NÃO lê: outro aluno, sumário, próximos passos não partilhados do outro autor, local.
        foreach (['OBS-DOIS-PRIVADA', 'OBS-DOIS-NAO-PARTILHADA', 'Aluna Dois', 'SUMARIO-PRIVADO', 'PASSOS-PRIVADOS', 'LOCAL-SALA-SECRETA'] as $text) {
            $this->assertStringNotContainsString($text, $body, "O acompanhante posterior não devia ler {$text}.");
        }
    }

    #[Test]
    public function a_later_professional_cannot_open_a_student_they_do_not_accompany_or_the_diary_of_the_author(): void
    {
        $this->actAs($this->later, $this->school)->get("/acompanhamento/alunos/{$this->two->ulid}")->assertNotFound();

        $session = $this->sessionOf($this->school, $this->support, '2026-10-13');
        $this->actAs($this->later, $this->school)->put("/acompanhamento/diario/sessoes/{$session->ulid}", ['action' => 'save', 'summary' => 'x'])->assertNotFound();

        // O diário dele é o dele: não há nada do autor.
        $body = $this->body($this->actAs($this->later, $this->school)->get('/acompanhamento/diario?from=2026-09-01&to=2027-06-30'));
        foreach (['OBS-', 'SUMARIO-', 'PASSOS-', 'Aluno Um', 'Aluna Dois'] as $text) {
            $this->assertStringNotContainsString($text, $body);
        }
    }

    #[Test]
    public function ending_the_accompaniment_revokes_the_reading_of_the_history_on_the_next_request(): void
    {
        $this->actAs($this->later, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")->assertOk();

        $this->inTenant($this->school, function (): void {
            $accompaniment = Accompaniment::query()->where('user_id', $this->later->id)->firstOrFail();
            $accompaniment->forceFill(['ended_at' => now(), 'ended_by' => $this->head->id, 'ends_on' => '2026-10-15'])->save();
        });

        $this->actAs($this->later, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")->assertNotFound();
    }

    // ----------------------------------------------- professor da turma (D7)

    #[Test]
    public function the_class_teacher_reads_that_the_student_has_a_support_and_only_what_was_marked_shared(): void
    {
        foreach ([$this->classTeacher, $this->observer] as $viewer) {
            $response = $this->actAs($viewer, $this->school)->get($this->progressUrl());
            $response->assertOk();
            $body = $this->body($response);

            $response->assertInertia(fn ($page) => $page
                ->has('supportNotice.supports', 1)
                ->where('supportNotice.supports.0.professional', 'Autora do Apoio')
                ->where('supportNotice.supports.0.modality_label', 'Apoio em grupo')
                ->where('supportNotice.supports.0.weekday_label', 'terça-feira')
                ->where('supportNotice.supports.0.start_time', '10:00')
                ->has('supportNotice.shared', 1));

            // O que partilhou, lê.
            $this->assertStringContainsString('OBS-UM-PARTILHADA', $body);
            $this->assertStringContainsString('PASSOS-PARTILHADOS', $body);

            // O diário, as notas por partilhar, o sumário, o local e o outro aluno, nunca.
            foreach (['OBS-UM-PRIVADA', 'OBS-DOIS', 'SUMARIO-', 'PASSOS-PRIVADOS', 'LOCAL-SALA-SECRETA', 'Aluna Dois'] as $text) {
                $this->assertStringNotContainsString($text, $body, "{$viewer->name} não devia ler {$text}.");
            }
        }
    }

    #[Test]
    public function sharing_is_the_authors_act_per_record_and_can_be_withdrawn_later(): void
    {
        $session = $this->sessionOf($this->school, $this->support, '2026-10-13');

        $this->actAs($this->author, $this->school)->put("/acompanhamento/diario/sessoes/{$session->ulid}", [
            'action' => 'save',
            'share_next_steps' => false,
            'participants' => [['student' => $this->one->ulid, 'share' => false]],
        ])->assertSessionHasNoErrors();

        $response = $this->actAs($this->classTeacher, $this->school)->get($this->progressUrl());
        $body = $this->body($response);
        $this->assertStringNotContainsString('OBS-UM-PARTILHADA', $body);
        $this->assertStringNotContainsString('PASSOS-PARTILHADOS', $body);
        $response->assertInertia(fn ($page) => $page->has('supportNotice.supports', 1)->has('supportNotice.shared', 0));
    }

    #[Test]
    public function the_class_teacher_cannot_open_the_diary_or_edit_a_session_of_the_author(): void
    {
        $session = $this->sessionOf($this->school, $this->support, '2026-10-13');

        $this->actAs($this->classTeacher, $this->school)->put("/acompanhamento/diario/sessoes/{$session->ulid}", ['action' => 'save', 'summary' => 'x'])->assertNotFound();
        $this->actAs($this->classTeacher, $this->school)->put("/acompanhamento/horarios/atividades/{$this->support->ulid}", ['kind' => 'student_support', 'title' => 'X', 'day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:45'])->assertNotFound();
        $this->actAs($this->classTeacher, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")->assertNotFound();
    }

    // ------------------------------------------- responsável, sem relação, fora

    #[Test]
    public function the_responsible_who_does_not_accompany_reads_nothing_of_the_content(): void
    {
        foreach (['/acompanhamento/diario?from=2026-09-01&to=2027-06-30', '/acompanhamento/horarios', '/acompanhamento/organizacao'] as $url) {
            $response = $this->actAs($this->head, $this->school)->get($url);
            $response->assertOk();
            $body = $this->body($response);

            foreach (['OBS-', 'SUMARIO-', 'PASSOS-', 'LOCAL-SALA', 'Apoio Tutorial'] as $text) {
                $this->assertStringNotContainsString($text, $body, "O responsável não devia ler {$text} em {$url}.");
            }
        }

        $session = $this->sessionOf($this->school, $this->support, '2026-10-13');
        $this->actAs($this->head, $this->school)->put("/acompanhamento/diario/sessoes/{$session->ulid}", ['action' => 'save', 'summary' => 'x'])->assertNotFound();
        $this->actAs($this->head, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}")->assertNotFound();
        $this->actAs($this->head, $this->school)->get('/acompanhamento/diario/exportar?from=2026-09-01&to=2027-06-30')->assertOk();
    }

    #[Test]
    public function an_unrelated_member_and_another_organization_get_nothing_and_404_on_forged_ulids(): void
    {
        $session = $this->sessionOf($this->school, $this->support, '2026-10-13');
        [$outsider, $own] = $this->personalAccount('Profissional de Fora');

        foreach ([[$this->unrelated, $this->school], [$outsider, $own]] as [$actor, $organization]) {
            $this->actAs($actor, $organization)->put("/acompanhamento/diario/sessoes/{$session->ulid}", ['action' => 'save', 'summary' => 'x'])->assertNotFound();
            $this->actAs($actor, $organization)->delete("/acompanhamento/horarios/atividades/{$this->support->ulid}")->assertNotFound();
            $this->actAs($actor, $organization)->get("/acompanhamento/alunos/{$this->one->ulid}")->assertNotFound();
        }

        // Registar numa atividade alheia: 404 a quem está na mesma organização, «não existe» a quem está fora.
        $this->actAs($this->unrelated, $this->school)->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $this->support->ulid, 'occurs_on' => '2026-10-20', 'action' => 'done'])->assertNotFound();
        $this->actAs($outsider, $own)->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $this->support->ulid, 'occurs_on' => '2026-10-20', 'action' => 'done'])->assertNotFound();

        // A atividade de um colega e uma que não existe respondem exatamente o mesmo.
        $real = $this->actAs($this->unrelated, $this->school)->postJson('/acompanhamento/diario/sessoes', ['activity_ulid' => $this->support->ulid, 'occurs_on' => '2026-10-20', 'action' => 'done']);
        $forged = $this->actAs($this->unrelated, $this->school)->postJson('/acompanhamento/diario/sessoes', ['activity_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'occurs_on' => '2026-10-20', 'action' => 'done']);
        $real->assertNotFound();
        $forged->assertNotFound();
        $this->assertSame($real->json('message'), $forged->json('message'));

        // Nada mudou: a sessão do autor continua intacta.
        $this->assertSame('done', $this->sessionOf($this->school, $this->support, '2026-10-13')->status->value);
        $this->assertNull($this->sessionOf($this->school, $this->support, '2026-10-20'));
    }

    // -------------------------------------------- continuidade quando sai (D8)

    #[Test]
    public function when_the_author_leaves_the_sessions_stay_as_history_the_support_closes_and_a_later_professional_still_reads_the_slice(): void
    {
        app(LeaveOrganization::class)->leave($this->school, $this->author);

        // As sessões ficam, com a autoria.
        $session = $this->sessionOf($this->school, $this->support, '2026-10-13');
        $this->assertNotNull($session);
        $this->assertSame($this->author->id, $session->user_id);
        $this->assertSame(2, $this->inTenant($this->school, fn () => TimetableActivitySession::query()->where('has_participants', true)->count()));

        // O apoio fecha: a vigência acaba e os participantes saem com ele.
        $support = $this->inTenant($this->school, fn () => $this->support->fresh()->load('participants'));
        $this->assertSame('2026-10-15', $support->ends_on->toDateString());
        $this->assertSame(['2026-10-15', '2026-10-15'], $support->participants->map(fn ($participant) => $participant->ends_on->toDateString())->all());

        // O profissional que acompanha o aluno hoje continua a ler a fatia dele.
        $response = $this->actAs($this->later, $this->school)->get("/acompanhamento/alunos/{$this->one->ulid}");
        $response->assertOk()->assertInertia(fn ($page) => $page->has('interventions', 2));
        $this->assertStringContainsString('OBS-UM-PRIVADA', $this->body($response));

        // E a turma continua a ler o que foi partilhado, e só isso.
        $classBody = $this->body($this->actAs($this->classTeacher, $this->school)->get($this->progressUrl()));
        $this->assertStringContainsString('OBS-UM-PARTILHADA', $classBody);
        $this->assertStringNotContainsString('OBS-UM-PRIVADA', $classBody);
    }

    // ----------------------------------------------------------- a tabela

    #[Test]
    public function the_reading_table_declares_each_support_information_type_and_the_code_agrees_with_it(): void
    {
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::SUPPORTS_PLANNED));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::SUPPORTS_PLANNED));

        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::SUPPORT_STUDENT_SLICE));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::SUPPORT_STUDENT_SLICE));

        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::SUPPORT_SHARED_NOTES));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::SUPPORT_SHARED_NOTES));

        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::SUPPORT_UNSHARED_AND_OTHERS));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::SUPPORT_UNSHARED_AND_OTHERS));

        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::SUPPORT_OWN_SESSIONS));
    }
}

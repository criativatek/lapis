<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicYear;
use App\Models\AdaptationExceptionOutcome;
use App\Models\AssessmentAdaptationException;
use App\Models\AuditEvent;
use App\Models\ClassGroup;
use App\Models\ClassGroupMembership;
use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentStudentComment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\EnrollmentHistory;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REMOVER UM ALUNO DA TURMA — e o que acontece quando já não se pode.
 *
 * Uma inscrição enganada apaga-se. Uma inscrição com história não: todas as
 * chaves estrangeiras que chegam a `enrollments` são RESTRICT de propósito
 * (§13.3), e a base de dados recusa. O que estes testes protegem é o que o
 * professor vê quando isso acontece — uma frase que explica, e não o erro
 * genérico que em produção levou alguém a tentar três vezes seguidas.
 *
 * E, acima de tudo: os dados ficam. Nada é apagado em cascata para que o botão
 * possa funcionar.
 */
class EnrollmentRemovalTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    protected function createClass(?User $owner = null): SchoolClass
    {
        $owner ??= $this->user;

        $context = app(CurrentOrganization::class)->runFor($owner->personalOrganization(), fn () => [
            'year' => AcademicYear::factory()->recycle($owner->personalOrganization())->create([
                'starts_on' => '2026-09-14',
                'ends_on' => '2027-06-30',
            ])->id,
            'subject' => Subject::factory()->recycle($owner->personalOrganization())->create()->id,
        ]);

        $this->actingAs($owner)->post('/classes', [
            'label' => '7.º A',
            'academic_year_id' => $context['year'],
            'subject_id' => $context['subject'],
        ]);

        return SchoolClass::withoutGlobalScope('organization')
            ->where('organization_id', $owner->personalOrganization()->id)
            ->latest('id')
            ->firstOrFail();
    }

    protected function enroll(SchoolClass $class, string $name, ?User $owner = null): Enrollment
    {
        $owner ??= $this->user;

        $this->actingAs($owner)->post("/classes/{$class->ulid}/students", [
            'name' => $name,
            'enrolled_on' => '2026-09-14',
        ]);

        return Enrollment::withoutGlobalScope('organization')
            ->where('class_id', $class->id)
            ->latest('id')
            ->firstOrFail();
    }

    /**
     * A frase que o professor lê. Vive no flash do Inertia, não na sessão
     * comum — a mesma leitura que o resto da suite faz.
     *
     * @return array{type: string, message: string}
     */
    protected function toast(): array
    {
        $flash = session('inertia.flash_data');

        $this->assertIsArray($flash, 'Nenhuma mensagem foi mostrada ao professor.');
        $this->assertArrayHasKey('toast', $flash);

        return $flash['toast'];
    }

    /** Uma avaliação registada — a dependência mais comum, e a do relato de produção. */
    protected function scoreFor(SchoolClass $class, Enrollment $enrollment, ?User $owner = null): StudentItemScore
    {
        $owner ??= $this->user;

        return app(CurrentOrganization::class)->runFor(
            $owner->personalOrganization(),
            function () use ($class, $enrollment, $owner): StudentItemScore {
                $instrument = Instrument::factory()
                    ->recycle($owner->personalOrganization())
                    ->for($class, 'schoolClass')
                    ->create();

                return StudentItemScore::factory()
                    ->recycle($owner->personalOrganization())
                    ->create([
                        'instrument_id' => $instrument->id,
                        'instrument_item_id' => InstrumentItem::factory()->for($instrument)->create()->id,
                        'enrollment_id' => $enrollment->id,
                    ]);
            },
        );
    }

    // ------------------------------------------------- a inscrição enganada

    #[Test]
    public function an_enrollment_with_no_history_is_still_removed(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Joao Enganado');

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}")
            ->assertRedirect();

        $this->assertNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
    }

    // ------------------------------------------- o aluno que já não está lá

    /**
     * REMOVER DUAS VEZES O MESMO ALUNO NÃO É UM ERRO.
     *
     * `enrollments` não tem soft delete, de propósito: uma inscrição enganada
     * apagada some mesmo. Só que isso torna o ULID irresolúvel no instante
     * seguinte, e o binding implícito respondia a isso com um 404 cru, dentro
     * do modal de erro do Inertia. Foi o que o professor do 7.º B viu ao
     * tentar reconstruir a turma — o botão não se desativava enquanto o pedido
     * estava a caminho, e o segundo clique caía aqui. O estado final é o que
     * ele pediu; a resposta passa a dizê-lo.
     */
    #[Test]
    public function removing_the_same_student_twice_is_answered_in_words_and_never_with_a_404(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Joao Enganado');

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}")
            ->assertRedirect();

        $second = $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}");

        $second->assertRedirect();
        $this->assertNotSame(404, $second->getStatusCode());
        $this->assertNotSame(500, $second->getStatusCode());

        $toast = $this->toast();
        $this->assertSame('success', $toast['type']);
        $this->assertStringContainsString('já não está nesta turma', $toast['message']);
    }

    #[Test]
    public function a_ulid_that_never_existed_removes_nobody_and_says_so(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Joao Que Fica');

        $response = $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/".Str::ulid()->toString());

        $response->assertRedirect();
        $this->assertNotSame(404, $response->getStatusCode());
        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
    }

    /**
     * A recusa por história continua a ser uma recusa, mesmo repetida.
     *
     * Um separador aberto há uma hora mostra o botão como estava. Carregar
     * nele outra vez não pode encontrar nem um 404 nem um 500 — encontra a
     * mesma frase, e o aluno continua na pauta com tudo o que tem.
     */
    #[Test]
    public function a_blocked_removal_stays_blocked_and_readable_when_it_is_retried(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Maria Avaliada');
        $score = $this->scoreFor($class, $enrollment);

        foreach (range(1, 3) as $attempt) {
            $response = $this->actingAs($this->user)
                ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}");

            $response->assertRedirect();
            $this->assertNotSame(404, $response->getStatusCode(), "Tentativa {$attempt}");
            $this->assertNotSame(500, $response->getStatusCode(), "Tentativa {$attempt}");
            $this->assertSame('error', $this->toast()['type'], "Tentativa {$attempt}");
        }

        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertNotNull(StudentItemScore::withoutGlobalScopes()->find($score->id));
    }

    // ----------------------------------------- a inscrição que tem história

    #[Test]
    public function an_enrollment_with_scores_is_refused_in_words_instead_of_a_server_error(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Maria Avaliada');
        $score = $this->scoreFor($class, $enrollment);

        $response = $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}");

        // O QUE ESTA FATIA EXISTE PARA GARANTIR. Não é «não apaga» — isso a
        // base de dados já fazia. É que a recusa chega como uma resposta
        // normal da aplicação, e não como um 500.
        $response->assertRedirect();
        $this->assertNotSame(500, $response->getStatusCode());

        $toast = $this->toast();
        $this->assertSame('error', $toast['type']);
        $this->assertStringContainsString('Maria Avaliada', $toast['message']);
        $this->assertStringContainsString('avaliações registadas', $toast['message']);
        $this->assertStringContainsString('preservados', $toast['message']);

        // A inscrição E a avaliação continuam exactamente onde estavam.
        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertNotNull(StudentItemScore::withoutGlobalScopes()->find($score->id));
    }

    #[Test]
    public function the_refusal_never_suggests_an_action_the_product_does_not_have(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Maria Avaliada');
        $this->scoreFor($class, $enrollment);

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}");

        $message = $this->toast()['message'];

        // NÃO EXISTE, HOJE, NENHUMA AÇÃO MANUAL que passe uma inscrição a
        // «Transferido» ou «Saiu»: esse estado só é escrito ao importar a
        // relação de turma da escola. Uma mensagem que mandasse o professor
        // fazê-lo mandava-o clicar num botão que não está lá — e é
        // precisamente o que este teste impede que alguém acrescente sem
        // primeiro construir a ação.
        foreach (['transferido', 'transferi', 'marque', 'marcar como', 'inative', 'inativar'] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                mb_strtolower($message),
                "A mensagem sugere «{$forbidden}», que não corresponde a nenhuma ação existente na aplicação.",
            );
        }
    }

    #[Test]
    public function another_restrict_relation_gives_the_very_same_guarantee(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Rui Registado');

        // «Registos» — e apagado em soft, de propósito: a linha continua lá,
        // a chave estrangeira continua a apontar para a inscrição e o DELETE
        // continuaria a falhar. Uma verificação feita através do modelo (que
        // esconde os soft-deleted) diria que não havia nada.
        $record = app(CurrentOrganization::class)->runFor(
            $this->user->personalOrganization(),
            fn (): EvidenceRecord => EvidenceRecord::create([
                'class_id' => $class->id,
                'enrollment_id' => $enrollment->id,
                'kind' => EvidenceKind::Difficulty,
                'occurred_at' => '2026-10-01',
                'description' => 'Observação registada em aula.',
                'created_by' => $this->user->id,
            ]),
        );
        $record->delete();

        $response = $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}");

        $response->assertRedirect();
        $this->assertNotSame(500, $response->getStatusCode());
        $this->assertStringContainsString('registos', $this->toast()['message']);
        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
    }

    #[Test]
    public function several_kinds_of_history_are_all_named_in_one_sentence(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Ana Completa');
        $this->scoreFor($class, $enrollment);

        app(CurrentOrganization::class)->runFor(
            $this->user->personalOrganization(),
            fn (): EvidenceRecord => EvidenceRecord::create([
                'class_id' => $class->id,
                'enrollment_id' => $enrollment->id,
                'kind' => EvidenceKind::Difficulty,
                'occurred_at' => '2026-10-01',
                'description' => 'Observação registada em aula.',
                'created_by' => $this->user->id,
            ]),
        );

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}");

        $message = $this->toast()['message'];

        $this->assertStringContainsString('avaliações registadas', $message);
        $this->assertStringContainsString('registos', $message);
        // «a e b», não «a, b» nem «a and b».
        $this->assertStringContainsString(' e ', $message);
    }

    // ---------------------------------------------- a lista tem de ser toda

    #[Test]
    public function every_foreign_key_pointing_at_enrollments_is_accounted_for(): void
    {
        $connection = DB::connection();
        $schema = $connection->getDriverName() === 'mysql' ? $connection->getDatabaseName() : null;

        // AS DUAS LISTAS, E A SOMA TEM DE DAR TUDO. `RELATIONS` é o que
        // BLOQUEIA a remoção; `CLEARED_WITH_ENROLLMENT` é o que SAI com ela.
        // Uma tabela nova com um `enrollment_id` continua a ter de aparecer
        // numa delas — o que este caso guarda é que ninguém a esquece, não
        // que ela tenha de bloquear. Classificá-la é uma decisão, e é para
        // ser tomada de propósito.
        $known = (fn (): array => array_merge(
            array_keys(static::RELATIONS),
            array_keys(static::CLEARED_WITH_ENROLLMENT),
            array_keys(static::CLEARED_ON_CONFIRMATION),
        ))->call(new EnrollmentHistory);

        $pointingAtEnrollments = [];

        foreach (Schema::getTables($schema) as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                if (strtolower((string) $foreignKey['foreign_table']) === 'enrollments') {
                    $pointingAtEnrollments[] = $table['name'];
                }
            }
        }

        sort($pointingAtEnrollments);
        sort($known);

        // O TESTE QUE IMPORTA DAQUI A UM ANO. Uma tabela nova com um
        // `enrollment_id` — e vão existir, os desdobramentos ainda nem
        // começaram — falha aqui em vez de reabrir o 500 em silêncio.
        $this->assertSame(
            $pointingAtEnrollments,
            array_values(array_unique($known)),
            'Há uma tabela com chave estrangeira para `enrollments` que EnrollmentHistory não conhece.',
        );
    }

    /**
     * O caso que fecha o beco: um aluno acrescentado por engano e metido num
     * grupo do horário continua a poder ser removido.
     *
     * Se as pertenças a grupos estivessem na lista que BLOQUEIA, marcar uma
     * caixa numa secção de arrumação tornaria a inscrição indelével para
     * sempre — e nem tirar o aluno do grupo a desbloquearia, porque a janela
     * fechada continua a ser uma linha.
     */
    #[Test]
    public function a_student_who_only_belongs_to_a_schedule_group_can_still_be_removed(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Rita Enganada');

        app(CurrentOrganization::class)->runFor(
            $this->user->personalOrganization(),
            function () use ($class, $enrollment): void {
                $group = ClassGroup::create(['class_id' => $class->id, 'label' => 'T1', 'position' => 0]);

                ClassGroupMembership::create([
                    'class_group_id' => $group->id,
                    'enrollment_id' => $enrollment->id,
                    'effective_from' => '2026-09-01',
                    'effective_until' => null,
                ]);
            },
        );

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}")
            ->assertRedirect();

        $this->assertNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertSame(
            0,
            ClassGroupMembership::withoutGlobalScopes()->where('enrollment_id', $enrollment->id)->count(),
        );
    }

    // ------------------------------------------------------------- tenancy

    #[Test]
    public function a_teacher_from_another_organization_gets_nowhere(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Joao Silva');
        $this->scoreFor($class, $enrollment);

        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}")
            ->assertNotFound();

        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
    }

    #[Test]
    public function an_enrollment_from_another_class_is_not_reachable_through_this_one(): void
    {
        $class = $this->createClass();
        $other = $this->createClass();
        $enrollment = $this->enroll($other, 'Joao Silva');

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}")
            ->assertNotFound();

        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
    }

    // ------------------------------------------------- o que a página conta

    #[Test]
    public function the_class_page_says_who_can_still_be_removed(): void
    {
        $class = $this->createClass();
        $removable = $this->enroll($class, 'Aaa Removivel');
        $kept = $this->enroll($class, 'Bbb Avaliada');
        $this->scoreFor($class, $kept);

        $this->actingAs($this->user)->get("/classes/{$class->ulid}")
            ->assertInertia(fn ($page) => $page
                ->where('students.0.name', 'Aaa Removivel')
                ->where('students.0.can_be_removed', true)
                ->where('students.1.name', 'Bbb Avaliada')
                ->where('students.1.can_be_removed', false)
                ->etc());

        $this->assertNotNull($removable);
    }

    #[Test]
    public function asking_the_whole_class_costs_the_same_as_asking_one_student(): void
    {
        $class = $this->createClass();

        foreach (range(1, 12) as $number) {
            $this->enroll($class, "Aluno {$number}");
        }

        $history = app(EnrollmentHistory::class);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        app(CurrentOrganization::class)->runFor(
            $this->user->personalOrganization(),
            fn () => $history->idsWithHistoryIn($class),
        );

        // Uma query pelos ids da turma, mais uma por relação. NUNCA uma por
        // aluno: doze alunos ou trinta, o custo é o mesmo — que é a condição
        // sob a qual esta antecipação pode viver no ecrã da turma.
        // 22, com as duas relações da grelha de correção do superior (células e estados).
        // 20, MEDIDO E NÃO DEDUZIDO — 1 + 18 + 1 (as três tabelas do ensino superior
        // experimental — provas, melhorias e exames — passaram a ser relações, e o
        // histórico das classificações do superior é a quarta).
        //
        // `idsWithHistoryIn()` custa uma query pelos ids da turma mais uma
        // por entrada de `EnrollmentHistory::RELATIONS` (são catorze, agora
        // que `enrollment_characterisations`, `external_subject_results` e
        // `record_followup_cases` (0.164.0) passaram a ser três delas): quinze.
        //
        // A DÉCIMA QUINTA NÃO É DO SERVIÇO, É DESTE TESTE:
        // `$this->user->personalOrganization()` é avaliado como ARGUMENTO de
        // `runFor()`, já dentro da janela do `DB::listen` aberta acima, e faz
        // o seu próprio `->first()`. O `runFor()` em si não consulta nada —
        // troca uma propriedade e devolve. Dizer o contrário seria pôr no
        // comentário uma explicação que o código não confirma.
        //
        // O QUE ESTE CASO GUARDA NÃO É O NÚMERO: é que ele acompanha as
        // RELAÇÕES e nunca os ALUNOS. São doze alunos aqui de propósito, e
        // o custo teria de ser exatamente o mesmo com trinta.
        // VINTE E UMA desde o histórico das retificações do Ensino Superior: é mais
        // uma entrada de `RELATIONS` (`higher_education_corrections`), logo mais uma
        // query fixa, que continua a não depender do número de alunos.
        $this->assertLessThanOrEqual(23, $queries, 'idsWithHistoryIn cresceu com o número de alunos.');
    }

    #[Test]
    public function asking_which_students_need_confirmation_costs_a_fixed_number_of_queries(): void
    {
        $class = $this->createClass();

        foreach (range(1, 12) as $number) {
            $this->enroll($class, "Aluno {$number}");
        }

        $history = app(EnrollmentHistory::class);
        $organization = $this->user->personalOrganization();

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        app(CurrentOrganization::class)->runFor(
            $organization,
            fn () => $history->labelsNeedingConfirmationIn($class),
        );

        // 1 pelos ids da turma + 1 por tabela de CLEARED_ON_CONFIRMATION (duas).
        // Nunca por aluno: com doze ou com trinta, o custo é o mesmo.
        $this->assertLessThanOrEqual(3, $queries, 'labelsNeedingConfirmationIn cresceu com o número de alunos.');
    }

    // ------------------------------------------ comentários: pergunta-se antes

    /** Um comentário do professor sobre o aluno num elemento de avaliação. */
    protected function commentFor(SchoolClass $class, Enrollment $enrollment, string $body = 'Apanhado a copiar na Q2'): InstrumentStudentComment
    {
        $organization = $this->user->personalOrganization();

        return app(CurrentOrganization::class)->runFor(
            $organization,
            function () use ($class, $enrollment, $body, $organization): InstrumentStudentComment {
                $instrument = Instrument::factory()
                    ->recycle($organization)
                    ->for($class, 'schoolClass')
                    ->create();

                return InstrumentStudentComment::create([
                    'instrument_id' => $instrument->id,
                    'enrollment_id' => $enrollment->id,
                    'body' => $body,
                    'lock_version' => 1,
                ]);
            },
        );
    }

    #[Test]
    public function a_student_with_only_comments_is_not_removed_without_confirmation(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Maria Comentada');
        $this->commentFor($class, $enrollment);

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}")
            ->assertRedirect();

        $toast = $this->toast();
        $this->assertSame('error', $toast['type']);
        $this->assertSame(
            'Maria Comentada tem observações nos elementos de avaliação. Confirme a remoção para as apagar.',
            $toast['message'],
        );
        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertSame(1, DB::table('instrument_student_comments')->count());
    }

    #[Test]
    public function confirming_removes_the_student_and_discards_the_comments_with_a_counted_audit(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Maria Comentada');
        $this->commentFor($class, $enrollment, 'Texto privado');
        $this->commentFor($class, $enrollment, 'Outro texto privado');

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}", ['confirm_discard' => true])
            ->assertRedirect();

        $this->assertNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertSame(0, DB::table('instrument_student_comments')->count());

        $event = AuditEvent::where('event', 'enrollment.removed')->latest('id')->firstOrFail();
        $this->assertSame(2, $event->properties['discarded_comments']);
        $this->assertStringNotContainsString('Texto privado', (string) json_encode($event->properties, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function confirmation_does_not_unblock_a_student_with_other_history(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Maria Avaliada');
        $this->scoreFor($class, $enrollment);
        $this->commentFor($class, $enrollment);

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}", ['confirm_discard' => true])
            ->assertRedirect();

        $this->assertStringContainsString('avaliações registadas', $this->toast()['message']);
        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertSame(1, DB::table('instrument_student_comments')->count());
    }

    #[Test]
    public function the_class_page_lists_what_a_removal_would_discard(): void
    {
        $class = $this->createClass();
        $this->enroll($class, 'Aaa Limpa');
        $commented = $this->enroll($class, 'Bbb Comentada');
        $this->commentFor($class, $commented);
        $blocked = $this->enroll($class, 'Ccc Avaliada');
        $this->scoreFor($class, $blocked);
        $this->commentFor($class, $blocked);

        $this->actingAs($this->user)->get("/classes/{$class->ulid}")
            ->assertInertia(fn ($page) => $page
                ->where('students.0.removal_discards', [])
                ->where('students.1.can_be_removed', true)
                ->where('students.1.removal_discards', ['observações nos elementos de avaliação'])
                ->where('students.2.can_be_removed', false)
                ->where('students.2.removal_discards', [])
                ->etc());
    }

    // ------------------------------------------------- sessão de suporte técnico

    /**
     * Uma exceção à aplicação de uma adaptação, numa medida que não aponta para a inscrição
     * (uma medida da turma, como uma ancorada no aluno): não prende o aluno, só sai com
     * confirmação.
     */
    protected function adaptationExceptionFor(SchoolClass $class, Enrollment $enrollment): AssessmentAdaptationException
    {
        return app(CurrentOrganization::class)->runFor(
            $this->user->personalOrganization(),
            function () use ($class, $enrollment): AssessmentAdaptationException {
                $instrument = Instrument::factory()
                    ->recycle($this->user->personalOrganization())
                    ->for($class, 'schoolClass')
                    ->create();

                $measure = new Intervention;
                $measure->forceFill([
                    'class_id' => $class->id, 'enrollment_id' => null, 'target_type' => InterventionTargetType::SchoolClass,
                    'intervention_type' => InterventionType::ExtraTime, 'domain_relation' => InterventionDomainRelation::None, 'title' => 'Medida',
                    'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                    'started_on' => '2026-11-01', 'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime, 'created_by' => $this->user->id,
                ])->save();

                return AssessmentAdaptationException::create([
                    'instrument_id' => $instrument->id,
                    'enrollment_id' => $enrollment->id,
                    'intervention_id' => $measure->id,
                    'adaptation_code' => 'extra_time',
                    'outcome' => AdaptationExceptionOutcome::NotApplied,
                    'note' => 'Nota fictícia',
                    'lock_version' => 1,
                    'created_by' => $this->user->id,
                ]);
            },
        );
    }

    #[Test]
    public function a_support_session_cannot_discard_the_teachers_history_by_removing_a_student(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Aluna Fictícia Suporte');
        $this->adaptationExceptionFor($class, $enrollment);
        $this->commentFor($class, $enrollment);

        foreach ([['confirm_discard' => true], []] as $data) {
            $this->actingAs($this->user)
                ->withSession(['impersonator_id' => $this->user->id + 1000])
                ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}", $data)
                ->assertForbidden();
        }

        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertSame(1, DB::table('assessment_adaptation_exceptions')->count());
        $this->assertSame(1, DB::table('instrument_student_comments')->count());
    }

    #[Test]
    public function a_support_session_still_removes_a_student_added_by_mistake(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Joao Enganado');

        $this->actingAs($this->user)
            ->withSession(['impersonator_id' => $this->user->id + 1000])
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}")
            ->assertRedirect();

        $this->assertNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
    }

    #[Test]
    public function a_support_session_cannot_send_the_confirmation_even_for_a_student_without_history(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Joao Enganado');

        $this->actingAs($this->user)
            ->withSession(['impersonator_id' => $this->user->id + 1000])
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}", ['confirm_discard' => true])
            ->assertForbidden();

        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
    }

    #[Test]
    public function in_a_support_session_a_student_with_blocking_history_gets_the_usual_refusal(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Maria Avaliada');
        $this->scoreFor($class, $enrollment);

        $this->actingAs($this->user)
            ->withSession(['impersonator_id' => $this->user->id + 1000])
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}")
            ->assertRedirect();

        $toast = $this->toast();
        $this->assertSame('error', $toast['type']);
        $this->assertStringContainsString('avaliações registadas', $toast['message']);
        $this->assertNotNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertSame(1, DB::table('student_item_scores')->count());
    }

    #[Test]
    public function outside_a_support_session_confirming_discards_the_adaptation_exceptions_too(): void
    {
        $class = $this->createClass();
        $enrollment = $this->enroll($class, 'Aluna Fictícia Confirmada');
        $this->adaptationExceptionFor($class, $enrollment);

        $this->actingAs($this->user)
            ->delete("/classes/{$class->ulid}/students/{$enrollment->ulid}", ['confirm_discard' => true])
            ->assertRedirect();

        $this->assertNull(Enrollment::withoutGlobalScopes()->find($enrollment->id));
        $this->assertSame(0, DB::table('assessment_adaptation_exceptions')->count());
    }
}

<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accompaniments\CreateAccompaniment;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\AuditEvent;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * RESPONSABILIDADES MÚLTIPLAS NUM ACOMPANHAMENTO (docs/domain-model.md §10.11;
 * docs/educacao-especial-decisoes.md, adenda de 2026-12-12). Um profissional que acumula
 * responsabilidades sobre o mesmo aluno tem-nas no MESMO acompanhamento: a lista nunca é
 * vazia, lê-se sempre pela ordem do vocabulário, decide a quem chegam os pedidos de
 * colaboração e o aviso «Sem apoio marcado», passa inteira numa reatribuição e não alarga
 * nem estreita o acesso ao aluno. A migração copia a responsabilidade que cada
 * acompanhamento já tinha. SÓ DADOS FICTÍCIOS. O relógio fixa-se ANTES de criar dados.
 */
class AccompanimentMultipleResponsibilitiesTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $specialist;

    private User $tutor;

    private User $newcomer;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Diretora de Turma Fictícia');
        $this->specialist = $this->plainUser('Professora de Educação Especial Fictícia');
        $this->tutor = $this->plainUser('Tutora Fictícia');
        $this->newcomer = $this->plainUser('Profissional Nova Fictícia');

        $this->school = $this->institution($this->head, [$this->teacher, $this->specialist, $this->tutor, $this->newcomer]);
        $this->class = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Acumulada', number: 4);
    }

    /**
     * @param  list<string>  $responsibilities
     * @param  array<string, mixed>  $attributes
     */
    private function accompanyWith(User $professional, array $responsibilities, array $attributes = [], ?Student $student = null): Accompaniment
    {
        $accompaniment = $this->accompany($this->school, $student ?? $this->student, $professional, $this->head, $attributes + ['responsibility' => $responsibilities[0]]);
        $this->inTenant($this->school, fn () => $accompaniment->syncResponsibilities($responsibilities));

        return $this->reload($accompaniment);
    }

    private function reload(Accompaniment $accompaniment): Accompaniment
    {
        return $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->findOrFail($accompaniment->id));
    }

    /**
     * @return list<string>
     */
    private function rows(Accompaniment $accompaniment): array
    {
        return DB::table('accompaniment_responsibilities')
            ->where('accompaniment_id', $accompaniment->id)
            ->orderBy('responsibility')
            ->pluck('responsibility')
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $viewer, string $uri): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $this->school)->get($uri)->assertOk())->toArray()['props'];
    }

    private function awaiting(User $viewer): int
    {
        return (int) $this->props($viewer, '/acompanhamento/pedidos')['awaiting'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function toHolders(array $overrides = []): CollaborationRequest
    {
        return $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, $overrides + ['recipient_type' => 'accompaniers']));
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2027_01_02_000100_create_accompaniment_responsibilities_table.php');
    }

    // ------------------------------------------------------------ a migração
    //
    // SEM DDL DEPOIS DE CRIAR DADOS: em MySQL um CREATE/DROP confirma a transação do teste e
    // os dados ficariam na base para os testes seguintes. A tabela já existe; o que aqui se
    // prova é a CÓPIA (a parte de `up()` que toca em dados) e a RECUSA da reversão. A
    // reversão e a recriação sem dados estão em AccompanimentMigrationTest.

    #[Test]
    public function the_migration_copies_the_responsibility_of_current_ended_and_scheduled_accompaniments_and_is_idempotent(): void
    {
        $current = $this->accompany($this->school, $this->student, $this->specialist, $this->head, ['responsibility' => 'co_teaching']);
        $ended = $this->accompany($this->school, $this->student, $this->tutor, $this->head, [
            'responsibility' => 'tutoring', 'ends_on' => '2026-10-01', 'ended_at' => '2026-10-01 12:00:00', 'ended_by' => $this->head->id,
        ]);
        $scheduled = $this->accompany($this->school, $this->student, $this->newcomer, $this->head, ['responsibility' => 'plan_coordination', 'starts_on' => '2026-11-20']);
        $before = DB::table('accompaniments')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();

        // Como a base estava antes desta versão: os acompanhamentos existem, as linhas não.
        DB::table('accompaniment_responsibilities')->delete();

        $this->migration()->up();

        $this->assertSame(['co_teaching'], $this->rows($current));
        $this->assertSame(['tutoring'], $this->rows($ended));
        $this->assertSame(['plan_coordination'], $this->rows($scheduled));
        $this->assertSame(3, DB::table('accompaniment_responsibilities')->count());

        // Outra vez: não escreve nada, nem em `accompaniments`.
        $this->migration()->up();
        $this->assertSame(3, DB::table('accompaniment_responsibilities')->count());
        $this->assertEquals($before, DB::table('accompaniments')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all());

        // Uma lista já maior não é tocada por correr outra vez.
        $this->inTenant($this->school, fn () => $this->reload($current)->syncResponsibilities(['co_teaching', 'direct_support']));
        $this->migration()->up();
        $this->assertSame(['co_teaching', 'direct_support'], $this->rows($current));
        $this->assertSame(4, DB::table('accompaniment_responsibilities')->count());
    }

    #[Test]
    public function the_reversal_refuses_while_an_accompaniment_holds_more_than_one_responsibility(): void
    {
        $several = $this->accompanyWith($this->specialist, ['direct_support', 'co_teaching']);
        $this->accompanyWith($this->tutor, ['tutoring']);

        try {
            $this->migration()->down();
            $this->fail('A reversão devia ter sido recusada.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('mais de uma responsabilidade', $exception->getMessage());
        }

        // Nada saiu: a tabela e as linhas ficam, e a coluna antiga guarda a principal.
        $this->assertTrue(Schema::hasTable('accompaniment_responsibilities'));
        $this->assertSame(['co_teaching', 'direct_support'], $this->rows($several));
        $this->assertSame('direct_support', DB::table('accompaniments')->where('id', $several->id)->value('responsibility'));
    }

    #[Test]
    public function the_table_refuses_a_repeated_responsibility(): void
    {
        $accompaniment = $this->accompanyWith($this->specialist, ['direct_support', 'co_teaching']);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('accompaniment_responsibilities')->insert(['accompaniment_id' => $accompaniment->id, 'responsibility' => 'co_teaching']);
    }

    // ------------------------------------------------------------ criar

    #[Test]
    public function the_head_assigns_one_accompaniment_with_several_responsibilities(): void
    {
        $this->actAs($this->head, $this->school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $this->student->ulid, 'professional_id' => $this->specialist->id,
            // Escolhidas fora de ordem: a lista lê-se sempre pela ordem do vocabulário.
            'responsibilities' => ['co_teaching', 'direct_support'], 'starts_on' => '2026-10-15',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $accompaniment = $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->where('user_id', $this->specialist->id)->sole());

        $this->assertSame([AccompanimentResponsibility::DirectSupport, AccompanimentResponsibility::CoTeaching], $accompaniment->responsibilities());
        $this->assertSame('Apoio direto, Coadjuvação em sala', $accompaniment->responsibilitiesLabel());
        // A coluna antiga: a principal — a primeira da lista.
        $this->assertSame(AccompanimentResponsibility::DirectSupport, $accompaniment->responsibility);
        $this->assertSame(['co_teaching', 'direct_support'], $this->rows($accompaniment));

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.created')->sole();
        $this->assertSame(['direct_support', 'co_teaching'], $event->properties['responsibilities']);
        $this->assertSame('direct_support', $event->properties['responsibility']);
    }

    #[Test]
    public function a_personal_account_creates_with_several_and_the_old_single_key_still_works(): void
    {
        [$owner, $personal] = $this->personalAccount();

        $this->actAs($owner, $personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym',
            'responsibilities' => ['tutoring', 'consultation'],
        ])->assertSessionHasNoErrors()->assertRedirect();

        // Uma página aberta antes da atualização ainda envia a chave antiga: vale como lista de uma.
        $this->actAs($owner, $personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'class_direction',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $lists = $this->inTenant($personal, fn (): array => Accompaniment::query()->orderBy('id')->get()
            ->map(fn (Accompaniment $accompaniment): array => $accompaniment->responsibilityValues())->all());

        $this->assertSame([['tutoring', 'consultation'], ['class_direction']], $lists);
    }

    #[Test]
    public function an_accompaniment_never_has_zero_responsibilities(): void
    {
        $payload = ['mode' => 'existing', 'student' => $this->student->ulid, 'professional_id' => $this->specialist->id, 'starts_on' => '2026-10-15'];

        $this->actAs($this->head, $this->school)->post('/acompanhamento', $payload)->assertSessionHasErrors('responsibilities');
        $this->actAs($this->head, $this->school)->post('/acompanhamento', $payload + ['responsibilities' => []])->assertSessionHasErrors('responsibilities');
        $this->actAs($this->head, $this->school)->post('/acompanhamento', $payload + ['responsibilities' => ['inventada']])->assertSessionHasErrors('responsibilities.0');
        $this->actAs($this->head, $this->school)->post('/acompanhamento', $payload + ['responsibilities' => ['tutoring', 'tutoring']])->assertSessionHasErrors('responsibilities.0');
        $this->assertSame(0, $this->inTenant($this->school, fn (): int => Accompaniment::count()));

        // Editar para nenhuma também não.
        $existing = $this->accompanyWith($this->specialist, ['direct_support', 'co_teaching']);
        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$existing->ulid}/condicoes", ['responsibilities' => [], 'starts_on' => '2026-09-14'])
            ->assertSessionHasErrors('responsibilities');
        $this->assertSame(['co_teaching', 'direct_support'], $this->rows($existing));

        // Nem por baixo: o modelo recusa uma lista vazia, e qualquer gravação deixa pelo menos uma linha.
        try {
            $this->inTenant($this->school, fn () => $existing->syncResponsibilities([]));
            $this->fail('Uma lista vazia devia ter sido recusada.');
        } catch (InvalidArgumentException) {
            $this->assertSame(['co_teaching', 'direct_support'], $this->rows($existing));
        }

        $plain = $this->accompany($this->school, $this->student, $this->tutor, $this->head, ['responsibility' => 'tutoring']);
        $this->assertSame(['tutoring'], $this->rows($plain));
    }

    #[Test]
    public function a_second_accompaniment_of_the_same_student_by_the_same_professional_is_refused_and_points_to_the_existing_one(): void
    {
        $existing = $this->accompanyWith($this->specialist, ['co_teaching']);

        // Outra responsabilidade já não justifica outro acompanhamento: acrescenta-se à lista.
        $this->actAs($this->head, $this->school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $this->student->ulid, 'professional_id' => $this->specialist->id,
            'responsibilities' => ['direct_support'], 'starts_on' => '2026-10-15',
        ])->assertSessionHasErrors(['student', 'existing_accompaniment' => $existing->ulid]);

        $this->assertSame(1, $this->inTenant($this->school, fn (): int => Accompaniment::query()->where('user_id', $this->specialist->id)->count()));

        // Outro profissional, o mesmo aluno: continua a poder.
        $this->actAs($this->head, $this->school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $this->student->ulid, 'professional_id' => $this->tutor->id,
            'responsibilities' => ['direct_support'], 'starts_on' => '2026-10-15',
        ])->assertSessionHasNoErrors();

        // Sucessivos (sem sobreposição) continuam a poder: o primeiro termina a 31/10, o novo começa a 1/11.
        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$existing->ulid}/condicoes", [
            'responsibilities' => ['co_teaching'], 'starts_on' => '2026-09-14', 'ends_on' => '2026-10-31',
        ])->assertSessionHasNoErrors();
        $this->actAs($this->head, $this->school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $this->student->ulid, 'professional_id' => $this->specialist->id,
            'responsibilities' => ['direct_support'], 'starts_on' => '2026-11-01',
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->inTenant($this->school, fn (): int => Accompaniment::query()->where('user_id', $this->specialist->id)->count()));
    }

    #[Test]
    public function two_accompaniments_that_already_overlapped_keep_working_and_are_never_merged(): void
    {
        // Como se criavam antes: dois acompanhamentos vigentes do mesmo profissional ao mesmo aluno.
        $coTeaching = $this->accompany($this->school, $this->student, $this->specialist, $this->head, ['responsibility' => 'co_teaching']);
        $direct = $this->accompany($this->school, $this->student, $this->specialist, $this->head, ['responsibility' => 'direct_support', 'starts_on' => '2026-09-20']);

        // Cada um continua editável (datas e outras responsabilidades)…
        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$direct->ulid}/condicoes", [
            'responsibilities' => ['direct_support', 'tutoring'], 'starts_on' => '2026-09-21', 'ends_on' => '2027-06-30',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['direct_support', 'tutoring'], $this->reload($direct)->responsibilityValues());
        $this->assertSame(['co_teaching'], $this->reload($coTeaching)->responsibilityValues());

        // …mas a mesma responsabilidade nos dois em simultâneo continua a ser um engano.
        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$direct->ulid}/condicoes", [
            'responsibilities' => ['direct_support', 'co_teaching'], 'starts_on' => '2026-09-21',
        ])->assertSessionHasErrors('responsibilities');

        // O acesso e a lista continuam: dois acompanhamentos, duas linhas.
        $rows = $this->props($this->specialist, '/acompanhamento/alunos')['accompaniments'];
        $this->assertCount(2, $rows);
        $this->assertTrue($this->inTenant($this->school, fn (): bool => app(StudentAccess::class)->currentAccompaniment($this->specialist, $this->student) !== null));
    }

    #[Test]
    public function moving_the_dates_cannot_create_a_new_overlap_with_another_accompaniment_of_the_same_student(): void
    {
        $first = $this->accompany($this->school, $this->student, $this->specialist, $this->head, ['responsibility' => 'co_teaching', 'ends_on' => '2026-10-31']);
        $second = $this->accompany($this->school, $this->student, $this->specialist, $this->head, ['responsibility' => 'direct_support', 'starts_on' => '2026-11-01']);

        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$first->ulid}/condicoes", [
            'responsibilities' => ['co_teaching'], 'starts_on' => '2026-09-14', 'ends_on' => '2026-11-15',
        ])->assertSessionHasErrors('starts_on');

        $this->assertSame('2026-10-31', $this->reload($first)->ends_on?->toDateString());
        $this->assertSame('2026-11-01', $this->reload($second)->starts_on->toDateString());
    }

    // ------------------------------------------------------------ editar

    #[Test]
    public function changing_the_responsibilities_is_an_audited_edit_with_the_lists_before_and_after_and_no_text(): void
    {
        $accompaniment = $this->accompanyWith($this->specialist, ['co_teaching'], ['purpose' => 'FINALIDADE-FICTICIA', 'shared_note' => 'NOTA-FICTICIA']);

        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", [
            'responsibilities' => ['plan_coordination', 'co_teaching', 'direct_support'], 'starts_on' => '2026-09-14',
        ])->assertSessionHasNoErrors();

        $after = $this->reload($accompaniment);
        $this->assertSame(['direct_support', 'co_teaching', 'plan_coordination'], $after->responsibilityValues());
        $this->assertSame(AccompanimentResponsibility::DirectSupport, $after->responsibility);
        // O conteúdo e as datas ficam como estavam.
        $this->assertSame('FINALIDADE-FICTICIA', $after->purpose);
        $this->assertSame('2026-09-14', $after->starts_on->toDateString());

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.terms_updated')->sole();
        $this->assertSame($this->head->id, (int) $event->causer_id);
        $this->assertContains('responsibilities', $event->properties['fields']);
        $this->assertSame(['co_teaching'], $event->properties['responsibilities_before']);
        $this->assertSame(['direct_support', 'co_teaching', 'plan_coordination'], $event->properties['responsibilities_after']);

        $dump = (string) $event->summary.json_encode($event->properties);
        foreach (['FINALIDADE-FICTICIA', 'NOTA-FICTICIA', 'Aluna Fictícia', 'Professora de Educação Especial'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }

        // Guardar o mesmo outra vez não é uma alteração: nenhum evento novo.
        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", [
            'responsibilities' => ['direct_support', 'co_teaching', 'plan_coordination'], 'starts_on' => '2026-09-14',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.terms_updated')->count());

        // Retirar a principal: a seguinte passa a sê-lo na coluna antiga.
        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", [
            'responsibilities' => ['plan_coordination', 'co_teaching'], 'starts_on' => '2026-09-14',
        ])->assertSessionHasNoErrors();
        $this->assertSame(AccompanimentResponsibility::CoTeaching, $this->reload($accompaniment)->responsibility);
        $this->assertSame(['co_teaching', 'plan_coordination'], $this->rows($accompaniment));
    }

    #[Test]
    public function the_terms_form_starts_from_the_whole_list(): void
    {
        $accompaniment = $this->accompanyWith($this->specialist, ['tutoring', 'direct_support']);

        $props = $this->props($this->head, "/acompanhamento/{$accompaniment->ulid}/condicoes");

        $this->assertSame(['direct_support', 'tutoring'], $props['accompaniment']['responsibilities']);
        $this->assertSame(array_map(fn (AccompanimentResponsibility $case): string => $case->value, AccompanimentResponsibility::cases()), array_column($props['responsibilities'], 'value'));
    }

    // ------------------------------------------------------------ apresentar

    #[Test]
    public function every_surface_shows_all_the_responsibilities_in_the_vocabulary_order(): void
    {
        $accompaniment = $this->accompanyWith($this->specialist, ['consultation', 'co_teaching', 'direct_support']);
        $label = 'Apoio direto, Coadjuvação em sala, Consulta e acompanhamento';

        // A lista de acompanhados e a Visão geral de quem acompanha.
        $this->assertSame($label, $this->props($this->specialist, '/acompanhamento/alunos')['accompaniments'][0]['responsibility_label']);
        $this->assertSame($label, $this->props($this->specialist, '/acompanhamento')['accompanied'][0]['responsibility_label']);
        // A ficha do aluno.
        $this->assertStringContainsString($label, $this->propsJson($this->actAs($this->specialist, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk()));
        // As atribuições da organização e a reatribuição.
        $this->assertSame($label, $this->props($this->head, '/acompanhamento/organizacao')['accompaniments']['data'][0]['responsibility_label']);
        $this->assertSame($label, $this->props($this->head, "/acompanhamento/{$accompaniment->ulid}/reatribuir")['accompaniment']['responsibility_label']);
        // O formulário de um pedido: a quem chega, e o contexto de quem pede a partir do acompanhamento.
        $form = $this->props($this->teacher, "/acompanhamento/alunos/{$this->student->ulid}/pedidos/novo");
        $this->assertSame(['direct_support', 'co_teaching', 'consultation'], $form['holders'][0]['responsibilities']);
        $this->assertSame($label, $form['holders'][0]['responsibility_label']);
        $mine = $this->props($this->specialist, "/acompanhamento/alunos/{$this->student->ulid}/pedidos/novo");
        $this->assertContains('O meu acompanhamento — '.$label, array_column($mine['contexts'], 'label'));
    }

    // ------------------------------------------------------------ pedidos de colaboração

    #[Test]
    public function a_request_to_a_responsibility_reaches_whoever_holds_it_among_several(): void
    {
        $this->accompanyWith($this->specialist, ['direct_support', 'co_teaching']);
        $this->accompanyWith($this->tutor, ['tutoring']);

        // À coadjuvação — que não é a principal da professora de Educação Especial.
        $request = $this->toHolders(['recipient_responsibility' => 'co_teaching']);

        $this->assertSame(1, $this->awaiting($this->specialist));
        $this->assertSame(0, $this->awaiting($this->tutor));
        $this->assertSame(1, $this->props($this->specialist, '/dashboard')['collaborationRequestsAwaiting']);
        $this->actAs($this->tutor, $this->school)->get("/acompanhamento/pedidos/{$request->ulid}")->assertNotFound();
        $this->assertContains('accept', $this->props($this->specialist, "/acompanhamento/pedidos/{$request->ulid}")['request']['actions']);

        // E ao apoio direto, a principal: chega igualmente.
        $this->toHolders(['recipient_responsibility' => 'direct_support']);
        $this->assertSame(2, $this->awaiting($this->specialist));

        // Uma responsabilidade que ninguém detém não tem destinatário.
        $this->actAs($this->teacher, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_type' => 'accompaniers', 'recipient_responsibility' => 'class_direction']))
            ->assertSessionHasErrors('recipient_responsibility');

        $this->act($this->specialist, $this->school, $request, 'accept')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($this->specialist->id, (int) $this->fresh($this->school, $request)->assignee_id);
    }

    #[Test]
    public function losing_a_responsibility_by_edit_stops_holding_it_while_the_accompaniment_and_the_access_stay(): void
    {
        $accompaniment = $this->accompanyWith($this->specialist, ['direct_support', 'co_teaching']);
        $request = $this->toHolders(['recipient_responsibility' => 'co_teaching']);
        $this->assertSame(1, $this->awaiting($this->specialist));

        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", [
            'responsibilities' => ['direct_support'], 'starts_on' => '2026-09-14',
        ])->assertSessionHasNoErrors();

        // Deixou de ser detentora DESSA: não o conta, não o lê, não lhe responde.
        $this->assertSame(0, $this->awaiting($this->specialist));
        $this->actAs($this->specialist, $this->school)->get("/acompanhamento/pedidos/{$request->ulid}")->assertNotFound();
        $this->act($this->specialist, $this->school, $request, 'accept')->assertNotFound();

        // O acompanhamento, e o acesso ao aluno, mantêm-se — a leitura não depende da responsabilidade.
        $this->assertTrue($this->reload($accompaniment)->isCurrent());
        $this->actAs($this->specialist, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();

        // Voltar a tê-la devolve o pedido.
        $this->actAs($this->head, $this->school)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", [
            'responsibilities' => ['co_teaching', 'direct_support'], 'starts_on' => '2026-09-14',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->awaiting($this->specialist));
    }

    #[Test]
    public function the_request_closes_only_when_every_holder_of_that_responsibility_declined(): void
    {
        $this->accompanyWith($this->specialist, ['direct_support', 'co_teaching']);
        $this->accompanyWith($this->newcomer, ['co_teaching', 'tutoring']);
        // Acompanha o aluno, mas sem a responsabilidade pedida: não é detentora.
        $this->accompanyWith($this->tutor, ['tutoring']);

        $request = $this->toHolders(['recipient_responsibility' => 'co_teaching']);

        $this->act($this->specialist, $this->school, $request, 'unavailable', ['note' => 'Motivo um fictício.'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Sent, $this->fresh($this->school, $request)->status);
        $this->assertSame(0, $this->awaiting($this->specialist));
        $this->assertSame(1, $this->awaiting($this->newcomer));

        $this->act($this->newcomer, $this->school, $request, 'unavailable', ['note' => 'Motivo dois fictício.'])->assertRedirect();
        $this->assertNotSame(CollaborationRequestStatus::Sent, $this->fresh($this->school, $request)->status);
        $this->assertTrue($this->fresh($this->school, $request)->status->isClosed());
    }

    #[Test]
    public function an_accompaniment_written_before_the_list_is_still_read_and_reached_by_its_single_responsibility(): void
    {
        // Um acompanhamento gravado por código anterior à lista (reposição de código): sem linhas.
        $legacy = $this->accompany($this->school, $this->student, $this->specialist, $this->head, ['responsibility' => 'co_teaching']);
        DB::table('accompaniment_responsibilities')->where('accompaniment_id', $legacy->id)->delete();

        $this->assertSame(['co_teaching'], $this->reload($legacy)->responsibilityValues());
        $this->assertSame('Coadjuvação em sala', $this->reload($legacy)->responsibilitiesLabel());

        $this->toHolders(['recipient_responsibility' => 'co_teaching']);
        $this->assertSame(1, $this->awaiting($this->specialist));

        $held = $this->inTenant($this->school, fn (): array => [
            Accompaniment::query()->holdingResponsibility('co_teaching')->count(),
            Accompaniment::query()->holdingResponsibility('direct_support')->count(),
            Accompaniment::query()->holdingAnyResponsibility(['direct_support', 'co_teaching'])->count(),
        ]);
        $this->assertSame([1, 0, 1], $held);
    }

    // ------------------------------------------------------------ pendências

    #[Test]
    public function without_support_is_flagged_when_any_of_the_responsibilities_implies_sessions(): void
    {
        $withSessions = $this->enrolled($this->school, $this->class, 'Aluno Com Coadjuvação', number: 8);
        $without = $this->enrolled($this->school, $this->class, 'Aluno Só Tutoria E Consulta', number: 9);

        // A principal (tutoria) não implica sessões; a coadjuvação, sim.
        $this->accompanyWith($this->specialist, ['tutoring', 'co_teaching'], student: $withSessions);
        $this->accompanyWith($this->specialist, ['tutoring', 'consultation'], student: $without);

        $flagged = array_column($this->props($this->specialist, '/acompanhamento')['deadlines']['withoutSupport'], 'identification');

        $this->assertSame(['Aluno Com Coadjuvação'], $flagged);
    }

    // ------------------------------------------------------------ reatribuir

    #[Test]
    public function a_reassignment_hands_over_every_responsibility(): void
    {
        $current = $this->accompanyWith($this->specialist, ['plan_coordination', 'direct_support', 'co_teaching']);

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$current->ulid}/reatribuir", [
            'professional_id' => $this->newcomer->id, 'starts_on' => '2026-10-15',
        ])->assertSessionHasNoErrors()->assertRedirect('/acompanhamento/organizacao');

        $new = $this->inTenant($this->school, fn (): Accompaniment => Accompaniment::query()->where('user_id', $this->newcomer->id)->sole());

        $this->assertSame(['direct_support', 'co_teaching', 'plan_coordination'], $new->responsibilityValues());
        $this->assertSame(AccompanimentResponsibility::DirectSupport, $new->responsibility);
        // O anterior fica como história, com a lista que tinha.
        $old = $this->reload($current);
        $this->assertNotNull($old->ended_at);
        $this->assertSame(['direct_support', 'co_teaching', 'plan_coordination'], $old->responsibilityValues());

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.reassigned')->sole();
        $this->assertSame(['direct_support', 'co_teaching', 'plan_coordination'], $event->properties['responsibilities']);
    }

    #[Test]
    public function a_reassignment_to_someone_who_already_accompanies_the_student_is_refused_whole(): void
    {
        $current = $this->accompanyWith($this->specialist, ['direct_support']);
        $theirs = $this->accompanyWith($this->tutor, ['tutoring']);

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$current->ulid}/reatribuir", [
            'professional_id' => $this->tutor->id, 'starts_on' => '2026-10-15',
        ])->assertSessionHasErrors('professional_id');

        $this->assertNull($this->reload($current)->ended_at);
        $this->assertSame(['tutoring'], $this->reload($theirs)->responsibilityValues());
        $this->assertSame(1, $this->inTenant($this->school, fn (): int => Accompaniment::query()->where('user_id', $this->tutor->id)->count()));
    }

    // ------------------------------------------------------------ acesso

    #[Test]
    public function the_reading_of_the_student_does_not_depend_on_the_responsibilities(): void
    {
        $accompaniment = $this->accompanyWith($this->specialist, ['consultation']);
        $url = "/acompanhamento/alunos/{$this->student->ulid}";

        $this->actAs($this->specialist, $this->school)->get($url)->assertOk();
        $this->actAs($this->tutor, $this->school)->get($url)->assertNotFound();

        // Mais responsabilidades não abrem nada a mais ninguém, nem fecham nada a quem acompanha.
        $this->inTenant($this->school, fn () => $accompaniment->syncResponsibilities(array_map(fn (AccompanimentResponsibility $case): string => $case->value, AccompanimentResponsibility::cases())));

        $this->actAs($this->specialist, $this->school)->get($url)->assertOk();
        $this->actAs($this->tutor, $this->school)->get($url)->assertNotFound();
        $this->assertSame(1, $this->inTenant($this->school, fn (): int => Accompaniment::query()->current()->forProfessional($this->specialist)->count()));
    }

    #[Test]
    public function the_action_reads_the_list_or_the_old_key_and_refuses_nothing_at_all(): void
    {
        $this->assertSame(['direct_support', 'tutoring'], CreateAccompaniment::responsibilitiesFrom(['responsibilities' => ['tutoring', 'direct_support', 'tutoring']]));
        $this->assertSame(['tutoring'], CreateAccompaniment::responsibilitiesFrom(['responsibility' => 'tutoring']));

        $this->expectException(ValidationException::class);
        CreateAccompaniment::responsibilitiesFrom([]);
    }
}

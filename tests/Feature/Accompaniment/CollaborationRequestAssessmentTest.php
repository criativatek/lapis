<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AcademicPeriod;
use App\Models\AuditEvent;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestStatus;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * A ARTICULAÇÃO DOS PEDIDOS COM A AVALIAÇÃO (E14; docs/domain-model.md §10.23): no aviso de
 * adaptações de um elemento de avaliação, a sugestão «Pedir colaboração» só para quem pode
 * pedir com a turma como contexto; o formulário que parte do elemento (tipo, finalidade e
 * prazo propostos, validados no servidor); a ligação ao elemento que só quem pede vê; e o
 * estado dos pedidos de quem vê, no aviso. Sem a área, o aviso fica exatamente como era.
 * SÓ DADOS FICTÍCIOS. O relógio fixa-se ANTES de criar dados.
 */
class CollaborationRequestAssessmentTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private const TITLE = 'ELEMENTO-FICTICIO-DE-AVALIACAO';

    private User $head;

    private User $teacher;

    private User $colleague;

    private User $observer;

    private User $specialist;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Student $other;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        // Antes de qualquer dado: «hoje» é 2026-10-15.
        $this->freezeToday();
        $this->withoutVite();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Titular Fictícia');
        $this->colleague = $this->plainUser('Coprofessor Fictício');
        $this->observer = $this->plainUser('Observador Fictício');
        $this->specialist = $this->plainUser('Professora de Educação Especial Fictícia');

        $this->school = $this->institution($this->head, [$this->teacher, $this->colleague, $this->observer, $this->specialist]);
        $this->class = $this->makeClass($this->school, '8.º B', [
            $this->teacher->id => 'owner', $this->colleague->id => 'co_teacher', $this->observer->id => 'observer',
        ]);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Adaptações', number: 7);
        $this->other = $this->enrolled($this->school, $this->class, 'Aluno Fictício Sem Adaptações', number: 8);
        $this->adaptationFor($this->school, $this->class, $this->student, $this->teacher);
        $this->instrument = $this->element($this->school, $this->class, '2026-10-20');
    }

    private function element(Organization $organization, SchoolClass $class, string $appliedOn, string $title = self::TITLE): Instrument
    {
        return $this->inTenant($organization, function () use ($organization, $class, $appliedOn, $title): Instrument {
            $period = AcademicPeriod::query()->where('academic_year_id', $class->academic_year_id)->first()
                ?? AcademicPeriod::factory()->recycle($organization)->create(['academic_year_id' => $class->academic_year_id]);

            return Instrument::factory()->recycle($organization)->create([
                'class_id' => $class->id,
                'academic_period_id' => $period->id,
                'title' => $title,
                'applied_on' => $appliedOn,
            ]);
        });
    }

    /**
     * O aviso de adaptações do elemento, tal como a página o recebe.
     *
     * @return array<string, mixed>|null
     */
    private function notice(User $viewer, ?Organization $organization = null, ?Instrument $instrument = null): ?array
    {
        $response = $this->actAs($viewer, $organization ?? $this->school)
            ->get(route('instruments.show', ($instrument ?? $this->instrument)->ulid, false))
            ->assertOk();

        return AssertableInertia::fromTestResponse($response)->toArray()['props']['assessmentAdaptations'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $viewer, string $uri, ?Organization $organization = null): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $organization ?? $this->school)->get($uri)->assertOk())->toArray()['props'];
    }

    private function formUri(?Instrument $instrument = null, ?SchoolClass $class = null): string
    {
        return "/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?turma=".($class ?? $this->class)->ulid.'&elemento='.($instrument ?? $this->instrument)->ulid;
    }

    private function fromElement(array $overrides = []): CollaborationRequest
    {
        return $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, $overrides + [
            'kind' => 'assessment_adaptations',
            'recipient_id' => $this->specialist->id,
            'instrument_ulid' => $this->instrument->ulid,
        ]));
    }

    // ------------------------------------------------------------ a sugestão no aviso

    #[Test]
    public function the_notice_offers_the_request_link_to_who_teaches_the_class(): void
    {
        foreach ([$this->teacher, $this->colleague] as $viewer) {
            $notice = $this->notice($viewer);

            $this->assertSame(1, $notice['count']);
            $this->assertSame(['number', 'name', 'adaptations', 'collaboration'], array_keys($notice['students'][0]));
            $this->assertSame(['Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)'], $notice['students'][0]['adaptations']);

            $href = (string) $notice['students'][0]['collaboration']['request_href'];
            $this->assertStringContainsString("/colaboracao/alunos/{$this->student->ulid}/pedidos/novo", $href);
            $this->assertStringContainsString('turma='.$this->class->ulid, $href);
            $this->assertStringContainsString('elemento='.$this->instrument->ulid, $href);
            $this->assertSame([], $notice['students'][0]['collaboration']['requests']);
        }

        // Também no formulário de edição do elemento.
        $edit = AssertableInertia::fromTestResponse($this->actAs($this->teacher, $this->school)->get(route('instruments.edit', $this->instrument->ulid, false))->assertOk())->toArray()['props'];
        $this->assertNotNull($edit['assessmentAdaptations']['students'][0]['collaboration']['request_href']);
    }

    #[Test]
    public function an_observer_sees_the_notice_as_it_always_was(): void
    {
        $notice = $this->notice($this->observer);

        $this->assertSame(1, $notice['count']);
        $this->assertSame(['number', 'name', 'adaptations'], array_keys($notice['students'][0]));
        $this->assertStringNotContainsString($this->student->ulid, (string) json_encode($notice));
    }

    #[Test]
    public function without_the_special_education_area_the_suggestion_from_a_class_stays(): void
    {
        // Desde a 0.242.0 os pedidos já não dependem da área «Educação Especial e Inclusão»:
        // o contexto «turma» basta.
        $this->grantAccompaniment($this->school, false);

        $collaboration = $this->notice($this->teacher)['students'][0]['collaboration'];
        $this->assertStringContainsString('/colaboracao/alunos/'.$this->student->ulid.'/pedidos/novo', (string) $collaboration['request_href']);

        $page = $this->props($this->teacher, $this->formUri());
        $this->assertSame(['class:'.$this->class->ulid], array_column($page['contexts'], 'value'));
        $this->assertSame([], $page['holders']);
        $this->assertFalse($page['area']['accompaniment']);
    }

    #[Test]
    public function without_the_collaboration_capability_the_notice_is_exactly_what_it_was_and_serves_no_new_identifier(): void
    {
        $request = $this->fromElement();
        $this->overrideModule($this->school, 'collaboration', false);

        $notice = $this->notice($this->teacher);

        $this->assertSame([[
            'number' => 7,
            'name' => 'Aluna Fictícia Adaptações',
            'adaptations' => ['Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)'],
        ]], $notice['students']);
        $json = (string) json_encode($notice);
        $this->assertStringNotContainsString($this->student->ulid, $json);
        $this->assertStringNotContainsString($request->ulid, $json);
        $this->assertStringNotContainsString('pedidos', $json);
    }

    #[Test]
    public function an_archived_class_offers_no_request_link(): void
    {
        $this->inTenant($this->school, fn () => $this->class->forceFill(['archived_at' => now()])->save());

        $notice = $this->notice($this->teacher);

        $this->assertNotNull($notice);
        $this->assertArrayNotHasKey('collaboration', $notice['students'][0]);

        // E o formulário recusa-se no servidor: a turma arquivada não é contexto.
        $this->actAs($this->teacher, $this->school)->get($this->formUri())->assertNotFound();
    }

    #[Test]
    public function the_notice_shows_only_the_viewers_own_requests_and_replaces_the_link_while_one_is_open(): void
    {
        $request = $this->fromElement();

        $mine = $this->notice($this->teacher)['students'][0]['collaboration'];
        $this->assertNull($mine['request_href']);
        $this->assertSame([[
            'href' => route('collaboration.requests.show', $request->ulid),
            'status_label' => CollaborationRequestStatus::Sent->label(),
            'phase' => 'request',
        ]], $mine['requests']);
        // Só a etiqueta e a ligação: nunca o texto do pedido.
        $this->assertStringNotContainsString('FINALIDADE', (string) json_encode($mine));

        // O colega não vê os pedidos de quem os fez; continua a poder pedir.
        $theirs = $this->notice($this->colleague)['students'][0]['collaboration'];
        $this->assertSame([], $theirs['requests']);
        $this->assertNotNull($theirs['request_href']);

        // Fechado o pedido, a ligação para pedir volta; o pedido continua listado, como encerrado.
        $this->act($this->teacher, $this->school, $request, 'withdraw')->assertRedirect();
        $after = $this->notice($this->teacher)['students'][0]['collaboration'];
        $this->assertNotNull($after['request_href']);
        $this->assertSame('closed', $after['requests'][0]['phase']);
    }

    // ------------------------------------------------------------ o formulário

    #[Test]
    public function the_form_is_prefilled_from_the_element_with_a_deterministic_purpose_and_the_element_date_as_due(): void
    {
        $page = $this->props($this->teacher, $this->formUri());

        $this->assertSame('class:'.$this->class->ulid, $page['defaults']['context']);
        $this->assertSame('assessment_adaptations', $page['defaults']['kind']);
        // Só o título e a data: as adaptações do aluno não vão pré-escritas no texto que outros leem.
        $this->assertSame(
            'Articulação para aplicar adaptações à avaliação no elemento «'.self::TITLE.'», previsto para 20/10/2026. ',
            $page['defaults']['purpose'],
        );
        $this->assertStringNotContainsString('Tempo suplementar', $page['defaults']['purpose']);
        $this->assertStringNotContainsString('art. 28.º', json_encode($page['defaults'], JSON_UNESCAPED_UNICODE) ?: '');
        // A origem continua à vista de quem pede, fora da finalidade; a medida não se repete.
        $this->assertNull($page['measure']);
        $this->assertSame('2026-10-20', $page['defaults']['due_on']);
        $this->assertSame($this->instrument->ulid, $page['defaults']['instrument_ulid']);
        $this->assertSame(['title' => self::TITLE, 'applied_on' => '2026-10-20'], $page['instrument']);
    }

    #[Test]
    public function an_element_already_applied_proposes_no_due_date(): void
    {
        $past = $this->element($this->school, $this->class, '2026-10-14', 'ELEMENTO-JA-APLICADO');

        $page = $this->props($this->teacher, $this->formUri($past));

        $this->assertSame($past->ulid, $page['defaults']['instrument_ulid']);
        $this->assertNull($page['defaults']['due_on']);
    }

    #[Test]
    public function an_element_of_another_class_or_a_cancelled_one_is_ignored_by_the_form_and_refused_on_submit(): void
    {
        $elsewhere = $this->makeClass($this->school, '9.º C', [$this->teacher->id => 'owner']);
        $foreign = $this->element($this->school, $elsewhere, '2026-10-20', 'ELEMENTO-DE-OUTRA-TURMA');
        $cancelled = $this->element($this->school, $this->class, '2026-10-20', 'ELEMENTO-ANULADO');
        $this->inTenant($this->school, fn () => $cancelled->forceFill(['status' => InstrumentStatus::Cancelled])->save());

        foreach ([$foreign, $cancelled] as $element) {
            $page = $this->props($this->teacher, $this->formUri($element));
            $this->assertNull($page['defaults']['instrument_ulid']);
            $this->assertNull($page['defaults']['kind']);
            $this->assertSame('', $page['defaults']['purpose']);
            $this->assertNull($page['instrument']);

            $this->actAs($this->teacher, $this->school)
                ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->specialist->id, 'instrument_ulid' => $element->ulid]))
                ->assertSessionHasErrors('instrument_ulid');
        }

        // Um elemento que não existe responde da mesma maneira.
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->specialist->id, 'instrument_ulid' => '01JZZZZZZZZZZZZZZZZZZZZZZZ']))
            ->assertSessionHasErrors('instrument_ulid');

        $this->assertSame(0, $this->inTenant($this->school, fn () => CollaborationRequest::query()->count()));
    }

    #[Test]
    public function an_observer_cannot_open_the_form_from_the_element(): void
    {
        $this->actAs($this->observer, $this->school)->get($this->formUri())->assertNotFound();
        $this->actAs($this->observer, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->specialist->id, 'instrument_ulid' => $this->instrument->ulid]))
            ->assertNotFound();
    }

    // ------------------------------------------------------------ o pedido ligado ao elemento

    #[Test]
    public function the_link_to_the_element_is_stored_audited_without_text_and_read_only_by_the_requester(): void
    {
        $request = $this->fromElement();

        $this->assertSame($this->instrument->id, $request->instrument_id);

        $audit = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'collaboration_request.created')->sole());
        $this->assertTrue($audit->properties['from_instrument']);
        $this->assertSame($this->instrument->id, $audit->properties['instrument_id']);
        $this->assertStringNotContainsString(self::TITLE, (string) json_encode([$audit->summary, $audit->properties]));

        $mine = $this->props($this->teacher, "/colaboracao/pedidos/{$request->ulid}")['request'];
        $this->assertSame(self::TITLE.' · 20/10/2026', $mine['instrument']['label']);
        $this->assertSame(route('instruments.show', $this->instrument->ulid), $mine['instrument']['href']);

        // Quem recebe lê só o que quem pede escreveu: nem o título nem a ligação ao elemento.
        $response = $this->actAs($this->specialist, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertOk();
        $this->assertNull(AssertableInertia::fromTestResponse($response)->toArray()['props']['request']['instrument']);
        $this->assertStringNotContainsString(self::TITLE, $this->propsJson($response));
        $this->assertStringNotContainsString($this->instrument->ulid, $this->propsJson($response));
    }

    #[Test]
    public function the_requester_keeps_the_label_but_loses_the_link_when_they_can_no_longer_open_the_element(): void
    {
        $request = $this->fromElement();
        $this->inTenant($this->school, fn () => $this->class->teachers()->detach($this->teacher->id));

        $mine = $this->props($this->teacher, "/colaboracao/pedidos/{$request->ulid}")['request'];

        $this->assertSame(self::TITLE.' · 20/10/2026', $mine['instrument']['label']);
        $this->assertNull($mine['instrument']['href']);
    }

    #[Test]
    public function deleting_the_element_is_never_blocked_by_a_request_and_the_request_stays(): void
    {
        $request = $this->fromElement();

        $this->actAs($this->teacher, $this->school)->delete(route('instruments.destroy', $this->instrument->ulid, false))->assertRedirect();

        // Eliminar um elemento é reversível (fica no lixo): o pedido fica como estava e deixa
        // de mostrar o elemento.
        $this->assertNull($this->inTenant($this->school, fn () => Instrument::query()->whereKey($this->instrument->id)->first()));
        $this->assertSame(CollaborationRequestStatus::Sent, $this->fresh($this->school, $request)->status);
        $this->assertNull($this->props($this->teacher, "/colaboracao/pedidos/{$request->ulid}")['request']['instrument']);

        // Uma eliminação definitiva também não é travada pela chave: a ligação fica vazia.
        $this->inTenant($this->school, fn () => Instrument::withTrashed()->whereKey($this->instrument->id)->firstOrFail()->forceDelete());
        $kept = $this->fresh($this->school, $request);
        $this->assertNull($kept->instrument_id);
        $this->assertSame(CollaborationRequestStatus::Sent, $kept->status);
    }

    #[Test]
    public function the_adaptation_never_depends_on_the_answer_to_a_request(): void
    {
        $request = $this->fromElement();
        $this->act($this->specialist, $this->school, $request, 'unavailable', ['note' => 'Motivo fictício.'])->assertRedirect();

        // Indisponível, retirado ou sem pedido nenhum: a adaptação continua no aviso, igual.
        $notice = $this->notice($this->teacher);
        $this->assertSame(1, $notice['count']);
        $this->assertSame(['Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)'], $notice['students'][0]['adaptations']);
    }

    // ------------------------------------------------------------ a migração

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_27_000200_link_collaboration_requests_to_instruments.php');
    }

    /**
     * A reversão recusa-se ANTES de qualquer DDL (a reversão sem dados e a idempotência estão
     * em AccompanimentMigrationTest, que não cria dados: em MySQL um DDL confirma a transação
     * do teste).
     */
    #[Test]
    public function the_reversal_refuses_with_a_linked_request_or_an_event_of_the_new_types(): void
    {
        $linked = $this->fromElement();

        try {
            $this->migration()->down();
            $this->fail('A reversão devia recusar-se com um pedido ligado a um elemento.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        // Sem a ligação, mas com um evento de prazo: a lista antiga de tipos não o aceitaria.
        DB::table('collaboration_requests')->where('id', $linked->id)->update(['instrument_id' => null]);
        $this->act($this->teacher, $this->school, $linked, 'change_due', ['due_on' => '2026-10-25'])->assertRedirect();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não é reversível com dados');

        $this->migration()->down();
    }

    #[Test]
    public function in_a_personal_account_the_same_path_prepares_an_external_request(): void
    {
        [$owner, $personal] = $this->personalAccount('Professora Pessoal Fictícia');
        $class = $this->makeClass($personal, '7.º A', [$owner->id => 'owner']);
        $student = $this->enrolled($personal, $class, 'Aluno Pessoal Fictício', number: 3);
        $this->adaptationFor($personal, $class, $student, $owner);
        $element = $this->element($personal, $class, '2026-10-22', 'ELEMENTO-PESSOAL-FICTICIO');

        $href = (string) $this->notice($owner, $personal, $element)['students'][0]['collaboration']['request_href'];
        $this->assertStringContainsString('elemento='.$element->ulid, $href);

        $request = $this->sendRequest($owner, $personal, $student, $this->requestPayload($class, [
            'kind' => 'assessment_adaptations', 'recipient_type' => 'external', 'external_recipient' => 'PARA-QUEM-FICTICIO',
            'instrument_ulid' => $element->ulid, 'due_on' => '2026-10-22',
        ]));

        $this->assertSame(CollaborationRequestStatus::Prepared, $request->status);
        $this->assertSame($element->id, $request->instrument_id);
        $this->assertSame('request', $this->notice($owner, $personal, $element)['students'][0]['collaboration']['requests'][0]['phase']);
    }
}

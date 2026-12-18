<?php

namespace Tests\Feature\Accompaniment;

use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestKind;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * OS TIPOS DE PEDIDO (0.303.0): seis categorias atuais; os cinco tipos anteriores ficam como
 * históricos (lêem-se com a designação original, não se aceitam num pedido novo); «Outros» exige
 * a especificação, que se guarda cifrada e só aparece nos ecrãs de quem lê o pedido.
 * SÓ DADOS FICTÍCIOS.
 */
class CollaborationRequestKindsTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private const CURRENT = ['observation_monitoring', 'reflection_advice', 'direct_intervention', 'assessment_adaptations', 'communication_documentation', 'other'];

    private const HISTORICAL = ['observation', 'consultation', 'support', 'collaboration', 'needs_appraisal'];

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->withoutVite();

        [$this->owner, $this->personal] = $this->personalAccount('Professora Pessoal Fictícia');
        $this->class = $this->makeClass($this->personal, '6.º D', [$this->owner->id => 'owner']);
        $this->student = $this->enrolled($this->personal, $this->class, 'Aluno Turma Fictício', number: 4);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $this->requestPayload($this->class, ['recipient_type' => 'external', 'external_recipient' => 'PARA-QUEM-FICTICIO'] + $overrides);
    }

    private function submit(array $payload): TestResponse
    {
        return $this->actAs($this->owner, $this->personal)->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $payload);
    }

    #[Test]
    public function the_form_offers_only_the_six_current_categories_in_order_with_their_notes(): void
    {
        $this->assertSame(self::CURRENT, array_column(CollaborationRequestKind::options(), 'value'));
        $this->assertSame(['Observação e monitorização', 'Reflexão e aconselhamento', 'Intervenção direta', 'Adaptações à avaliação', 'Comunicação e documentação', 'Outros'], array_column(CollaborationRequestKind::options(), 'label'));

        foreach (CollaborationRequestKind::options() as $option) {
            $this->assertNotEmpty($option['note']);
        }

        $props = AssertableInertia::fromTestResponse(
            $this->actAs($this->owner, $this->personal)->get("/colaboracao/alunos/{$this->student->ulid}/pedidos/novo")->assertOk(),
        )->toArray()['props'];
        $this->assertSame(self::CURRENT, array_column($props['kinds'], 'value'));
    }

    #[Test]
    public function every_current_category_creates_a_request(): void
    {
        foreach (self::CURRENT as $kind) {
            $extra = $kind === 'other' ? ['kind_other' => 'Transição de ciclo'] : [];
            $this->submit($this->payload(['kind' => $kind] + $extra))->assertSessionHasNoErrors()->assertRedirect();
        }

        $this->assertSame(self::CURRENT, $this->inTenant($this->personal, fn () => CollaborationRequest::query()->orderBy('id')->get()->map(fn (CollaborationRequest $request): string => $request->kind->value)->all()));
    }

    #[Test]
    public function a_historical_kind_is_refused_in_a_new_request(): void
    {
        foreach (self::HISTORICAL as $kind) {
            $this->submit($this->payload(['kind' => $kind]))->assertSessionHasErrors('kind');
        }

        $this->assertSame(0, $this->inTenant($this->personal, fn () => CollaborationRequest::query()->count()));
    }

    #[Test]
    public function other_requires_a_short_specification_stored_encrypted_and_cleared_for_other_kinds(): void
    {
        $this->submit($this->payload(['kind' => 'other']))->assertSessionHasErrors(['kind_other' => 'Especifique o tipo de pedido.']);
        $this->submit($this->payload(['kind' => 'other', 'kind_other' => str_repeat('x', 121)]))->assertSessionHasErrors('kind_other');

        $this->submit($this->payload(['kind' => 'other', 'kind_other' => '  Transição de ciclo  ']))->assertSessionHasNoErrors();
        $request = $this->inTenant($this->personal, fn () => CollaborationRequest::query()->latest('id')->firstOrFail());

        $this->assertSame('Transição de ciclo', $request->kind_other);
        $this->assertStringNotContainsString('Transição', (string) DB::table('collaboration_requests')->where('id', $request->id)->value('kind_other'));
        $this->assertSame('Outros', $request->kindLabel());
        $this->assertSame('Outros — Transição de ciclo', $request->kindFullLabel());

        // A especificação de outro tipo não se guarda.
        $this->submit($this->payload(['kind' => 'reflection_advice', 'kind_other' => 'Ignorada']))->assertSessionHasNoErrors();
        $other = $this->inTenant($this->personal, fn () => CollaborationRequest::query()->latest('id')->firstOrFail());
        $this->assertNull($other->kind_other);
    }

    #[Test]
    public function the_full_label_shows_only_on_the_request_screens_and_never_in_the_audit(): void
    {
        $this->submit($this->payload(['kind' => 'other', 'kind_other' => 'Transição de ciclo']))->assertSessionHasNoErrors();
        $request = $this->inTenant($this->personal, fn () => CollaborationRequest::query()->latest('id')->firstOrFail());

        $page = AssertableInertia::fromTestResponse($this->actAs($this->owner, $this->personal)->get("/colaboracao/pedidos/{$request->ulid}")->assertOk())->toArray()['props'];
        $this->assertSame('Outros — Transição de ciclo', $page['request']['kind_label']);

        $list = AssertableInertia::fromTestResponse($this->actAs($this->owner, $this->personal)->get('/colaboracao/pedidos')->assertOk())->toArray()['props'];
        $this->assertStringContainsString('Outros — Transição de ciclo', (string) json_encode($list, JSON_UNESCAPED_UNICODE));

        foreach (['audit_events', 'collaboration_request_events'] as $table) {
            $this->assertStringNotContainsString('Transição', (string) json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE), $table);
        }
    }

    #[Test]
    public function a_historical_request_still_reads_with_its_original_designation(): void
    {
        $this->submit($this->payload(['kind' => 'reflection_advice']))->assertSessionHasNoErrors();
        $request = $this->inTenant($this->personal, fn () => CollaborationRequest::query()->latest('id')->firstOrFail());
        DB::table('collaboration_requests')->where('id', $request->id)->update(['kind' => 'consultation']);

        $page = AssertableInertia::fromTestResponse($this->actAs($this->owner, $this->personal)->get("/colaboracao/pedidos/{$request->ulid}")->assertOk())->toArray()['props'];
        $this->assertSame('consultation', $page['request']['kind']);
        $this->assertSame('Consultoria', $page['request']['kind_label']);

        foreach (['observation' => 'Observação', 'support' => 'Apoio', 'collaboration' => 'Colaboração', 'needs_appraisal' => 'Apreciação de necessidades pedagógicas'] as $value => $label) {
            $this->assertSame($label, CollaborationRequestKind::from($value)->label());
            $this->assertNull(CollaborationRequestKind::from($value)->note());
            $this->assertFalse(CollaborationRequestKind::from($value)->isCurrent());
        }
    }
}

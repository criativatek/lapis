<?php

namespace Tests\Feature\Assessment;

use App\Models\Domain;
use App\Models\Instrument;
use App\Models\User;
use App\Services\Assessment\CompleteCorrection;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\ReassociateClassDomains;
use App\Support\Assessment\InstrumentValidationException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SetsUpTwoUnitClassWithDomains;
use Tests\TestCase;

/**
 * Um elemento com questões de um domínio entretanto retirado do perfil continua
 * a poder ser guardado como está (domain-model 9.6); o que nunca passa é uma
 * associação NOVA, ou alterada, a esse domínio.
 */
class RemovedDomainElementEditTest extends TestCase
{
    use RefreshDatabase, SetsUpTwoUnitClassWithDomains;

    private Instrument $element;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoUnitClass();
        $this->migrateTo($this->versionWithoutBeta());
        $this->element = $this->inTenant(fn (): Instrument => Instrument::whereKey($this->elements['P1']->id)->with('items.domainAllocations')->firstOrFail());
    }

    /**
     * O pedido como o formulário o escreve: a repartição de Q4 volta a partir
     * dos pontos com duas casas (33,3333 % de 30 = 10,00 pts = 33,333… %).
     *
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'submission_intent' => 'save',
            'title' => 'Título novo',
            'academic_period_id' => $this->element->academic_period_id,
            'instrument_type_id' => $this->element->instrument_type_id,
            'applied_on' => $this->element->applied_on->toDateString(),
            'purpose' => 'summative',
            'counts_toward_classification' => true,
            'total_points' => 100,
            'allow_bonus' => false,
            'items' => $this->element->items->sortBy('sequence')->values()->map(fn ($item) => [
                'ulid' => $item->ulid,
                'code' => $item->code,
                'label' => $item->label,
                'points_possible' => (float) $item->points_possible,
                'domains' => $item->domainAllocations->map(fn ($allocation) => [
                    'domain_id' => (int) $allocation->domain_id,
                    'allocation_percent' => round((float) $item->points_possible * (float) $allocation->allocation_percent / 100, 2) / (float) $item->points_possible * 100,
                ])->values()->all(),
            ])->all(),
        ];
    }

    private function title(): string
    {
        return (string) DB::table('instruments')->where('id', $this->element->id)->value('title');
    }

    /** @param array<string, mixed> $payload */
    private function assertRefused(array $payload, string $errorKey): void
    {
        $this->actingAs($this->teacher)
            ->put("/instruments/{$this->element->ulid}", $payload)
            ->assertSessionHasErrors($errorKey);

        $this->assertSame('P1', $this->title());
    }

    #[Test]
    public function only_the_title_can_be_changed_and_the_allocations_stay(): void
    {
        $allocations = fn (): array => DB::table('item_domain_allocations')
            ->whereIn('instrument_item_id', $this->element->items->pluck('id'))
            ->orderBy('instrument_item_id')->orderBy('domain_id')
            ->get(['instrument_item_id', 'domain_id'])->map(fn ($row): array => (array) $row)->all();
        $before = $allocations();

        $this->actingAs($this->teacher)
            ->put("/instruments/{$this->element->ulid}", $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertSame('Título novo', $this->title());
        $this->assertSame($before, $allocations());
    }

    #[Test]
    public function a_new_question_cannot_use_the_removed_domain(): void
    {
        $payload = $this->payload();
        $payload['total_points'] = 110;
        $payload['items'][] = ['code' => 'Q5', 'points_possible' => 10, 'domains' => [['domain_id' => $this->domainIds()['Beta'], 'allocation_percent' => 100]]];

        $this->assertRefused($payload, 'items.4.domains.0.domain_id');
    }

    #[Test]
    public function a_question_that_did_not_have_the_removed_domain_cannot_gain_it(): void
    {
        $payload = $this->payload();
        $payload['items'][0]['domains'] = [['domain_id' => $this->domainIds()['Beta'], 'allocation_percent' => 100]];

        $this->assertRefused($payload, 'items.0.domains.0.domain_id');
    }

    #[Test]
    public function the_share_of_the_removed_domain_cannot_be_changed(): void
    {
        $domains = $this->domainIds();
        $payload = $this->payload();
        $payload['items'][3]['domains'] = [
            ['domain_id' => $domains['Alfa'], 'allocation_percent' => 20],
            ['domain_id' => $domains['Beta'], 'allocation_percent' => 80],
        ];

        $this->assertRefused($payload, 'items.3.domains.1.domain_id');
    }

    #[Test]
    public function the_same_question_sent_twice_does_not_get_the_exception_twice(): void
    {
        $payload = $this->payload();
        $payload['total_points'] = 120;
        $payload['items'][] = [...$payload['items'][1], 'code' => 'Q5'];

        $this->assertRefused($payload, 'items.4.domains.0.domain_id');
        $this->assertRefused($payload, 'items.4.ulid');
        $this->assertSame('A questão n.º 5 está repetida.', session('errors')->first('items.4.ulid'));
    }

    #[Test]
    public function several_new_questions_without_ulid_are_accepted(): void
    {
        $domains = $this->domainIds();
        $payload = $this->payload();
        $payload['total_points'] = 120;
        $new = ['points_possible' => 10, 'domains' => [['domain_id' => $domains['Alfa'], 'allocation_percent' => 100]]];
        $payload['items'][] = ['code' => 'Q5', ...$new];
        $payload['items'][] = ['ulid' => null, 'code' => 'Q6', ...$new];

        $this->actingAs($this->teacher)
            ->put("/instruments/{$this->element->ulid}", $payload)
            ->assertSessionDoesntHaveErrors();
    }

    #[Test]
    public function another_organisations_domain_is_still_refused(): void
    {
        $foreign = DB::table('domains')->where('id', $this->domainIds()['Beta'])->first();
        $other = User::factory()->create()->personalOrganization();
        $foreignId = app(CurrentOrganization::class)->runFor($other, fn () => Domain::create([
            'subject_id' => null, 'code' => 'ALHEIO', 'name' => 'Alheio', 'sequence' => $foreign->sequence,
        ])->id);

        $payload = $this->payload();
        $payload['items'][0]['domains'] = [['domain_id' => $foreignId, 'allocation_percent' => 100]];

        $this->assertRefused($payload, 'items.0.domains.0.domain_id');
    }

    #[Test]
    public function the_edit_page_marks_the_removed_domain(): void
    {
        $this->actingAs($this->teacher)
            ->get("/instruments/{$this->element->ulid}/edit")
            ->assertInertia(fn (Assert $page) => $page
                ->where('domains', fn ($domains): bool => collect($domains)
                    ->where('removed', true)->pluck('id')->all() === [$this->domainIds()['Beta']]));
    }

    #[Test]
    public function changing_the_removed_share_is_explained_by_name(): void
    {
        $domains = $this->domainIds();
        $payload = $this->payload();
        $payload['items'][3]['domains'] = [
            ['domain_id' => $domains['Alfa'], 'allocation_percent' => 50],
            ['domain_id' => $domains['Beta'], 'allocation_percent' => 50],
        ];

        $this->actingAs($this->teacher)
            ->put("/instruments/{$this->element->ulid}", $payload)
            ->assertSessionHasErrors(['items.3.domains.1.domain_id' => '«Beta» saiu do perfil: a parte desta questão nesse domínio não pode mudar. Desfaça a alteração nas outras linhas ou passe a questão para outro domínio.']);
    }

    #[Test]
    public function a_completed_element_accepts_a_new_title_and_refuses_a_new_cotation(): void
    {
        $this->inTenant(fn () => app(CompleteCorrection::class)->complete(Instrument::whereKey($this->element->id)->firstOrFail(), $this->teacher));

        $this->actingAs($this->teacher)
            ->put("/instruments/{$this->element->ulid}", $this->payload())
            ->assertSessionHasNoErrors();
        $this->assertSame('Título novo', $this->title());

        $payload = $this->payload();
        $payload['title'] = 'Outro';
        $payload['items'][1]['points_possible'] = 40;
        $payload['total_points'] = 120;

        $this->actingAs($this->teacher)
            ->put("/instruments/{$this->element->ulid}", $payload)
            ->assertSessionHasErrors('items');

        $this->assertSame('Título novo', $this->title());
        $this->assertSame(20.0, (float) DB::table('instrument_items')->where('id', $this->element->items->sortBy('sequence')->values()[1]->id)->value('points_possible'));
    }

    /** O pedido foi validado antes; a reassociação entrou antes da escrita. */
    #[Test]
    public function the_builder_refuses_a_payload_made_stale_by_a_reassociation(): void
    {
        $items = $this->payload()['items'];
        $domains = $this->domainIds();
        $this->inTenant(fn () => app(ReassociateClassDomains::class)->apply($this->freshClass(), [$domains['Beta'] => $domains['Gama']], 'Teste.', $this->teacher));

        try {
            $this->inTenant(fn () => app(InstrumentBuilder::class)->update(
                Instrument::whereKey($this->element->id)->firstOrFail(),
                ['title' => 'Título novo'],
                $items,
            ));
            $this->fail('A associação ao domínio retirado devia ter sido recusada.');
        } catch (InstrumentValidationException $exception) {
            $this->assertStringContainsString('perfil', $exception->getMessage());
        }

        $this->assertSame('P1', $this->title());
        $this->assertSame(0, DB::table('item_domain_allocations')
            ->whereIn('instrument_item_id', $this->element->items->pluck('id'))
            ->where('domain_id', $domains['Beta'])->count());
    }
}

<?php

namespace Tests\Feature\Ai;

use App\Models\AiUsageEvent;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Ai\AiModelCatalog;
use App\Services\Ai\AiModelList;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUsageSummary;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\AnthropicProvider;
use App\Support\Entitlements\Entitlements;
use App\Support\Legal\AiProviderListing;
use App\Support\Legal\LegalDocuments;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * NENHUM FORNECEDOR ANTES DA DATA DA LISTA DE SUBCONTRATANTES QUE O IDENTIFICA.
 *
 * Um fornecedor aprovado só recebe pedidos a partir da data em que a versão da
 * lista que o identifica entra em vigor. Antes dela, ou sem data, o motor fica
 * indisponível com o motivo `provider_not_listed`, o Backoffice recusa ativá-lo
 * e nada é enviado. A regra é comparada com a própria lista publicada, data a
 * data, para que as duas não se possam afastar.
 *
 * Nada sai do processo: os pedidos HTTP são recusados e a credencial é inventada.
 */
class AiProviderListingTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-31 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::TODAY, 'Europe/Lisbon'));
        Http::preventStrayRequests();
        Http::fake();

        config([
            'lapis.ai.driver' => 'anthropic',
            'lapis.ai.key' => 'CHAVE-FICTICIA-PARA-TESTES-0000',
            'lapis.ai.model' => 'claude-sonnet-5-5',
            'lapis.ai.approved_providers' => ['anthropic'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: bool, 3: bool}>
     *                                                                        primeira versão (Google), segunda versão (Anthropic), Anthropic listada, Google listada
     */
    public static function dates(): array
    {
        return [
            'nenhuma data' => [null, null, false, false],
            'só a primeira versão' => ['2026-12-07', null, false, true],
            'segunda versão futura' => ['2026-12-07', '2027-01-10', false, true],
            'as duas em vigor' => ['2026-12-07', '2026-12-24', true, true],
            'segunda sem a primeira' => [null, '2026-12-24', false, false],
            'datas inválidas' => ['2026-13-07', '24/12/2026', false, false],
        ];
    }

    #[Test]
    #[DataProvider('dates')]
    public function the_rule_follows_the_dates_in_force(?string $first, ?string $second, bool $anthropic, bool $google): void
    {
        $this->setDates($first, $second);

        $this->assertSame($anthropic, AiProviderListing::listsInForce('anthropic'));
        $this->assertSame($google, AiProviderListing::listsInForce('gemini'));
        $this->assertFalse(AiProviderListing::listsInForce('chat-completions'));
        $this->assertFalse(AiProviderListing::listsInForce(null));
    }

    #[Test]
    #[DataProvider('dates')]
    public function the_rule_says_what_the_published_list_says(?string $first, ?string $second, bool $anthropic, bool $google): void
    {
        $this->setDates($first, $second);

        $active = $this->activeAiEntries();

        $this->assertSame(str_contains($active, 'Anthropic, através da API Claude'), AiProviderListing::listsInForce('anthropic'));
        $this->assertSame(str_contains($active, 'Google, através do serviço Gemini API —'), AiProviderListing::listsInForce('gemini'));
    }

    #[Test]
    #[DataProvider('dates')]
    public function the_rule_says_what_the_published_list_says_with_the_higher_education_version_in_force(?string $first, ?string $second, bool $anthropic, bool $google): void
    {
        // A versão do ensino superior retira a Google e deixa só a Anthropic,
        // quando há textos para ela (sem eles, a data não produz efeito).
        $this->setDates($first, $second);
        config(['lapis.legal.higher_education_effective_from' => '2026-12-20']);

        $active = $this->activeAiEntries();

        $this->assertSame(str_contains($active, 'Anthropic, através da API Claude'), AiProviderListing::listsInForce('anthropic'));
        $this->assertSame(str_contains($active, 'Google, através do serviço Gemini API —'), AiProviderListing::listsInForce('gemini'));
    }

    #[Test]
    public function an_announced_list_is_not_yet_a_list_in_force(): void
    {
        // A versão da Anthropic anunciada para daqui a 5 dias: a faixa e a
        // pré-visualização já existem, mas a lista em vigor ainda não a tem.
        $this->setDates('2026-12-07', '2027-01-05');

        $this->assertStringContainsString('Anthropic, através da API Claude', $this->aiEntries(LegalDocuments::subprocessors(upcoming: true)));
        $this->assertFalse(AiProviderListing::listsInForce('anthropic'));
        $this->assertSame('provider_not_listed', app(AiTextProviders::class)->unavailableReason());
    }

    #[Test]
    public function an_approved_vendor_outside_the_list_has_no_engine_and_nothing_is_sent(): void
    {
        $this->setDates('2026-12-07', null);
        $providers = app(AiTextProviders::class);

        $this->assertTrue($providers->isApproved('anthropic'));
        $this->assertFalse($providers->isListed('anthropic'));
        $this->assertSame('provider_not_listed', $providers->unavailableReason());
        $this->assertSame('provider_not_listed', $providers->administrationUnavailableReason());
        $this->assertFalse($providers->isConfigured());

        try {
            $providers->make();
            $this->fail('An engine was built for a vendor outside the list.');
        } catch (AiUnavailable) {
            // esperado
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_same_vendor_is_served_from_the_date_of_the_list(): void
    {
        $this->setDates('2026-12-07', '2027-01-02');
        $this->assertSame('provider_not_listed', app(AiTextProviders::class)->unavailableReason());

        Carbon::setTestNow(Carbon::parse('2027-01-02 00:00:01', 'Europe/Lisbon'));

        $this->assertTrue(AiProviderListing::listsInForce('anthropic'));
        $this->assertNull(app(AiTextProviders::class)->unavailableReason());
    }

    #[Test]
    public function the_simulated_engine_is_not_a_vendor(): void
    {
        $this->setDates(null, null);
        config(['lapis.ai.driver' => 'fake']);

        $this->assertTrue(app(AiTextProviders::class)->isListed('fake'));
        $this->assertNull(app(AiTextProviders::class)->unavailableReason());
    }

    #[Test]
    public function the_backoffice_refuses_to_switch_on_a_vendor_outside_the_list_and_asks_it_nothing(): void
    {
        $this->setDates('2026-12-07', null);
        $catalogue = \Mockery::mock(AiModelCatalog::class)->makePartial();
        $catalogue->shouldNotReceive('for');
        $this->app->instance(AiModelCatalog::class, $catalogue);

        $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => true,
            'ai_provider' => 'anthropic',
            'ai_model' => 'claude-sonnet-5-5',
        ])->assertSessionHasErrors('ai_provider');

        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);
        Http::assertNothingSent();
    }

    #[Test]
    public function switching_off_is_accepted_whatever_the_list_says(): void
    {
        $this->setDates(null, null);
        PlatformSetting::current()->forceFill(['ai_enabled' => true, 'ai_provider' => 'anthropic', 'ai_model' => 'claude-sonnet-5-5'])->save();

        $this->actingAs($this->admin())->put('/admin/ai', ['ai_enabled' => false])->assertSessionHasNoErrors();

        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);
        Http::assertNothingSent();
    }

    #[Test]
    public function the_backoffice_still_switches_on_a_listed_vendor(): void
    {
        $this->setDates('2026-12-07', '2026-12-24');
        $catalogue = \Mockery::mock(AiModelCatalog::class)->makePartial();
        $catalogue->shouldReceive('for')->once()->with('anthropic', true)->andReturn(new AiModelList('anthropic', AiModelList::OK, [[
            'id' => 'claude-sonnet-5-5', 'name' => 'claude-sonnet-5-5', 'family' => 'text', 'version' => '1',
            'created_at' => null, 'eligible' => true, 'latest' => true, 'recommended' => true,
        ]]));
        $this->app->instance(AiModelCatalog::class, $catalogue);

        $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => true,
            'ai_provider' => 'anthropic',
            'ai_model' => 'claude-sonnet-5-5',
        ])->assertSessionHasNoErrors();

        $this->assertTrue((bool) PlatformSetting::current()->ai_enabled);
    }

    // ------------------------------------------------------------- a porta

    #[Test]
    public function a_request_through_the_gateway_before_the_date_sends_nothing_and_records_why(): void
    {
        $this->setDates('2026-12-07', null);
        $this->forbidBuildingTheAnthropicAdapter();
        $exempt = $this->exemptAccount();

        try {
            $this->askAs($exempt);
            $this->fail('A request left before the date of the list.');
        } catch (AiUnavailable $exception) {
            $this->assertSame('provider_not_listed', $exception->reason());
        }

        $this->assertTrue(AiUsageEvent::query()->where('status', 'blocked')->where('error_category', 'provider_not_listed')->exists());
        $this->assertFalse(AiUsageEvent::query()->where('error_category', 'provider_unavailable')->exists());
        Http::assertNothingSent();
    }

    #[Test]
    public function a_regular_account_is_refused_the_same_way(): void
    {
        $this->setDates(null, null);
        $this->forbidBuildingTheAnthropicAdapter();
        $teacher = User::factory()->create();
        $this->seed(EntitlementsSeeder::class);
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $teacher->personalOrganization()->getKey(),
            'module_id' => Module::where('key', 'help_assistant')->firstOrFail()->getKey(),
            'enabled' => true,
        ]);
        app(Entitlements::class)->flush();

        try {
            $this->askAs($teacher);
            $this->fail('A request left before the date of the list.');
        } catch (AiUnavailable $exception) {
            $this->assertSame('provider_not_listed', $exception->reason());
        }

        $this->assertTrue(AiUsageEvent::query()->where('user_id', $teacher->getKey())->where('error_category', 'provider_not_listed')->exists());
        Http::assertNothingSent();
    }

    #[Test]
    public function the_administration_test_before_the_date_is_not_blamed_on_the_credential(): void
    {
        $this->setDates('2026-12-07', null);
        $this->forbidBuildingTheAnthropicAdapter();
        $exempt = $this->exemptAccount();

        try {
            app(AiGateway::class)->testAdministrationCredential($this->platformAsk(), $exempt);
            $this->fail('The administration test left before the date of the list.');
        } catch (AiUnavailable $exception) {
            $this->assertSame('provider_not_listed', $exception->reason());
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function trying_a_candidate_vendor_before_its_date_sends_nothing(): void
    {
        $this->setDates(null, null);
        config(['lapis.ai.driver' => 'fake']);
        $this->forbidBuildingTheAnthropicAdapter();

        try {
            app(AiGateway::class)->askCandidate($this->platformAsk(), [
                'lapis.ai.driver' => 'anthropic',
                'lapis.ai.model' => 'claude-sonnet-5-5',
            ]);
            $this->fail('A candidate vendor was asked before the date of its list.');
        } catch (AiUnavailable $exception) {
            $this->assertSame('provider_not_listed', $exception->reason());
        }

        $this->assertSame('fake', config('lapis.ai.driver'), 'The candidate configuration must not stay in force.');
        Http::assertNothingSent();
    }

    #[Test]
    public function the_model_catalogue_of_a_vendor_outside_the_list_is_not_asked(): void
    {
        $this->setDates('2026-12-07', null);

        $list = app(AiModelCatalog::class)->enabling(fn () => app(AiModelCatalog::class)->for('anthropic', refresh: true));

        $this->assertSame(AiModelList::UNSUPPORTED, $list->status);
        Http::assertNothingSent();
    }

    #[Test]
    public function with_the_ai_already_on_the_other_settings_can_still_be_saved(): void
    {
        $this->setDates(null, null);
        PlatformSetting::current()->forceFill(['ai_enabled' => true, 'ai_provider' => 'anthropic', 'ai_model' => 'claude-sonnet-5-5'])->save();

        $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => true,
            'ai_provider' => 'anthropic',
            'ai_model' => 'claude-sonnet-5-5',
            'ai_timeout_seconds' => 25,
        ])->assertSessionHasNoErrors();

        $this->assertSame(25, PlatformSetting::current()->ai_timeout_seconds);
        $this->assertSame('provider_not_listed', app(AiTextProviders::class)->unavailableReason());
        Http::assertNothingSent();
    }

    #[Test]
    public function the_usage_screens_say_the_refusal_in_words(): void
    {
        $this->assertSame('Fornecedor ainda fora da lista de subcontratantes', AiUsageSummary::blockedLabel('provider_not_listed'));
    }

    // ----------------------------------------------------------------- helpers

    private function forbidBuildingTheAnthropicAdapter(): void
    {
        $this->app->bind(AnthropicProvider::class, function (): never {
            $this->fail('The Anthropic adapter was built for a vendor outside the list.');
        });
    }

    private function exemptAccount(): User
    {
        $user = User::factory()->create();
        config([
            'lapis.ai.budget.exempt_user_ids' => (string) $user->getKey(),
            'lapis.ai.admin_key' => 'CHAVE-ADMINISTRACAO-FICTICIA-0000',
        ]);

        return $user;
    }

    private function askAs(User $user): void
    {
        app(CurrentOrganization::class)->set($user->personalOrganization());

        app(AiGateway::class)->ask(new AiAsk(
            useCase: AiUseCase::HelpAnswer,
            instruction: 'Responde OK.',
            content: app(AiPayloadSanitizer::class)->sanitise('Teste.'),
            promptVersion: 'teste/1',
        ), $user);
    }

    private function platformAsk(): AiAsk
    {
        return new AiAsk(
            useCase: AiUseCase::AdminConnectionTest,
            instruction: 'Responde exclusivamente com a palavra OK.',
            content: app(AiPayloadSanitizer::class)->sanitise('Teste de ligação.'),
            promptVersion: 'lapis-connection-test/1',
        );
    }

    private function setDates(?string $first, ?string $second): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => $first,
            'lapis.legal.ai_second_provider_effective_from' => $second,
        ]);
    }

    /** O texto das entradas ATIVAS da secção «Inteligência artificial» da lista em vigor. */
    private function activeAiEntries(): string
    {
        return $this->aiEntries(LegalDocuments::subprocessors());
    }

    /** @param  array{sections: list<array{heading: string, body: list<string>}>}  $document */
    private function aiEntries(array $document): string
    {
        foreach ($document['sections'] as $section) {
            if ($section['heading'] === 'Inteligência artificial') {
                return implode("\n", $section['body']);
            }
        }

        $this->fail('The list has no «Inteligência artificial» section.');
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }
}

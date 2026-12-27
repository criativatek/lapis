<?php

namespace Tests\Feature\Ai;

use App\Models\AiUsageEvent;
use App\Models\EducationLevel;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiExclusions;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * Ativação por funcionalidade e exclusões, com a classe verdadeira dos
 * interruptores (os restantes testes correm com tudo ligado).
 */
class AiFeatureActivationTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private FakeAiTextProvider $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(AiFeatureSwitches::class, AiFeatureSwitches::class);

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(EntitlementsSeeder::class);
        $this->givePlan('institutional');

        config(['lapis.ai.driver' => 'fake', 'lapis.ai.model' => 'modelo-de-teste']);
        $this->engine = new FakeAiTextProvider;
        $this->app->instance(FakeAiTextProvider::class, $this->engine);

        app(CurrentOrganization::class)->set($this->organization);
    }

    // ------------------------------------------------------------ predefinição

    #[Test]
    public function every_feature_starts_off_and_nothing_is_sent(): void
    {
        foreach (app(AiFeatureSwitches::class)->catalogue() as $feature) {
            $this->assertFalse($feature['on'], $feature['value']);
        }

        $this->assertRefused(AiUseCase::PedagogicalAnalysis, $this->schoolClass(), 'off');
        $this->assertSame('feature_off', AiUsageEvent::withoutGlobalScope('organization')->latest('id')->value('error_category'));
    }

    #[Test]
    public function switching_one_feature_on_does_not_open_the_others_and_switching_off_is_immediate(): void
    {
        $switches = app(AiFeatureSwitches::class);
        $switches->set(AiUseCase::PedagogicalAnalysis, true);

        $this->gateway()->ask($this->ask(AiUseCase::PedagogicalAnalysis, $this->schoolClass()), $this->teacher);
        $this->assertCount(1, $this->engine->received);
        $this->assertRefused(AiUseCase::AssessmentAnalysis, $this->schoolClass(), 'off', alreadySent: 1);

        $switches->set(AiUseCase::PedagogicalAnalysis, false);
        $this->assertRefused(AiUseCase::PedagogicalAnalysis, $this->schoolClass(), 'off', alreadySent: 1);
    }

    #[Test]
    public function a_screen_is_not_offered_a_feature_that_is_off_or_limited_to_zero(): void
    {
        $gateway = $this->gateway();
        $this->assertSame('off', $gateway->unavailableReasonFor(AiUseCase::AssessmentAnalysis, $this->schoolClass()));

        app(AiFeatureSwitches::class)->set(AiUseCase::AssessmentAnalysis, true);
        $this->assertNull($gateway->unavailableReasonFor(AiUseCase::AssessmentAnalysis, $this->schoolClass()));

        config(['lapis.ai.quotas.ai_assessment.user_daily' => 0]);
        $this->assertSame('off', $gateway->unavailableReasonFor(AiUseCase::AssessmentAnalysis, $this->schoolClass()));
    }

    // --------------------------------------------------------------- exclusões

    /** @return array<string, array{AiUseCase}> */
    public static function lockedUseCases(): array
    {
        return [
            'ocorrências' => [AiUseCase::EvidenceDescriptionRewrite],
            'síntese de acompanhamento' => [AiUseCase::FollowupSynthesis],
            'sem funcionalidade' => [AiUseCase::HelpArticleSuggestion],
        ];
    }

    #[Test]
    #[DataProvider('lockedUseCases')]
    public function a_locked_use_case_cannot_be_switched_on_by_any_route(AiUseCase $useCase): void
    {
        $this->actingAs($this->admin())
            ->put('/admin/ai/features/'.$useCase->value, ['enabled' => true])
            ->assertSessionHasErrors('enabled');

        // Nem escrevendo diretamente na base de dados.
        PlatformSetting::current()->forceFill(['ai_enabled_features' => [$useCase->value]])->save();

        $this->assertFalse(app(AiFeatureSwitches::class)->isOn($useCase));
        app(CurrentOrganization::class)->set($this->organization);
        $this->assertRefused($useCase, null, 'excluded');

        $this->expectException(\LogicException::class);
        app(AiFeatureSwitches::class)->set($useCase, true);
    }

    #[Test]
    public function a_support_class_never_reaches_the_engine(): void
    {
        $this->switchEverythingOn();
        $class = $this->schoolClass();
        $class->forceFill(['is_support_class' => true])->save();

        $this->assertRefused(AiUseCase::PedagogicalAnalysis, $class->fresh(), 'excluded');
        $this->assertSame('excluded', $this->gateway()->unavailableReasonFor(AiUseCase::PedagogicalAnalysis, $class->fresh()));
    }

    #[Test]
    public function higher_education_data_never_reaches_the_engine(): void
    {
        $this->switchEverythingOn();
        $class = $this->schoolClass();
        $class->academicYear->forceFill(['education_level' => EducationLevel::Higher])->save();

        foreach ([AiUseCase::PedagogicalAnalysis, AiUseCase::AssessmentAnalysis, AiUseCase::ReportSectionRewrite, AiUseCase::HelpAnswer] as $useCase) {
            $this->assertRefused($useCase, $class->fresh(), 'excluded');
        }
    }

    #[Test]
    public function every_service_that_reads_a_class_tells_the_gateway_which_one(): void
    {
        $services = [
            'Assessment/Ai/ClassAnalyst', 'Assessment/Ai/ResultsAnalyst', 'Progress/Ai/StudentFollowupSynthesist',
            'Interventions/Ai/InterventionStrategySuggester', 'Reporting/Writing/ReportWritingAssistant',
            'Evidence/Ai/IncidentDescriptionAssistant',
        ];

        foreach ($services as $service) {
            $this->assertMatchesRegularExpression('/\n\s+class: \$/', (string) file_get_contents(app_path("Services/{$service}.php")), $service);
        }
    }

    #[Test]
    public function a_request_about_a_class_that_does_not_say_which_one_fails_closed(): void
    {
        $this->switchEverythingOn();

        foreach (AiUseCase::cases() as $useCase) {
            if ($useCase->isSwitchable() && $useCase->requiresClass()) {
                $this->assertRefused($useCase, null, 'excluded');
                $this->assertSame('excluded', $this->gateway()->unavailableReasonFor($useCase), $useCase->value);
            }
        }
    }

    #[Test]
    public function a_locked_feature_is_not_presented_as_a_plan_upgrade(): void
    {
        $this->givePlan('base');

        $this->assertSame('excluded', $this->gateway()->unavailableReasonFor(AiUseCase::EvidenceDescriptionRewrite, $this->schoolClass()));
    }

    #[Test]
    public function the_analysis_route_refuses_a_support_class_and_says_why(): void
    {
        $this->switchEverythingOn();
        $class = $this->schoolClass();
        $class->forceFill(['is_support_class' => true])->save();

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/results")
            ->post("/classes/{$class->ulid}/results/analise-ia")
            ->assertRedirect()
            ->assertSessionHas('resultsAiAnalysisError');

        $this->assertStringContainsString('não está disponível nesta turma', (string) json_encode(session('resultsAiAnalysisError'), JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->engine->received);
    }

    #[Test]
    public function the_analysis_route_sends_nothing_about_a_higher_education_class(): void
    {
        $this->switchEverythingOn();
        $class = $this->schoolClass();
        $class->academicYear->forceFill(['education_level' => EducationLevel::Higher])->save();

        $response = $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/results")
            ->post("/classes/{$class->ulid}/results/analise-ia");

        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertSame([], $this->engine->received);
    }

    #[Test]
    public function a_request_made_in_the_higher_education_context_is_excluded(): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->getKey(),
            'module_id' => Module::where('key', 'higher_education')->firstOrFail()->getKey(),
            'enabled' => true,
        ]);
        app(Entitlements::class)->flush();

        $exclusions = app(AiExclusions::class);
        $this->assertNull($exclusions->reasonFor(AiUseCase::HelpAnswer));

        $request = Request::create('/superior');
        $request->setRouteResolver(fn () => (new Route('GET', '/superior', []))->name('higher-education.index'));
        $this->app->instance('request', $request);

        $this->assertSame(AiExclusions::HIGHER_EDUCATION, $exclusions->reasonFor(AiUseCase::HelpAnswer));
        $this->assertRefused(AiUseCase::HelpAnswer, null, 'excluded');
    }

    #[Test]
    public function switching_keeps_a_change_made_by_somebody_else_in_the_meantime(): void
    {
        $switches = app(AiFeatureSwitches::class);
        $switches->set(AiUseCase::HelpAnswer, true);
        $concurrent = false;

        // Outro operador desliga a ajuda entre o clique e o bloqueio.
        DB::connection()->beforeStartingTransaction(function () use (&$concurrent): void {
            if (! $concurrent) {
                $concurrent = true;
                DB::table('platform_settings')->update(['ai_enabled_features' => '[]']);
            }
        });

        $switches->set(AiUseCase::PedagogicalAnalysis, true);

        $this->assertTrue($concurrent, 'the write must happen inside a transaction');
        $this->assertFalse($switches->isOn(AiUseCase::HelpAnswer));
        $this->assertTrue($switches->isOn(AiUseCase::PedagogicalAnalysis));
    }

    // ------------------------------------------------------------ fornecedores

    #[Test]
    public function only_anthropic_is_approved_and_any_other_vendor_fails_closed(): void
    {
        $this->assertSame(['anthropic'], config('lapis.ai.approved_providers'));

        $this->switchEverythingOn();

        foreach (['gemini', 'chat-completions'] as $provider) {
            config(['lapis.ai.driver' => $provider, 'lapis.ai.key' => 'CHAVE-FICTICIA', 'lapis.ai.model' => 'modelo', 'lapis.ai.endpoint' => 'https://exemplo.test']);

            $this->assertSame('provider_not_approved', app(AiTextProviders::class)->unavailableReason(), $provider);
            $this->assertRefused(AiUseCase::PedagogicalAnalysis, $this->schoolClass(), 'provider');
        }
    }

    #[Test]
    public function a_vendor_that_is_not_approved_cannot_be_chosen_in_the_backoffice(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/ai')->assertInertia(fn (Assert $page) => $page
            ->where('providers', fn ($providers): bool => collect($providers)->pluck('value')->all() === ['anthropic', 'fake']));

        foreach (['gemini', 'chat-completions'] as $provider) {
            $this->actingAs($admin)
                ->put('/admin/ai', ['ai_enabled' => false, 'ai_provider' => $provider, 'ai_model' => 'claude-sonnet-5-5'])
                ->assertSessionHasErrors('ai_provider');
        }

        // Um valor antigo guardado não impede desligar.
        PlatformSetting::current()->update(['ai_enabled' => true, 'ai_provider' => 'gemini']);
        $this->actingAs($admin)
            ->put('/admin/ai', ['ai_enabled' => false, 'ai_provider' => 'gemini'])
            ->assertSessionHasNoErrors();
    }

    #[Test]
    public function no_vendor_model_or_setting_lifts_an_exclusion(): void
    {
        $this->switchEverythingOn();
        $support = $this->schoolClass();
        $support->forceFill(['is_support_class' => true])->save();
        $higher = SchoolClass::query()->whereKeyNot($support->getKey())->first() ?? $support;

        // Tudo o que a configuração permite mudar, incluindo aprovar outro fornecedor
        // (o que uma ligação pessoal futura teria de fazer).
        config([
            'lapis.ai.approved_providers' => ['anthropic', 'gemini', 'chat-completions'],
            'lapis.ai.model' => 'outro-modelo',
        ]);
        PlatformSetting::current()->forceFill(['ai_enabled_features' => array_column(AiUseCase::cases(), 'value')])->save();

        foreach ([AiUseCase::EvidenceDescriptionRewrite, AiUseCase::FollowupSynthesis] as $locked) {
            $this->assertRefused($locked, $higher, 'excluded');
        }

        $this->assertRefused(AiUseCase::PedagogicalStrategySuggestion, $support->fresh(), 'excluded');

        $higher->academicYear->forceFill(['education_level' => EducationLevel::Higher])->save();
        $this->assertRefused(AiUseCase::PedagogicalAnalysis, $higher->fresh(), 'excluded');
    }

    #[Test]
    public function only_the_gateway_sends_a_request_to_a_vendor(): void
    {
        $senders = [];

        foreach (File::allFiles(app_path()) as $file) {
            if (preg_match('/->complete\(\s*(new AiTextRequest|\$request\b)/', $file->getContents()) === 1) {
                $senders[] = $file->getFilename();
            }
        }

        $this->assertSame(['AiGateway.php'], $senders);
    }

    // ------------------------------------------------------------- minimização

    #[Test]
    public function a_request_carries_text_only_no_files_or_metadata(): void
    {
        $fields = array_map(
            fn (\ReflectionProperty $property): string => $property->getName(),
            (new ReflectionClass(AiTextRequest::class))->getProperties(),
        );

        $this->assertEqualsCanonicalizing(['instruction', 'content', 'temperature', 'maxOutputTokens'], $fields);
    }

    // -------------------------------------------------------------- backoffice

    #[Test]
    public function only_a_platform_admin_may_switch_a_feature(): void
    {
        $this->actingAs($this->teacher)
            ->put('/admin/ai/features/help_answer', ['enabled' => true])
            ->assertForbidden();

        $this->assertNull(PlatformSetting::current()->ai_enabled_features);
    }

    #[Test]
    public function switching_is_audited_once_per_change_and_leaves_the_global_switch_alone(): void
    {
        $admin = $this->admin();

        foreach ([true, true, false] as $enabled) {
            $this->actingAs($admin)->put('/admin/ai/features/help_answer', ['enabled' => $enabled])->assertRedirect();
        }

        $this->assertSame(
            ['ai.feature_enabled', 'ai.feature_disabled'],
            DB::table('audit_events')->where('event', 'like', 'ai.feature_%')->orderBy('id')->pluck('event')->all(),
        );
        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);
    }

    #[Test]
    public function platform_diagnostics_have_no_switch(): void
    {
        $this->actingAs($this->admin())
            ->put('/admin/ai/features/admin_connection_test', ['enabled' => true])
            ->assertNotFound();
    }

    // ----------------------------------------------------------------- helpers

    private function givePlan(string $key): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->getKey()],
            [
                'plan_id' => Plan::where('key', $key)->firstOrFail()->getKey(),
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );

        app(Entitlements::class)->flush();
    }

    private function gateway(): AiGateway
    {
        return app(AiGateway::class);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    private function switchEverythingOn(): void
    {
        foreach (AiUseCase::cases() as $useCase) {
            if ($useCase->isSwitchable()) {
                app(AiFeatureSwitches::class)->set($useCase, true);
            }
        }
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::query()->firstOrFail();
    }

    private function ask(AiUseCase $useCase, ?SchoolClass $class = null): AiAsk
    {
        return new AiAsk(
            useCase: $useCase,
            instruction: 'Instrução de teste.',
            content: app(AiPayloadSanitizer::class)->sanitise('Conteúdo sintético.'),
            promptVersion: 'teste/1',
            class: $class,
        );
    }

    private function assertRefused(AiUseCase $useCase, ?SchoolClass $class, string $reason, int $alreadySent = 0): void
    {
        try {
            $this->gateway()->ask($this->ask($useCase, $class), $this->teacher);
            $this->fail($useCase->value.' was sent');
        } catch (AiUnavailable $exception) {
            $this->assertSame($reason, $exception->reason(), $useCase->value);
        }

        $this->assertCount($alreadySent, $this->engine->received);
    }
}

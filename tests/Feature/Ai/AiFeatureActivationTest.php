<?php

namespace Tests\Feature\Ai;

use App\Models\AiUsageEvent;
use App\Models\EducationLevel;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

        $this->assertRefused(AiUseCase::PedagogicalAnalysis, null, 'off');
        $this->assertSame('feature_off', AiUsageEvent::withoutGlobalScope('organization')->latest('id')->value('error_category'));
    }

    #[Test]
    public function switching_one_feature_on_does_not_open_the_others_and_switching_off_is_immediate(): void
    {
        $switches = app(AiFeatureSwitches::class);
        $switches->set(AiUseCase::PedagogicalAnalysis, true);

        $this->gateway()->ask($this->ask(AiUseCase::PedagogicalAnalysis), $this->teacher);
        $this->assertCount(1, $this->engine->received);
        $this->assertRefused(AiUseCase::AssessmentAnalysis, null, 'off', alreadySent: 1);

        $switches->set(AiUseCase::PedagogicalAnalysis, false);
        $this->assertRefused(AiUseCase::PedagogicalAnalysis, null, 'off', alreadySent: 1);
    }

    #[Test]
    public function a_screen_is_not_offered_a_feature_that_is_off_or_limited_to_zero(): void
    {
        $gateway = $this->gateway();
        $this->assertSame('off', $gateway->unavailableReasonFor(AiUseCase::FollowupSynthesis));

        app(AiFeatureSwitches::class)->set(AiUseCase::FollowupSynthesis, true);
        $this->assertNull($gateway->unavailableReasonFor(AiUseCase::FollowupSynthesis));

        config(['lapis.ai.quotas.ai_followup.user_daily' => 0]);
        $this->assertSame('off', $gateway->unavailableReasonFor(AiUseCase::FollowupSynthesis));
    }

    // --------------------------------------------------------------- exclusões

    /** @return array<string, array{AiUseCase}> */
    public static function lockedUseCases(): array
    {
        return [
            'ocorrências' => [AiUseCase::EvidenceDescriptionRewrite],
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

<?php

namespace Tests\Feature\Ai;

use App\Domain\Reporting\SectionKey;
use App\Models\AiUsageEvent;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Reporting\CreateReport;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * AS TRÊS FUNCIONALIDADES DA TERCEIRA FASE, UMA A UMA: a análise dos resultados
 * do período, a sugestão de estratégias e o aperfeiçoamento de uma secção de
 * relatório.
 *
 * Para cada uma, com SÓ ELA ligada e com os interruptores verdadeiros:
 *   - ligar uma não abre as outras;
 *   - uma turma de apoio, uma turma do ensino superior, um pedido feito no
 *     contexto do superior e um pedido que não diz a turma nunca chegam ao
 *     motor, nem pela porta (`AiGateway`) nem pela rota do professor;
 *   - uma conta excecionada, que passa sem plano, também não passa as exclusões.
 *
 * Nada sai do processo: o motor é o simulado, e os dados são os fictícios do
 * `DemoDataSeeder`.
 */
class AiPhaseThreeExclusionsTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private FakeAiTextProvider $engine;

    protected function setUp(): void
    {
        parent::setUp();

        // Os interruptores verdadeiros (os restantes testes correm com tudo ligado).
        $this->app->bind(AiFeatureSwitches::class, AiFeatureSwitches::class);

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(EntitlementsSeeder::class);
        $this->givePlan('pro');

        config([
            'lapis.ai.driver' => 'fake',
            'lapis.ai.model' => 'modelo-de-teste',
            'lapis.ai.admin_key' => 'CHAVE-ADMINISTRACAO-FICTICIA-0000',
        ]);
        $this->engine = new FakeAiTextProvider;
        $this->app->instance(FakeAiTextProvider::class, $this->engine);

        app(CurrentOrganization::class)->set($this->organization);
    }

    /** @return array<string, array{0: AiUseCase}> */
    public static function phaseThree(): array
    {
        return [
            'análise dos resultados do período' => [AiUseCase::AssessmentAnalysis],
            'sugestão de estratégias' => [AiUseCase::PedagogicalStrategySuggestion],
            'aperfeiçoar secção de relatório' => [AiUseCase::ReportSectionRewrite],
        ];
    }

    // -------------------------------------------------------------- a porta

    #[Test]
    #[DataProvider('phaseThree')]
    public function switching_one_on_opens_only_that_one(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);
        $class = $this->schoolClass();

        $this->gateway()->ask($this->ask($useCase, $class), $this->teacher);
        $this->assertCount(1, $this->engine->received);

        foreach ([AiUseCase::AssessmentAnalysis, AiUseCase::PedagogicalStrategySuggestion, AiUseCase::ReportSectionRewrite, AiUseCase::PedagogicalAnalysis, AiUseCase::HelpAnswer] as $other) {
            if ($other !== $useCase) {
                $this->assertRefused($other, $other->requiresClass() ? $class : null, 'off', alreadySent: 1);
            }
        }

        foreach ([AiUseCase::FollowupSynthesis, AiUseCase::EvidenceDescriptionRewrite] as $locked) {
            $this->assertRefused($locked, $class, 'excluded', alreadySent: 1);
        }
    }

    #[Test]
    #[DataProvider('phaseThree')]
    public function a_support_class_never_reaches_the_engine(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);
        $class = $this->schoolClass();
        $class->forceFill(['is_support_class' => true])->save();

        $this->assertRefused($useCase, $class->fresh(), 'excluded');
        $this->assertSame('excluded', $this->gateway()->unavailableReasonFor($useCase, $class->fresh()));
        $this->assertTrue(AiUsageEvent::query()->where('use_case', $useCase->value)->where('status', 'blocked')->where('error_category', 'excluded')->exists());
    }

    #[Test]
    #[DataProvider('phaseThree')]
    public function a_higher_education_class_never_reaches_the_engine(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);
        $class = $this->schoolClass();
        $class->academicYear->forceFill(['education_level' => EducationLevel::Higher])->save();

        $this->assertRefused($useCase, $class->fresh(), 'excluded');
        $this->assertSame('excluded', $this->gateway()->unavailableReasonFor($useCase, $class->fresh()));
    }

    #[Test]
    #[DataProvider('phaseThree')]
    public function a_request_made_in_the_higher_education_context_never_reaches_the_engine(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->getKey(),
            'module_id' => Module::where('key', 'higher_education')->firstOrFail()->getKey(),
            'enabled' => true,
        ]);
        app(Entitlements::class)->flush();

        $request = Request::create('/superior');
        $request->setRouteResolver(fn () => (new Route('GET', '/superior', []))->name('higher-education.index'));
        $this->app->instance('request', $request);

        // Mesmo com uma turma da escola: o contexto do pedido basta.
        $this->assertRefused($useCase, $this->schoolClass(), 'excluded');
    }

    #[Test]
    #[DataProvider('phaseThree')]
    public function a_request_that_does_not_say_which_class_fails_closed(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);

        $this->assertRefused($useCase, null, 'excluded');
        $this->assertSame('excluded', $this->gateway()->unavailableReasonFor($useCase));
    }

    #[Test]
    #[DataProvider('phaseThree')]
    public function an_exempt_account_does_not_pass_an_exclusion(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);
        config(['lapis.ai.budget.exempt_user_ids' => (string) $this->teacher->getKey()]);
        // Sem plano nenhum: a conta excecionada passaria por isso.
        $this->givePlan('base');
        $class = $this->schoolClass();
        $class->forceFill(['is_support_class' => true])->save();

        $this->assertRefused($useCase, $class->fresh(), 'excluded');

        $class->forceFill(['is_support_class' => false])->save();
        $class->academicYear->forceFill(['education_level' => EducationLevel::Higher])->save();

        $this->assertRefused($useCase, $class->fresh(), 'excluded');
    }

    // ------------------------------------------------------- a rota do professor

    #[Test]
    #[DataProvider('phaseThree')]
    public function the_teacher_route_reaches_the_engine_for_an_ordinary_class(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);
        [$from, $url, $payload] = $this->routeFor($useCase);

        $response = $this->actingAs($this->teacher)->from($from)->post($url, $payload);

        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertCount(1, $this->engine->received, $useCase->value.' must reach the engine for an ordinary class.');
    }

    #[Test]
    #[DataProvider('phaseThree')]
    public function the_teacher_route_sends_nothing_about_a_support_class(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);
        [$from, $url, $payload] = $this->routeFor($useCase);
        $this->schoolClass()->forceFill(['is_support_class' => true])->save();

        $response = $this->actingAs($this->teacher)->from($from)->post($url, $payload);

        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertSame([], $this->engine->received);
    }

    #[Test]
    #[DataProvider('phaseThree')]
    public function the_teacher_route_sends_nothing_about_a_higher_education_class(AiUseCase $useCase): void
    {
        app(AiFeatureSwitches::class)->set($useCase, true);
        [$from, $url, $payload] = $this->routeFor($useCase);
        $this->schoolClass()->academicYear->forceFill(['education_level' => EducationLevel::Higher])->save();

        $response = $this->actingAs($this->teacher)->from($from)->post($url, $payload);

        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertSame([], $this->engine->received);
    }

    #[Test]
    #[DataProvider('phaseThree')]
    public function the_teacher_route_sends_nothing_while_the_feature_is_off(AiUseCase $useCase): void
    {
        [$from, $url, $payload] = $this->routeFor($useCase);

        $response = $this->actingAs($this->teacher)->from($from)->post($url, $payload);

        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertSame([], $this->engine->received);
    }

    // ----------------------------------------------------------------- helpers

    /** @return array{0: string, 1: string, 2: array<string, mixed>} */
    private function routeFor(AiUseCase $useCase): array
    {
        $class = $this->schoolClass();

        return match ($useCase) {
            AiUseCase::AssessmentAnalysis => ["/classes/{$class->ulid}/results", "/classes/{$class->ulid}/results/analise-ia", []],
            AiUseCase::PedagogicalStrategySuggestion => (function () use ($class): array {
                $enrollment = $this->enrollment();
                $domainId = $this->asTenant(fn (): int => (int) app(BuildStudentProgress::class)->for($class, $enrollment)['domains']['rows'][0]['domain_id']);

                return ["/classes/{$class->ulid}/evolucao/{$enrollment->ulid}", "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sugestao-estrategia", [
                    'domain_id' => $domainId,
                    'purpose' => 'improvement',
                    'teacher_objective' => 'Aprofundar a leitura expressiva.',
                ]];
            })(),
            AiUseCase::ReportSectionRewrite => (function () use ($class): array {
                $report = $this->asTenant(fn (): Report => app(CreateReport::class)->forClass(
                    class: $class,
                    author: $this->teacher,
                    period: $class->academicYear->periods()->orderBy('sequence')->firstOrFail(),
                ));
                $section = $this->asTenant(fn (): ReportSection => $report->sections()->where('key', SectionKey::OverallAssessment->value)->firstOrFail());
                $this->asTenant(fn () => $section->update(['body' => 'A turma manteve o desempenho ao longo do intervalo analisado.']));

                return ["/reports/{$report->ulid}", "/reports/{$report->ulid}/seccoes/{$section->ulid}/aperfeicoar", ['mode' => 'clearer']];
            })(),
            default => throw new \LogicException('Not a phase-three use case.'),
        };
    }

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

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function enrollment(): Enrollment
    {
        return $this->asTenant(fn (): Enrollment => $this->schoolClass()->enrollments()->where('class_number', 1)->firstOrFail());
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

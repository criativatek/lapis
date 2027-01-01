<?php

namespace Tests\Feature\Results;

use App\Actions\SubjectParticipation\MarkNotAttendingSubject;
use App\Models\AiUsageEvent;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubjectParticipationReason;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Ai\Gateway\AiCapability;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Assessment\BuildClassStatistics;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A ANÁLISE AGREGADA EM GRUPOS PEQUENOS, de ponta a ponta: o professor recebe sempre uma frase
 * clara, nunca um erro, e nada sai abaixo do mínimo.
 *
 *   - 1 a 4 alunos com resultado: nada é enviado, e o ecrã diz que são precisos 5;
 *   - exatamente 5: a leitura segue, só com valores agregados;
 *   - uma turma de apoio: excluída, com a frase própria;
 *   - muitos alunos sem resultado, ou um só domínio: segue o que pode seguir, o resto diz que
 *     não é mostrado.
 */
class ClassAnalysisSmallGroupsTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(EntitlementsSeeder::class);

        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->id],
            ['plan_id' => Plan::where('key', 'pro')->firstOrFail()->id, 'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->getKey(), 'module_id' => Module::where('key', AiCapability::PedagogicalAnalysis->value)->firstOrFail()->getKey()],
            ['enabled' => true],
        );
        app(Entitlements::class)->flush();
    }

    private function schoolClass(): SchoolClass
    {
        return app(CurrentOrganization::class)->runFor($this->organization, fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function engine(): FakeAiTextProvider
    {
        config(['lapis.ai.driver' => 'fake']);
        $engine = (new FakeAiTextProvider('modelo-de-teste'))->willReturn(
            "SINTESE: A turma mostra resultados concentrados.\nPADROES: - A distribuição é estreita.\nATENCAO: - Nada a assinalar nos dados fornecidos.\nSUGESTOES: - Pode ser útil recolher mais evidência.",
        );
        $this->app->instance(FakeAiTextProvider::class, $engine);

        return $engine;
    }

    /** The real statistics of the demo class, with `$change` applied to them. */
    private function statisticsWith(callable $change): void
    {
        $real = app(BuildClassStatistics::class);
        $this->partialMock(BuildClassStatistics::class, function ($mock) use ($real, $change): void {
            $mock->shouldReceive('for')->andReturnUsing(fn (...$arguments): array => $change($real->for(...$arguments)));
        });
    }

    /** @return TestResponse<Response> */
    private function analyse(): TestResponse
    {
        $class = $this->schoolClass();

        return $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/results/estatistica")
            ->post("/classes/{$class->ulid}/results/estatistica/analise-ia");
    }

    /** @return array<string, array{int}> */
    public static function belowTheFloor(): array
    {
        return ['1 aluno' => [1], '2 alunos' => [2], '3 alunos' => [3], '4 alunos' => [4]];
    }

    #[Test]
    #[DataProvider('belowTheFloor')]
    public function below_five_nothing_is_sent_and_the_teacher_is_told_why(int $students): void
    {
        $engine = $this->engine();
        $this->statisticsWith(function (array $statistics) use ($students): array {
            $statistics['summary']['students_with_result'] = $students;

            return $statistics;
        });

        $response = $this->analyse();

        $this->assertLessThan(500, $response->getStatusCode());
        $response->assertSessionHas('aiAnalysisError', fn (array $error): bool => str_contains($error['message'], 'são necessários pelo menos 5 alunos com resultado')
            && $error['retryable'] === false);
        $this->assertNull($engine->lastRequest());
        $this->assertSame(0, AiUsageEvent::query()->count());

        $class = $this->schoolClass();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/results/estatistica")->assertOk()
            ->assertInertia(fn ($page) => $page->where('ai.has_enough_evidence', false));
    }

    #[Test]
    public function with_exactly_five_the_reading_is_made_with_aggregated_values_only(): void
    {
        $engine = $this->engine();
        $this->statisticsWith(function (array $statistics): array {
            $statistics['summary']['students_with_result'] = 5;

            return $statistics;
        });

        // The page offers the button (the positive control of the refusals above)…
        $class = $this->schoolClass();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/results/estatistica")->assertOk()
            ->assertInertia(fn ($page) => $page->where('ai.has_enough_evidence', true));

        $this->analyse()->assertSessionHas('aiAnalysis')->assertSessionMissing('aiAnalysisError');

        // …and what leaves is aggregated: no label per pupil, no name of any pupil of the class.
        $sent = (string) $engine->lastRequest()?->instruction."\n".(string) $engine->lastRequest()?->content;
        $this->assertStringContainsString('Alunos com resultado: 5', $sent);
        $this->assertStringContainsString('apenas valores agregados da turma', $sent);
        $this->assertDoesNotMatchRegularExpression('/\bAluno [A-Z]{1,2}\b/u', $sent);
        $names = app(CurrentOrganization::class)->runFor($this->organization, fn (): array => $class->enrollments()->with('student.identity')->get()
            ->map(fn ($enrollment): string => (string) $enrollment->student?->identity?->display_name)->filter()->values()->all());
        $this->assertNotEmpty($names);

        foreach ($names as $name) {
            foreach (preg_split('/\s+/u', $name) ?: [] as $part) {
                mb_strlen($part) >= 3 && $this->assertDoesNotMatchRegularExpression('/(?<![\p{L}\p{N}])'.preg_quote($part, '/').'(?![\p{L}\p{N}])/u', $sent);
            }
        }
    }

    /**
     * PLNM is not a class kind in this model: a pupil who attends Português Língua Não
     * Materna instead is marked as NOT ATTENDING the subject (alternative subject), and
     * the analysis universe by default leaves them out. What remains is counted like
     * any other class — here four, and four is refused.
     */
    #[Test]
    public function plnm_pupils_who_do_not_attend_leave_the_count_and_four_left_are_refused(): void
    {
        $engine = $this->engine();
        $withResult = fn (): int => (int) app(CurrentOrganization::class)->runFor($this->organization,
            fn () => app(BuildClassStatistics::class)->for($this->schoolClass())['summary']['students_with_result']);
        $this->assertGreaterThanOrEqual(5, $withResult(), 'the class starts above the floor, so the refusal below is the PLNM marking');

        app(CurrentOrganization::class)->runFor($this->organization, function (): void {
            $class = $this->schoolClass();
            $from = $class->academicYear()->firstOrFail()->starts_on->toDateString();

            foreach ($class->enrollments()->where('class_number', '>', 4)->get() as $enrollment) {
                app(MarkNotAttendingSubject::class)->execute($enrollment, SubjectParticipationReason::AlternativeSubject, $from, reasonDetail: 'PLNM');
            }
        });

        $this->assertSame(4, $withResult());
        $response = $this->analyse();

        $this->assertLessThan(500, $response->getStatusCode());
        $response->assertSessionHas('aiAnalysisError', fn (array $error): bool => str_contains($error['message'], 'são necessários pelo menos 5 alunos com resultado'));
        $this->assertNull($engine->lastRequest());
        $this->assertSame(0, AiUsageEvent::query()->count());
    }

    #[Test]
    public function a_support_class_is_excluded_with_its_own_sentence(): void
    {
        $engine = $this->engine();
        $this->schoolClass()->forceFill(['is_support_class' => true])->save();

        $response = $this->analyse();

        $this->assertLessThan(500, $response->getStatusCode());
        $response->assertSessionHas('aiAnalysisError', fn (array $error): bool => $error['message'] === 'A análise pedagógica com IA não está disponível nesta turma.');
        $this->assertNull($engine->lastRequest());
    }

    #[Test]
    public function many_students_without_a_result_still_give_a_reading_of_those_who_have_one(): void
    {
        $engine = $this->engine();
        $this->statisticsWith(function (array $statistics): array {
            $statistics['summary']['students_with_result'] = 5;
            $statistics['summary']['students_without_result'] = 22;

            return $statistics;
        });

        $this->analyse()->assertSessionHas('aiAnalysis');

        $sent = (string) $engine->lastRequest()?->content;
        $this->assertStringContainsString('Alunos com resultado: 5', $sent);
        $this->assertStringContainsString('Alunos sem resultado: 22', $sent);
    }

    #[Test]
    public function a_single_domain_is_shown_with_five_results_and_withheld_with_fewer(): void
    {
        $engine = $this->engine();
        $results = 5;
        $this->statisticsWith(function (array $statistics) use (&$results): array {
            $domain = $statistics['domain_statistics'][0];
            $statistics['domain_statistics'] = [[...$domain, 'label' => 'Leitura', 'students_with_result' => $results]];

            return $statistics;
        });

        $this->analyse()->assertSessionHas('aiAnalysis');
        $this->assertStringContainsString('Por domínio: Leitura: média', (string) $engine->lastRequest()?->content);

        $results = 4;
        $this->engine();
        $engine = app(FakeAiTextProvider::class);
        $this->analyse()->assertSessionHas('aiAnalysis');
        $this->assertStringContainsString('Por domínio: Leitura: menos de 5 resultados, valores não mostrados', (string) $engine->lastRequest()?->content);
    }
}

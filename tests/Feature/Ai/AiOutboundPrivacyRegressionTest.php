<?php

namespace Tests\Feature\Ai;

use App\Domain\Reporting\SectionKey;
use App\Models\AiUsageEvent;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Intervention;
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
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\Gateway\AiCapability;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Reporting\CreateReport;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\Support\LiftsAiUseCaseLock;
use Tests\TestCase;

/**
 * WHAT LEAVES THE BUILDING, FOR EVERY AI USE CASE, ASSERTED AS ONE POLICY.
 *
 * The suites under `tests/Feature/Ai` and under each feature prove their own
 * flow. This one proves that the SAME rules hold across all of them, against the
 * text that would have gone on the wire — instruction plus content, captured by
 * `FakeAiTextProvider` — and it is built so that a use case added next year
 * cannot be forgotten: `every_use_case_is_covered_or_declared_without_a_caller`
 * compares an explicit list against `AiUseCase::cases()` and fails on a
 * difference.
 *
 * THE FIXTURE IS NAMED ON PURPOSE. Three pupils whose names are exactly the
 * hard cases for a pseudonymiser — «Ana Sá», «Rui Luz Costa», «Zé Maria Pinto»:
 * short first names, a short surname, a surname that is also a common word,
 * and a middle name that is also a common first name.
 *
 * WHAT IT DOES NOT PROMISE, written down so nobody reads more into it: a
 * SURNAME ALONE typed into the help box (which has no roster) is not detectable,
 * so that flow is asserted on first names only. See `FreeTextGuard`.
 */
class AiOutboundPrivacyRegressionTest extends TestCase
{
    use LiftsAiUseCaseLock;
    use RefreshDatabase;

    /**
     * Use case value => the test method in this class that exercises its real
     * flow. A method that does not exist fails the coverage test.
     *
     * @var array<string, string>
     */
    private const COVERED = [
        'help_answer' => 'help_answer_sends_no_name_and_refuses_special_categories',
        'pedagogical_analysis' => 'pedagogical_analysis_sends_no_identifying_data',
        'assessment_analysis' => 'assessment_analysis_sends_no_identifying_data',
        'followup_synthesis' => 'followup_synthesis_sends_no_free_text_and_no_identifying_data',
        'individual_results_analysis' => 'individual_results_analysis_sends_nothing_from_a_school',
        'pedagogical_strategy_suggestion' => 'strategy_suggestion_sends_catalogue_types_only_and_protects_the_objective',
        'report_section_rewrite' => 'report_rewrite_protects_names_returns_them_and_refuses_special_categories',
        'evidence_description_rewrite' => 'incident_rewrite_protects_names_returns_them_and_refuses_special_categories',
        'admin_connection_test' => 'admin_diagnostics_send_fixed_application_text_only',
        'admin_capability_probe' => 'admin_diagnostics_send_fixed_application_text_only',
    ];

    /**
     * Use cases that exist in the enum and that nothing calls yet. A caller
     * added later makes this list wrong, and the coverage test says so.
     *
     * @var list<string>
     */
    private const WITHOUT_A_CALLER = ['help_article_suggestion'];

    /** Every part of every fixture name, short ones included. */
    private const STUDENT_NAME_PARTS = ['Ana Sá', 'Ana', 'Sá', 'Rui Luz Costa', 'Rui', 'Luz', 'Costa', 'Zé Maria Pinto', 'Zé', 'Maria', 'Pinto'];

    private const PROCESS_NUMBER = '20260012345';

    protected User $teacher;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->liftAiUseCaseLock();

        // Dados criados com o relógio fixo, antes do avanço mais abaixo: com o relógio
        // real, o created_at ficaria no futuro quando a data real passasse a do avanço.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();

        // Set BEFORE any data is created that depends on «now».
        $this->travelTo(Carbon::parse('2027-06-30 12:00:00'));

        $this->seed(EntitlementsSeeder::class);
        $this->givePlan('institutional');
        $this->grantHelpAssistant();

        config(['lapis.ai.driver' => 'fake', 'lapis.ai.model' => 'modelo-de-teste']);

        $this->nameThePupils();
    }

    // ---------------------------------------------------------------- coverage

    #[Test]
    public function every_use_case_is_covered_or_declared_without_a_caller(): void
    {
        $declared = [...array_keys(self::COVERED), ...self::WITHOUT_A_CALLER];
        $actual = array_map(fn (AiUseCase $case): string => $case->value, AiUseCase::cases());

        sort($declared);
        sort($actual);

        $this->assertSame(
            $actual,
            $declared,
            'AiUseCase changed. Cover the new case in this class (and add it to COVERED), or declare it WITHOUT_A_CALLER.',
        );

        $methods = (new ReflectionClass($this))->getMethods();
        $names = array_map(fn ($method): string => $method->getName(), $methods);

        foreach (self::COVERED as $useCase => $method) {
            $this->assertContains($method, $names, "{$useCase} points at a test that does not exist.");
        }
    }

    // ------------------------------------------------------------ 1. help_answer

    #[Test]
    public function help_answer_sends_no_name_and_refuses_special_categories(): void
    {
        $engine = $this->engine("RESPOSTA: Vá a Turmas e clique em Nova turma.\nARTIGOS: classes.create");

        $this->actingAs($this->teacher)->from('/help')->post('/help/assistente', [
            'question' => 'Como crio uma turma? A Ana, o Rui e o Zé faltaram, e a Beatriz também (tel. 912345678, ana@escola.test).',
        ])->assertRedirect();

        $sent = $this->sent($engine);

        // First names only: the Centro de Ajuda holds no roster, so a surname
        // on its own is outside what this flow can recognise.
        foreach (['Ana', 'Rui', 'Zé', 'Beatriz'] as $name) {
            $this->assertWordAbsent($name, $sent);
        }
        $this->assertStringContainsString('[nome removido]', $sent);
        $this->assertNoIdentifiers($sent);

        $refused = $this->engine(null);
        $before = AiUsageEvent::withoutGlobalScope('organization')->count();

        $this->actingAs($this->teacher)->from('/help')->post('/help/assistente', [
            'question' => 'Como registo uma turma onde um aluno foi diagnosticado com PHDA?',
        ])->assertRedirect('/help')->assertSessionHas('helpAnswerError', fn (array $error): bool => str_contains($error['message'], 'não é enviada à IA'));

        $this->assertSame([], $refused->received, 'A refused question reached the engine.');
        $this->assertSame($before, AiUsageEvent::withoutGlobalScope('organization')->count(), 'A refused question was metered.');
    }

    // ------------------------------------------------- 2. pedagogical_analysis

    #[Test]
    public function pedagogical_analysis_sends_no_identifying_data(): void
    {
        $this->dirtyUpTheFixture();
        $engine = $this->engine("SINTESE: Resultados estáveis.\nPADROES: - Distribuição estreita.\nATENCAO: - Cobertura parcial.\nSUGESTOES: - Mais evidência.");

        $class = $this->schoolClass();

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/results/estatistica")
            ->post("/classes/{$class->ulid}/results/estatistica/analise-ia")
            ->assertRedirect();

        $sent = $this->sent($engine);

        $this->assertNoStudentNames($sent);
        $this->assertNoIdentifiers($sent);
        // Só valores agregados da turma: nem uma linha por aluno, nem pseudónimos.
        $this->assertStringNotContainsString('Aluno A', $sent);
        $this->assertStringContainsString('apenas valores agregados da turma', $sent);
    }

    // --------------------------------------------------- 3. assessment_analysis

    #[Test]
    public function assessment_analysis_sends_no_identifying_data(): void
    {
        $this->dirtyUpTheFixture();
        $engine = $this->engine($this->sixBlockAnswer());

        $class = $this->schoolClass();

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/results")
            ->post("/classes/{$class->ulid}/results/analise-ia")
            ->assertRedirect();

        $sent = $this->sent($engine);

        $this->assertNoStudentNames($sent);
        $this->assertNoIdentifiers($sent);
        $this->assertStringContainsString('Aluno A', $sent);
    }

    // ----------------------------------------------- individual_results_analysis

    /**
     * Closed to every organization but the internal demonstration one: from a
     * school nothing leaves at all. What leaves from the demonstration account is
     * asserted in `IndividualResultsAnalysisTest`.
     */
    #[Test]
    public function individual_results_analysis_sends_nothing_from_a_school(): void
    {
        $this->dirtyUpTheFixture();
        $engine = $this->engine(null);

        $class = $this->schoolClass();
        $enrollment = $this->enrollment(1);

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}")
            ->post("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/analise-ia")
            ->assertRedirect()
            ->assertSessionHas('aiResultsError');

        $this->assertSame([], $engine->received);
    }

    // -------------------------------------------------------- 4. followup_synthesis

    #[Test]
    public function followup_synthesis_sends_no_free_text_and_no_identifying_data(): void
    {
        $this->dirtyUpTheFixture();
        $engine = $this->engine($this->sixBlockAnswer());

        $class = $this->schoolClass();
        $enrollment = $this->enrollment(1);

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}")
            ->post("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sintese-ia")
            ->assertRedirect();

        $sent = $this->sent($engine);

        $this->assertNoStudentNames($sent);
        $this->assertNoIdentifiers($sent);

        // No description of a record, no title, objective, description, motive
        // or review note of an intervention.
        foreach (self::FREE_TEXT_MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $sent, "«{$marker}» is free text and reached the engine.");
        }

        // THE DESIGNATION OF A MEASURE DID NOT ARRIVE, AND NEITHER DID ITS
        // EXISTENCE: «Apoio psicopedagógico» says that the child has a need, and
        // so does a line saying that a measure «sem designação» exists. Both
        // interventions of the fixture are withheld, so the synthesis reads as if
        // the student had none (the full equivalence is in
        // `AiReservedMeasuresEquivalenceTest`).
        $this->assertStringNotContainsString('Apoio psicopedagógico', $sent);
        $this->assertStringNotContainsString('psicopedag', mb_strtolower($sent));
        $this->assertStringNotContainsString('não designado', $sent);
        $this->assertStringContainsString('Intervenções registadas: 0', $sent);
    }

    // ------------------------------------------- 5. pedagogical_strategy_suggestion

    #[Test]
    public function strategy_suggestion_sends_catalogue_types_only_and_protects_the_objective(): void
    {
        $this->dirtyUpTheFixture();
        $engine = $this->engine("NOME: Leitura orientada\nOBJETIVO: melhorar a leitura.\nAPLICACAO: leitura diária.");

        $class = $this->schoolClass();
        $enrollment = $this->enrollment(1);
        $url = "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sugestao-estrategia";
        $domainId = $this->domainId();

        $this->actingAs($this->teacher)->from($url)->post($url, [
            'domain_id' => $domainId,
            'purpose' => 'improvement',
            'teacher_objective' => 'Apoiar o Rui e o Zé na leitura, tal como a Sá e a Beatriz.',
        ])->assertRedirect();

        $sent = $this->sent($engine);

        $this->assertNoStudentNames($sent);
        $this->assertWordAbsent('Beatriz', $sent);
        $this->assertNoIdentifiers($sent);

        foreach (self::FREE_TEXT_MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $sent, "«{$marker}» is free text and reached the engine.");
        }

        // The designations of the catalogue do not travel, and neither do titles
        // and objectives; a withheld type and an untyped strategy leave nothing at
        // all, not even a count — the domain reads as one with no strategies.
        $this->assertStringNotContainsString('Apoio psicopedagógico', $sent);
        $this->assertStringNotContainsString('sem designação enviada', $sent);
        $this->assertStringContainsString('Nenhuma estratégia anterior registada neste domínio.', $sent);
        $this->assertStringContainsString('[nome removido]', $sent);
        $this->assertStringContainsString('Apoiar o [nome removido] e o [nome removido] na leitura', $sent);
        // A bare part is removed, never turned into a pseudonym that would come back as a full name.
        $this->assertStringNotContainsString('Aluno B', $sent);

        // A special-category objective is refused before any request exists.
        $refused = $this->engine(null);
        $before = AiUsageEvent::withoutGlobalScope('organization')->count();

        $this->actingAs($this->teacher)->from($url)->post($url, [
            'domain_id' => $domainId,
            'purpose' => 'improvement',
            'teacher_objective' => 'O aluno foi diagnosticado com PHDA e precisa de estratégias.',
        ])->assertSessionHasErrors('teacher_objective');

        $this->assertSame([], $refused->received);
        $this->assertSame($before, AiUsageEvent::withoutGlobalScope('organization')->count());
    }

    // ----------------------------------------------------- 6. report_section_rewrite

    #[Test]
    public function report_rewrite_protects_names_returns_them_and_refuses_special_categories(): void
    {
        $report = $this->report();
        $section = $this->sectionWith(
            $report,
            'O Rui e a Ana ajudaram o Zé, e a Beatriz falou com o Sr. Teixeira às 14h30 no segundo período.',
        );

        $engine = $this->engine(null);
        $engine->willReturnUsing(fn (AiTextRequest $request): string => $request->content.' Assim termina.');

        $this->actingAs($this->teacher)
            ->from("/reports/{$report->ulid}")
            ->post("/reports/{$report->ulid}/seccoes/{$section->ulid}/aperfeicoar", ['mode' => 'clearer'])
            ->assertRedirect();

        $sent = $this->sent($engine);

        $this->assertNoStudentNames($sent);
        foreach (['Beatriz', 'Teixeira'] as $name) {
            $this->assertWordAbsent($name, $sent);
        }
        $this->assertDoesNotMatchRegularExpression('/\d/u', $this->contentOf($engine));

        // They come back, reposted by the markers, in the suggestion the teacher reads.
        $suggestion = session('rewrite');
        $this->assertIsArray($suggestion);
        $this->assertStringContainsString('Beatriz', (string) $suggestion['text']);
        $this->assertStringContainsString('Teixeira', (string) $suggestion['text']);
        $this->assertStringNotContainsString('Aluno ', (string) $suggestion['text']);

        $refusedSection = $this->sectionWith($report, 'A Beatriz foi diagnosticada com PHDA este ano.', SectionKey::OverallAssessment);
        $refused = $this->engine(null);
        $before = AiUsageEvent::withoutGlobalScope('organization')->count();

        $this->actingAs($this->teacher)
            ->from("/reports/{$report->ulid}")
            ->post("/reports/{$report->ulid}/seccoes/{$refusedSection->ulid}/aperfeicoar", ['mode' => 'clearer'])
            ->assertRedirect()
            ->assertSessionHas('rewriteError', fn (array $error): bool => str_contains($error['message'], 'não é enviada à IA'));

        $this->assertSame([], $refused->received);
        $this->assertSame($before, AiUsageEvent::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function the_report_rewrite_returns_bare_parts_exactly_as_written_and_replaces_a_transferred_pupil(): void
    {
        $this->asTenant(fn () => $this->enrollment(3)->update(['status' => EnrollmentStatus::TransferredOut]));

        $report = $this->report();
        $section = $this->sectionWith($report, 'A Maria ajudou o Rui. Luz natural entrou na sala. Zé Maria Pinto saiu da turma.');

        $engine = $this->engine(null);
        $engine->willReturnUsing(fn (AiTextRequest $request): string => $request->content.' Assim termina.');

        $this->actingAs($this->teacher)
            ->from("/reports/{$report->ulid}")
            ->post("/reports/{$report->ulid}/seccoes/{$section->ulid}/aperfeicoar", ['mode' => 'clearer'])
            ->assertRedirect();

        $sent = $this->sent($engine);
        $this->assertNoStudentNames($sent);
        // The transferred pupil's full name is a pseudonym; the bare parts are markers.
        $this->assertStringContainsString('Aluno', $this->contentOf($engine));

        $suggestion = session('rewrite');
        $this->assertIsArray($suggestion);
        $this->assertSame(
            'A Maria ajudou o Rui. Luz natural entrou na sala. Zé Maria Pinto saiu da turma. Assim termina.',
            $suggestion['text'],
        );
    }

    // ------------------------------------------------ 7. evidence_description_rewrite

    #[Test]
    public function incident_rewrite_protects_names_returns_them_and_refuses_special_categories(): void
    {
        $class = $this->schoolClass();

        // A pupil who has left is still a name the teacher may write.
        $this->asTenant(fn () => $this->enrollment(3)->update(['status' => EnrollmentStatus::TransferredOut]));

        $engine = $this->engine(null);
        $engine->willReturnUsing(fn (AiTextRequest $request): string => $request->content.' Assim termina.');

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/records")
            ->post("/classes/{$class->ulid}/records/aperfeicoar-descricao", [
                'kind' => 'incident',
                'description' => 'O Zé empurrou a Ana e o Rui. A Beatriz chamou o Sr. Teixeira às 14h30 no segundo período.',
            ])->assertRedirect();

        $sent = $this->sent($engine);

        $this->assertNoStudentNames($sent);
        foreach (['Beatriz', 'Teixeira'] as $name) {
            $this->assertWordAbsent($name, $sent);
        }
        $this->assertDoesNotMatchRegularExpression('/\d/u', $this->contentOf($engine));

        $suggestion = session('incidentRewrite');
        $this->assertIsArray($suggestion);
        $this->assertStringContainsString('Beatriz', (string) $suggestion['text']);
        $this->assertStringContainsString('Teixeira', (string) $suggestion['text']);

        $refused = $this->engine(null);
        $before = AiUsageEvent::withoutGlobalScope('organization')->count();

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/records")
            ->post("/classes/{$class->ulid}/records/aperfeicoar-descricao", [
                'kind' => 'incident',
                'description' => 'O aluno foi diagnosticado com PHDA e tomou medicação na escola.',
            ])->assertSessionHasErrors('description');

        $this->assertSame([], $refused->received);
        $this->assertSame($before, AiUsageEvent::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function the_incident_rewrite_returns_bare_parts_exactly_as_written(): void
    {
        $class = $this->schoolClass();

        $engine = $this->engine(null);
        $engine->willReturnUsing(fn (AiTextRequest $request): string => $request->content.' Assim termina.');

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/records")
            ->post("/classes/{$class->ulid}/records/aperfeicoar-descricao", [
                'kind' => 'incident',
                'description' => 'A Maria empurrou o Rui. Luz natural entrou na sala.',
            ])->assertRedirect();

        $this->assertNoStudentNames($this->sent($engine));

        $suggestion = session('incidentRewrite');
        $this->assertIsArray($suggestion);
        $this->assertSame('A Maria empurrou o Rui. Luz natural entrou na sala. Assim termina.', $suggestion['text']);
    }

    // ------------------------------------------ 9 and 10. the two admin diagnostics

    #[Test]
    public function admin_diagnostics_send_fixed_application_text_only(): void
    {
        $this->dirtyUpTheFixture();

        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        foreach (['/admin/ai/test', '/admin/ai/probe'] as $url) {
            $engine = $this->engine('OK');

            $this->actingAs($admin)->post($url);

            $sent = $this->sent($engine);

            $this->assertNoStudentNames($sent);
            $this->assertNoIdentifiers($sent);
            $this->assertWordAbsent('Beatriz', $sent);
        }
    }

    // ---------------------------------------- a name marker has to come back intact

    #[Test]
    public function a_rewrite_that_loses_a_name_marker_is_refused_in_both_rewrite_flows(): void
    {
        $dropMarkers = fn (AiTextRequest $request): string => (string) preg_replace('/\[\[F[A-Z]+\]\]\s?/u', '', $request->content);

        $report = $this->report();
        $section = $this->sectionWith($report, 'A Beatriz falou com o Sr. Teixeira na reunião.');
        $this->engine(null)->willReturnUsing($dropMarkers);

        $this->actingAs($this->teacher)
            ->from("/reports/{$report->ulid}")
            ->post("/reports/{$report->ulid}/seccoes/{$section->ulid}/aperfeicoar", ['mode' => 'clearer']);

        $suggestion = session('rewrite');
        $this->assertIsArray($suggestion);
        $this->assertNull($suggestion['text']);

        $class = $this->schoolClass();
        $this->engine(null)->willReturnUsing($dropMarkers);

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/records")
            ->post("/classes/{$class->ulid}/records/aperfeicoar-descricao", [
                'kind' => 'incident',
                'description' => 'A Beatriz chamou o Sr. Teixeira.',
            ]);

        $suggestion = session('incidentRewrite');
        $this->assertIsArray($suggestion);
        $this->assertNull($suggestion['text']);
    }
    // --------------------------------------------------------------- helpers

    /** Distinctive words of the free text planted in records and interventions. */
    private const FREE_TEXT_MARKERS = [
        'Tutoria silenciosa', 'Compensar as faltas', 'Diagnóstico em curso', 'saúde escolar',
        'consultas de neurologia', 'acompanhamento médico', 'Rua das Flores', 'Revisão sigilosa',
    ];

    private function nameThePupils(): void
    {
        $this->asTenant(function (): void {
            foreach ([1 => 'Ana Sá', 2 => 'Rui Luz Costa', 3 => 'Zé Maria Pinto'] as $number => $name) {
                $identity = $this->enrollment($number)->student->identity;
                $identity->update(['display_name' => $name, 'school_number' => self::PROCESS_NUMBER.$number]);
            }
        });
    }

    /** Free text in every place a teacher can put it, about the named pupils. */
    private function dirtyUpTheFixture(): void
    {
        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $enrollment = $this->enrollment(1);
            $domain = $this->domainId();

            EvidenceRecord::create([
                'class_id' => $class->getKey(),
                'enrollment_id' => $enrollment->getKey(),
                'kind' => EvidenceKind::Difficulty,
                'occurred_at' => now()->subDays(3)->toDateString(),
                'description' => 'A Ana Sá tem acompanhamento médico e a mãe, em 912345678 ou ana@escola.test, pediu reunião. Rua das Flores 12, 2400-123.',
                'created_by' => $this->teacher->getKey(),
            ]);

            $base = [
                'class_id' => $class->getKey(),
                'enrollment_id' => $enrollment->getKey(),
                'target_type' => 'student',
                'purpose' => 'recovery',
                'domain_relation' => 'specific',
                'domain_id' => $domain,
                'status' => 'in_progress',
                'started_on' => now()->subMonth()->toDateString(),
                'created_by' => $this->teacher->getKey(),
            ];

            // Catalogue-typed, with free text everywhere else.
            Intervention::create([
                ...$base,
                'intervention_type' => 'psychopedagogical_support',
                'title' => 'Tutoria silenciosa do Rui',
                'strategy_label' => 'Tutoria silenciosa do Rui',
                'motive_label' => 'Relatório da saúde escolar sobre a Ana Sá.',
                'objective' => 'Compensar as faltas por consultas de neurologia; a mãe (912345678) acompanha o Zé.',
                'description' => 'Diagnóstico em curso. Contacto: ana@escola.test.',
            ]);

            // Without a catalogue type: only counted.
            Intervention::create([
                ...$base,
                'intervention_type' => null,
                'title' => 'Revisão sigilosa da Luz',
                'strategy_label' => 'Revisão sigilosa da Luz',
                'objective' => 'Compensar as faltas por consultas de neurologia.',
            ]);
        });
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

    /** The help assistant is composed into no plan; a pilot gets it by override. */
    private function grantHelpAssistant(): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            [
                'organization_id' => $this->organization->getKey(),
                'module_id' => Module::where('key', AiCapability::HelpAssistant->value)->firstOrFail()->getKey(),
            ],
            ['enabled' => true],
        );

        app(Entitlements::class)->flush();
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function enrollment(int $classNumber): Enrollment
    {
        return $this->asTenant(
            fn (): Enrollment => $this->schoolClass()->enrollments()->where('class_number', $classNumber)->firstOrFail(),
        );
    }

    private function domainId(): int
    {
        return $this->asTenant(function (): int {
            $progress = app(BuildStudentProgress::class)->for($this->schoolClass(), $this->enrollment(1));

            return (int) $progress['domains']['rows'][0]['domain_id'];
        });
    }

    private function report(): Report
    {
        return $this->asTenant(function (): Report {
            $period = $this->schoolClass()->academicYear->periods()->orderBy('sequence')->firstOrFail();

            return app(CreateReport::class)->forClass(class: $this->schoolClass(), author: $this->teacher, period: $period);
        });
    }

    private function sectionWith(Report $report, string $body, SectionKey $key = SectionKey::OverallAssessment): ReportSection
    {
        return $this->asTenant(function () use ($report, $body, $key): ReportSection {
            $section = $report->sections()->where('key', $key->value)->firstOrFail();
            $section->update(['body' => $body]);

            return $section->fresh();
        });
    }

    private function engine(?string $answer): FakeAiTextProvider
    {
        $engine = new FakeAiTextProvider('modelo-de-teste');
        if ($answer !== null) {
            $engine->willReturn($answer);
        }
        $this->app->instance(FakeAiTextProvider::class, $engine);

        return $engine;
    }

    /** The whole text that went on the wire: instruction and content. */
    private function sent(FakeAiTextProvider $engine): string
    {
        $request = $engine->lastRequest();
        $this->assertNotNull($request, 'The flow never reached the engine.');

        return $request->instruction."\n".$request->content;
    }

    private function sixBlockAnswer(): string
    {
        return implode("\n", [
            'SINTESE: Os resultados deste período mostram um desempenho globalmente positivo.',
            'PADROES: - Os resultados concentram-se nos níveis intermédios.',
            'FORTES: - A Leitura reúne evidência consistente.',
            'POSITIVOS: - A Leitura reúne evidência consistente.',
            'ATENCAO: - A Escrita apresenta maior dispersão entre alunos.',
            'MUDOU: - Não existe período anterior comparável.',
            'SUGESTOES: - Pode ser útil considerar tarefas de escrita mais frequentes.',
            'PROXIMO: - Pode ser útil verificar com o aluno o que sente na escrita.',
            'CAUTELAS: - Alguns resultados assentam apenas em parte dos elementos previstos.',
        ]);
    }

    /** The content half only — the instruction legitimately contains digits. */
    private function contentOf(FakeAiTextProvider $engine): string
    {
        return (string) $engine->lastRequest()?->content;
    }

    /** Whole-word, case-sensitive: «Ana» is not found inside «Analisar». */
    private function assertWordAbsent(string $word, string $sent, ?string $message = null): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/u',
            $sent,
            $message ?? "«{$word}» reached the engine.",
        );
    }

    private function assertNoStudentNames(string $sent): void
    {
        foreach (self::STUDENT_NAME_PARTS as $part) {
            $this->assertWordAbsent($part, $sent, "«{$part}» — part of a pupil's name — reached the engine.");
        }
    }

    private function assertNoIdentifiers(string $sent): void
    {
        $this->assertStringNotContainsString(self::PROCESS_NUMBER, $sent, 'A process number reached the engine.');
        $this->assertStringNotContainsString('Rua das Flores', $sent);
        $this->assertDoesNotMatchRegularExpression('/\b[0-7][0-9ABCDEFGHJKMNPQRSTVWXYZ]{25}\b/', $sent, 'A ULID reached the engine.');
        $this->assertDoesNotMatchRegularExpression('/\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/i', $sent, 'A UUID reached the engine.');
        $this->assertDoesNotMatchRegularExpression('/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.[a-z]{2,}/iu', $sent, 'An e-mail address reached the engine.');
        $this->assertDoesNotMatchRegularExpression('/\b9\d{8}\b|\b\d{9}\b/', $sent, 'A telephone number reached the engine.');
        $this->assertDoesNotMatchRegularExpression('/\b\d{6,}\b/', $sent, 'A long number reached the engine.');
        $this->assertDoesNotMatchRegularExpression('/\b(?:n\.\s*[ºo°]|n[º°]|n[uú]mero)\s*:?\s*\d+/iu', $sent, 'A class or record number reached the engine.');
    }
}

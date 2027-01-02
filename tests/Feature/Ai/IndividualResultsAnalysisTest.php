<?php

namespace Tests\Feature\Ai;

use App\Actions\InternalDemo\InternalDemoScenario;
use App\Actions\InternalDemo\ProvisionInternalDemoAccount;
use App\Models\AiUsageEvent;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\EvaluationSheetExport;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Progress\Ai\Results\AnalysisPurpose;
use App\Services\Progress\Ai\Results\BuildClassReference;
use App\Services\Progress\Ai\Results\BuildResultsEvidence;
use App\Services\Progress\Ai\Results\IndividualResultsAnalyst;
use App\Services\Progress\Ai\Results\IndividualResultsPrompt;
use App\Services\Progress\Ai\Results\ResultsEvidence;
use App\Services\Progress\Ai\Results\StructuredAnswerParser;
use App\Services\Progress\Ai\Results\SuggestionGuard;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * «Analisar evolução com IA», end to end: who may reach it, what leaves, how far
 * the evidence may be read, and that nothing is written. The engine is the fake
 * one and every student is fictitious.
 */
class IndividualResultsAnalysisTest extends TestCase
{
    use RefreshDatabase, SubscribesOrganizations;

    private const ANSWER = '{"sintese":[{"modelo":"convem_confirmar","sujeito":"Resultado global","fact_ids":["F1"]}]}';

    private Organization $demo;

    private User $demoUser;

    private FakeAiTextProvider $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-31 10:00:00', 'Europe/Lisbon'));
        config(['lapis.ai.driver' => 'fake', 'lapis.ai.model' => 'fake-model']);
        $this->engine = app(FakeAiTextProvider::class);

        $operator = User::factory()->create(['email' => 'operadora-ficticia@example.test']);
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(ProvisionInternalDemoAccount::class)->apply($operator);

        $this->demo = Organization::query()->where('is_internal_demo', true)->sole();
        $this->demoUser = $this->demo->owner ?? $this->fail('Sem conta de demonstração.');
    }

    // ------------------------------------------------------------------ quem

    #[Test]
    public function no_other_organization_sees_it_or_can_call_it_even_with_the_switch_on(): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->seed(EntitlementsSeeder::class);
        $organization = $teacher->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'institutional');

        $this->assertTrue(app(AiFeatureSwitches::class)->isOn(AiUseCase::IndividualResultsAnalysis), 'O interruptor está ligado neste teste.');

        [$class, $enrollment] = $this->in($organization, function (): array {
            $class = SchoolClass::query()->where('label', '7.º A')->sole();

            return [$class, $class->enrollments()->where('class_number', 1)->sole()];
        });

        $this->actingAs($teacher)
            ->get(route('student-progress.student', ['class' => $class->ulid, 'enrollment' => $enrollment->ulid]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('individualAnalysis'));

        $this->actingAs($teacher)
            ->post(route('student-progress.analyse-results', ['class' => $class->ulid, 'enrollment' => $enrollment->ulid]))
            ->assertSessionHas('aiResultsError')
            ->assertSessionMissing('aiResults');

        $this->assertNull($this->engine->lastRequest());
        $this->assertSame('excluded', $this->in($organization, fn () => app(IndividualResultsAnalyst::class)->unavailableReason($class)));
    }

    #[Test]
    public function the_demonstration_organization_gets_a_reading_with_the_names_put_back(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $this->engine->willReturn((string) json_encode([
            'sintese' => [['modelo' => 'progresso_consistente', 'sujeito' => 'Resultado global', 'fact_ids' => ['F4']]],
            'progressos' => [['modelo' => 'progresso_consistente', 'sujeito' => 'Resultado global', 'fact_ids' => ['F4']], ['modelo' => 'progresso_consistente', 'sujeito' => 'Domínio 99', 'fact_ids' => ['F4']]],
            'estrategias' => [['sujeito' => 'Resultado global', 'fact_ids' => ['F1'], 'objetivo' => 'Consolidar o trabalho feito.', 'atividade' => 'Propor 2 problemas curtos por quinzena.']],
        ]));

        $this->actingAs($this->demoUser)
            ->get($this->page($class, $enrollment))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('individualAnalysis.available', true)->etc());

        $response = $this->actingAs($this->demoUser)->post($this->action($class, $enrollment));
        $response->assertSessionHas('aiResults');
        $result = session('aiResults');

        $this->assertTrue($result['ai_generated']);
        // «Em que progride» keeps its line even when the synthesis says it too.
        $this->assertSame(['sintese', 'progressos'], array_column($result['analysis']['sections'], 'key'));
        $this->assertSame(
            // The whole comparable line, not the step that was cited.
            'Resultado global: progresso consistente: subiu nos 2 últimos momentos e passou do nível 2 para o nível 3: 43,0 % → 60,6 % (mais 17,6 pontos).',
            $result['analysis']['sections'][0]['lines'][0]['text'],
        );
        // The figure is the whole line's, so the basis is its three results, both steps and every element.
        $facts = $result['analysis']['sections'][0]['lines'][0]['facts'];
        $this->assertCount(5, $facts);
        $this->assertContains('F4', $facts);
        $sources = collect($result['evidence']['groups'])->flatMap(fn (array $group): array => $group['facts'])
            ->whereIn('id', $facts)->flatMap(fn (array $fact): array => $fact['sources'])->unique();
        $this->assertCount(3, $sources);
        $this->assertSame(1, $result['analysis']['withheld']);
        $this->assertCount(1, $result['analysis']['strategies']);
        $this->assertSame('Análise pedagógica geral', $result['purpose']);
        $this->assertNotEmpty($result['evidence']['limitations']);
        $this->assertSame(1, AiUsageEvent::query()->where('use_case', AiUseCase::IndividualResultsAnalysis->value)->where('status', 'succeeded')->count());
    }

    #[Test]
    public function switched_off_it_says_so_and_sends_nothing(): void
    {
        $this->app->bind(AiFeatureSwitches::class, AiFeatureSwitches::class);
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);

        $this->assertSame('off', $this->in($this->demo, fn () => app(IndividualResultsAnalyst::class)->unavailableReason($class)));

        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment))->assertSessionHas('aiResultsError');
        $this->assertNull($this->engine->lastRequest());
    }

    #[Test]
    public function a_support_class_of_the_demonstration_organization_stays_excluded(): void
    {
        $class = $this->in($this->demo, fn () => SchoolClass::query()->where('is_support_class', true)->firstOrFail());
        $enrollment = $this->in($this->demo, fn () => $class->enrollments()->firstOrFail());

        $this->actingAs($this->demoUser)->get($this->page($class, $enrollment))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('individualAnalysis'));
        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment))->assertSessionHas('aiResultsError');
        $this->assertNull($this->engine->lastRequest());
    }

    #[Test]
    public function the_follow_up_synthesis_stays_closed(): void
    {
        $this->assertSame('awaiting_legal_validation', AiUseCase::FollowupSynthesis->exclusion());
        $this->assertFalse(AiUseCase::FollowupSynthesis->isSwitchable());
    }

    // ------------------------------------------------------------------ o que sai

    #[Test]
    public function the_request_names_nobody_and_carries_no_teacher_text_or_follow_up_data(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 3);
        $this->engine->willReturn(self::ANSWER);

        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment), ['with_class' => false]);

        $request = $this->engine->lastRequest();
        $this->assertNotNull($request);
        $sent = $request->content;

        foreach ([
            'Fictíci', 'demonstração', 'Demonstração', '8.º A', 'Docente', $class->ulid, $enrollment->ulid, '@',
            'Intercalar', 'Semestre', 'Pitágoras', 'Equações', 'Potências', 'Teste 1',
            'Aluno A', 'Média da turma', 'egisto', 'ntervenç', 'medidas', 'utoavaliação', 'lassificação decidida',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $sent, $forbidden);
        }

        // No internal code in English travels.
        $this->assertDoesNotMatchRegularExpression('/\b(up|down|flat|partial|none|above|below|same|complete)\b/u', $sent);

        // The facts did.
        foreach (['Resultado global no Momento 1', 'Resultado global no Momento 3', 'Aprendizagem 1', 'Elemento 3', 'Números e Operações'] as $expected) {
            $this->assertStringContainsString($expected, $sent, $expected);
        }

        $this->assertSame(IndividualResultsPrompt::text(), $request->instruction);
        $this->assertLessThan((int) config('lapis.ai.max_characters'), mb_strlen($sent));
    }

    #[Test]
    public function reading_and_asking_write_nothing_but_the_meter_the_budget_and_the_trail(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 2);
        $this->engine->willReturn(self::ANSWER);
        $this->actingAs($this->demoUser)->get($this->page($class, $enrollment))->assertOk();

        $before = $this->snapshot();
        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment), ['with_class' => true])->assertSessionHas('aiResults');

        $this->assertSame($before, $this->snapshot());
    }

    // ------------------------------------------------------------------ níveis de evidência

    #[Test]
    public function the_reading_reaches_as_far_as_the_students_own_evidence(): void
    {
        $rising = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $this->assertTrue($rising->allowsTrend());
        $this->assertContains('Resultado global: subida consistente dos resultados por momento, ao longo de 3 momentos comparáveis.', $rising->facts);

        $falling = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 2);
        $this->assertContains('Resultado global: descida consistente dos resultados por momento, ao longo de 3 momentos comparáveis.', $falling->facts);

        $uneven = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 3);
        $this->assertStringContainsString('o mais alto é Números e Operações', implode(' ', $uneven->facts));
        $this->assertStringContainsString('Geometria e Medida: abaixo do nível positivo em 3 momentos seguidos.', implode(' ', $uneven->facts));

        // Entered late: one element, described and nothing more.
        $late = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 4);
        $this->assertSame(1, $late->elementsWithResult);
        $this->assertFalse($late->allowsProgress());
        $this->assertStringContainsString('não se aplicam', implode(' ', $late->limitations));

        // An absence is a gap, never a zero.
        $incomplete = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 5);
        $this->assertStringContainsString(', Momento 2; domínios: Números e Operações, Álgebra, Geometria e Medida): faltou.', implode(' ', $incomplete->facts));
        $this->assertStringContainsString('Elementos a que o aluno faltou: 1.', implode(' ', $incomplete->limitations));
        $this->assertStringNotContainsString(' 0,0 %', implode(' ', $incomplete->facts));

        // One student in the class: no minimum of classmates.
        $alone = $this->evidence(InternalDemoScenario::SINGLE_CLASS, 1);
        $this->assertTrue($alone->hasEvidence());
        $this->assertFalse($alone->allowsProgress());

        // A small class, and the student who follows another subject has nothing to read.
        $this->assertTrue($this->evidence(InternalDemoScenario::SMALL_CLASS, 1)->hasEvidence());
        $this->assertFalse($this->evidence(InternalDemoScenario::SMALL_CLASS, InternalDemoScenario::PLNM_POSITION)->hasEvidence());
    }

    #[Test]
    public function without_any_result_nothing_is_asked(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::SMALL_CLASS, InternalDemoScenario::PLNM_POSITION);

        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment))->assertSessionHas('aiResultsError');
        $this->assertNull($this->engine->lastRequest());
    }

    // ------------------------------------------------------------------ o que o professor escolhe

    #[Test]
    public function a_chosen_period_is_read_with_everything_it_contains(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);

        [$period, $domains] = $this->in($this->demo, function () use ($class): array {
            $options = app(BuildResultsEvidence::class)->options($class);

            return [$options['periods'][0]['ulid'], array_column($options['domains'], 'ulid', 'name')];
        });
        $read = fn (?string $chosen, array $only = []): ResultsEvidence => $this->in(
            $this->demo,
            fn (): ResultsEvidence => app(BuildResultsEvidence::class)->for($class, $enrollment, $chosen, $only),
        );

        // The period holds its kept moments and every element applied in it.
        $chosen = $read($period);
        $this->assertCount(3, $chosen->elements);
        $this->assertSame(3, $chosen->comparableMoments);
        $this->assertSame($read(null)->facts, $chosen->facts);
        $this->assertStringContainsString('Elemento 1 (Teste global, Momento 1;', implode(' ', $chosen->facts));
        $this->assertStringContainsString('Elemento 3 (Teste global, Momento 3;', implode(' ', $chosen->facts));

        $facts = implode(' ', $read(null, [$domains['Álgebra']])->facts);
        $this->assertStringContainsString('Álgebra no Momento 1', $facts);
        $this->assertStringNotContainsString('Geometria e Medida no Momento 1', $facts);
        $this->assertStringNotContainsString('o mais alto é', $facts);
    }

    /** @return array<string, array{string}> */
    public static function statusesTheEngineDoesNotRead(): array
    {
        return ['a draft' => ['draft'], 'a cancelled element' => ['cancelled']];
    }

    #[Test]
    #[DataProvider('statusesTheEngineDoesNotRead')]
    public function an_element_the_engine_does_not_read_is_not_evidence(string $status): void
    {
        [$class] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        DB::table('instruments')->where('class_id', $class->id)->where('title', 'like', 'Teste 3%')->update(['status' => $status]);

        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);

        $this->assertCount(2, $evidence->elements);
        $this->assertStringNotContainsString('Teste 3', implode(' ', $evidence->references));
        // Three learnings per element that is read: the third element gives none.
        $this->assertStringContainsString('Aprendizagem 6 ', implode(' ', $evidence->facts));
        $this->assertStringNotContainsString('Aprendizagem 7 ', implode(' ', $evidence->facts));
    }

    #[Test]
    public function an_absence_counted_as_zero_is_still_said_as_an_absence(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        DB::table('assessment_profile_versions')->where('id', $class->assessment_profile_version_id)->update(['absence_mode' => 'zero_all']);
        DB::table('student_item_scores')->where('enrollment_id', $enrollment->id)
            ->update(['result_state' => 'absent', 'points_earned' => null, 'state_reason' => 'Faltou.']);

        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $facts = implode(' ', $evidence->facts);

        // The two kept moments are photographs and keep what they showed; the live period says «faltou».
        $this->assertStringContainsString('Resultado global no Momento 3: faltou.', $facts);
        $this->assertStringContainsString('Elemento 1 (Teste global, Momento 1; domínios: Números e Operações, Álgebra, Geometria e Medida): faltou.', $facts);

        foreach ([' 0,0 %', 'desceu', 'para o Momento 3'] as $performance) {
            $this->assertStringNotContainsString($performance, $facts, $performance);
        }

        $this->assertSame(0, $evidence->elementsWithResult);
        $this->assertStringContainsString('No Momento 3 o aluno faltou', implode(' ', $evidence->limitations));
    }

    #[Test]
    public function a_diagnosis_does_not_count_as_a_learning(): void
    {
        [$class] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        DB::table('instruments')->where('class_id', $class->id)->where('title', 'like', 'Teste 1%')
            ->update(['purpose' => 'diagnostic', 'counts_toward_classification' => false]);

        $facts = implode(' ', $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1)->facts);

        $this->assertStringContainsString('Aprendizagem 6 ', $facts);
        $this->assertStringNotContainsString('Aprendizagem 7 ', $facts);
        $this->assertDoesNotMatchRegularExpression('/Aprendizagem \d+ \(Elemento 1;/u', $facts);
    }

    // ------------------------------------------------------------------ evidências

    #[Test]
    public function the_same_designation_in_two_elements_is_never_joined(): void
    {
        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $screen = $evidence->forScreen();

        $this->assertCount(9, $evidence->table['learnings']);

        foreach ($evidence->table['learnings'] as $learning) {
            $this->assertSame(1, $learning['questions']);
            $this->assertTrue($learning['same_name_elsewhere']);
            $this->assertSame('limited', $learning['level']);
        }

        $this->assertStringContainsString('não está confirmado que sejam a mesma aprendizagem', implode(' ', $screen['limitations']));
        $this->assertSame('«Potências e raízes» (em «Teste 1 – Evolução (demonstração)»)', $evidence->reveal('Aprendizagem 1'));
    }

    #[Test]
    public function labels_written_by_an_import_are_not_learnings(): void
    {
        [$class] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $items = DB::table('instrument_items')
            ->whereIn('instrument_id', DB::table('instruments')->where('class_id', $class->id)->pluck('id'))
            ->orderBy('id')->pluck('id')->all();

        foreach (['Item 1', 'Resultado global', 'Grupo I', 'Q3', '1.2', 'a)'] as $position => $label) {
            DB::table('instrument_items')->where('id', $items[$position])->update(['label' => $label]);
        }

        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);

        $this->assertCount(3, $evidence->table['learnings']);
        // The questions stay in the table, saying what they say.
        $this->assertSame('Item 1', $evidence->table['elements'][0]['questions'][0]['label']);
    }

    #[Test]
    public function the_teacher_chooses_the_learnings_and_is_told_the_others_stay_out(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $key = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1)->table['learnings'][4]['key'];
        $this->engine->willReturn(self::ANSWER);

        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment), ['learnings' => [$key]]);

        $sent = (string) $this->engine->lastRequest()?->content;
        $this->assertStringContainsString('Aprendizagem 1 (Elemento 2', $sent);
        $this->assertStringNotContainsString('Aprendizagem 2', $sent);
        $this->assertStringContainsString('O professor escolheu as aprendizagens', $sent);
        $this->assertStringNotContainsString($key, $sent);

        $screen = session('aiResults')['evidence'];
        $this->assertStringContainsString('1 de 9 aprendizagens', $screen['scope']);
        $this->assertCount(9, $screen['table']['learnings']);
        $this->assertCount(1, array_filter($screen['table']['learnings'], fn (array $learning): bool => $learning['sent']));
    }

    #[Test]
    public function each_fact_points_at_the_elements_it_was_read_from_with_both_dates(): void
    {
        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);
        [$first, $second, $third] = array_column($evidence->table['elements'], 'ulid');
        $sourcesOf = function (string $start) use ($evidence): array {
            foreach ($evidence->facts as $id => $fact) {
                if (str_starts_with($fact, $start)) {
                    return $evidence->sources[$id] ?? [];
                }
            }

            $this->fail('Sem facto: '.$start);
        };

        $this->assertSame([$first], $sourcesOf('Resultado global no Momento 1:'));
        $this->assertSame([$first, $second], $sourcesOf('Resultado global: do Momento 1 para o Momento 2'));
        $this->assertSame([$third], $sourcesOf('Elemento 3 '));
        $this->assertSame([$second], $sourcesOf('Aprendizagem 4 '));

        $element = $evidence->table['elements'][0];
        $this->assertSame(route('instruments.show', ['instrument' => $first]), $element['url']);
        $this->assertNotNull($element['saved_on']);
        $this->assertNotSame($element['applied_on'], $element['saved_on']);
        $this->assertCount(3, $element['questions']);
        // Below on the first day and positive on the others: not yet a settled reading.
        $this->assertSame('to_confirm', collect($evidence->table['domains'])->firstWhere('name', 'Números e Operações')['level']);
    }

    #[Test]
    public function results_that_go_up_and_down_are_never_told_as_continuous_progress(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        // 40, 80 and 65 in a hundred, element by element.
        foreach (['Teste 1%' => [16, 12, 12], 'Teste 2%' => [32, 24, 24], 'Teste 3%' => [26, 20, 19]] as $title => $marks) {
            $instrument = DB::table('instruments')->where('class_id', $class->id)->where('title', 'like', $title)->value('id');

            foreach (DB::table('instrument_items')->where('instrument_id', $instrument)->orderBy('sequence')->pluck('id') as $position => $item) {
                DB::table('student_item_scores')->where('instrument_item_id', $item)->where('enrollment_id', $enrollment->id)
                    ->update(['points_earned' => $marks[$position]]);
            }
        }

        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);

        $this->assertTrue($evidence->oscillates);
        $this->assertStringContainsString('não mostram uma progressão contínua', implode(' ', $evidence->limitations));

        // No sentence about the student is the engine's; what remains free is a suggestion, and
        // none of these gets through it either.
        foreach ([
            'Há uma progressão contínua ao longo dos elementos.',
            'Manter a progressão constante do aluno.',
            'Dar seguimento à melhoria progressiva e sustentada.',
            'Não há dúvida de uma progressão contínua.',
            'Aproveitar o progresso contínuo.',
            'Apoiar o crescimento constante.',
            'Como tem melhorado sempre, avançar.',
        ] as $sentence) {
            $this->assertFalse(SuggestionGuard::allows($sentence), $sentence);
        }

        $this->assertTrue($evidence->namesAnUnknownReference('Trabalhar o Domínio 2.'));
        $this->assertFalse($evidence->namesAnUnknownReference('Trabalhar o Momento 2.'));
    }

    #[Test]
    public function a_domain_that_only_goes_one_way_is_never_said_to_oscillate(): void
    {
        // Geometria only goes down and Números only goes up, each inside one level of the scale
        // (a repeated sense): the elements as a whole go up and down, these two do not.
        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 3);

        $this->assertNotContains('Geometria e Medida', $evidence->oscillating);
        $this->assertNotContains('Números e Operações', $evidence->oscillating);

        foreach (['Números e Operações' => 'subiu', 'Geometria e Medida' => 'desceu'] as $subject => $sense) {
            $sentence = $this->movementSentence($evidence, 'sentido_repetido', $subject);

            $this->assertStringContainsString($sense.' nos 2 últimos momentos, sem mudar de nível', $sentence);
            $this->assertStringNotContainsString('oscila', $sentence);
        }
    }

    #[Test]
    public function a_movement_covers_the_whole_comparable_line_whatever_step_is_cited(): void
    {
        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 2);

        foreach (['first', 'last'] as $cited) {
            $sentence = $this->movementSentence($evidence, 'regressao', 'Álgebra', $cited);

            $this->assertStringContainsString('86,6 % → 65,5 % (menos 21,1 pontos)', $sentence, $cited);
        }
    }

    /** The sentence the application writes for a movement of a subject, citing one of its steps. */
    private function movementSentence(ResultsEvidence $evidence, string $template, string $subject, string $cited = 'last'): string
    {
        $steps = array_keys(array_filter($evidence->meta, fn (array $fact): bool => $fact['subject'] === $subject
            && $fact['kind'] === 'movement' && $fact['direction'] !== 'flat'));
        $this->assertNotEmpty($steps, $subject);
        $parsed = StructuredAnswerParser::parse((string) json_encode([
            'consolidar' => $template === 'regressao' ? [['modelo' => $template, 'sujeito' => $subject, 'fact_ids' => [$cited === 'first' ? $steps[0] : end($steps)]]] : [],
            'progressos' => $template === 'progresso_consistente' ? [['modelo' => $template, 'sujeito' => $subject, 'fact_ids' => [end($steps)]]] : [],
            'sintese' => $template === 'sentido_repetido' ? [['modelo' => $template, 'sujeito' => $subject, 'fact_ids' => [end($steps)]]] : [],
        ]), $evidence);
        $this->assertNotNull($parsed, $subject);

        // The neutral sentence, with «Momento N» as the application builds it before putting names back.
        $screen = $parsed->toScreen(new ResultsEvidence($evidence->subject, $evidence->gradeLevel, $evidence->facts, [], [], [], 3, 3, oscillates: $evidence->oscillates, meta: $evidence->meta, oscillating: $evidence->oscillating));

        return $screen['sections'][0]['lines'][0]['text'];
    }

    #[Test]
    public function citing_the_first_step_still_rests_the_line_on_the_three_elements(): void
    {
        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 2);
        $steps = $evidence->movementFacts('Álgebra');
        $parsed = StructuredAnswerParser::parse((string) json_encode([
            'consolidar' => [['modelo' => 'regressao', 'sujeito' => 'Álgebra', 'fact_ids' => [$steps[0]]]],
        ]), $evidence);

        $this->assertNotNull($parsed);
        $facts = $parsed->toScreen($evidence)['sections'][0]['lines'][0]['facts'];
        $elements = array_unique(array_merge(...array_map(fn (string $id): array => $evidence->sources[$id] ?? [], $facts)));

        $this->assertCount(3, $elements);
    }

    #[Test]
    public function a_fall_with_a_pause_is_not_listed_as_a_line_with_no_direction(): void
    {
        // Geometria: 30 → 26,7 → 26,7.
        $facts = implode(' ', $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 3)->facts);

        $this->assertStringNotContainsString('Geometria e Medida: percurso variável', $facts);
        $this->assertStringContainsString('Geometria e Medida: abaixo do nível positivo', $facts);
    }

    /** The first test of a student who went 43 → 51 → 60,6 is not a difficulty of today. */
    #[Test]
    public function an_earlier_element_of_a_student_who_went_up_is_never_a_current_difficulty(): void
    {
        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $first = array_key_first(array_filter($evidence->meta, fn (array $fact): bool => $fact['subject'] === 'Elemento 1'));

        $this->assertSame('negative', $evidence->meta[$first]['side']);

        foreach (['dificuldade_atual' => 'mantem', 'convem_consolidar' => 'consolidar'] as $template => $section) {
            $parsed = StructuredAnswerParser::parse((string) json_encode([
                $section => [['modelo' => $template, 'sujeito' => 'Elemento 1', 'fact_ids' => [$first]]],
                'sintese' => [['modelo' => $template, 'sujeito' => 'Elemento 1', 'fact_ids' => [$first]]],
            ]), $evidence);

            $this->assertNull($parsed, $template);
        }
    }

    #[Test]
    public function asking_to_confirm_everything_gives_the_difficulties_and_nothing_else(): void
    {
        foreach ([2, 3] as $student) {
            $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, $student);
            $claims = [];

            foreach ($evidence->meta as $id => $fact) {
                if ($fact['kind'] === 'value') {
                    $claims[$fact['subject']] = ['modelo' => 'convem_confirmar', 'sujeito' => $fact['subject'], 'fact_ids' => [$id]];
                }
            }

            $parsed = StructuredAnswerParser::parse((string) json_encode(['consolidar' => array_values($claims)]), $evidence);
            $shown = array_values(array_unique(array_column($parsed?->sections['consolidar'] ?? [], 'subject')));
            $difficulties = array_values(array_filter(array_keys($claims), $evidence->inDifficulty(...)));

            $this->assertNotEmpty($difficulties);
            $this->assertEqualsCanonicalizing($difficulties, $shown, 'Todas as dificuldades, e só elas.');
        }
    }

    #[Test]
    public function two_choices_worded_alike_are_told_apart_and_a_key_of_another_selection_is_dropped(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $keys = array_column($this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1)->table['learnings'], 'key');
        $with = fn (array $chosen): ResultsEvidence => $this->in($this->demo, fn () => app(BuildResultsEvidence::class)->for($class, $enrollment, null, [], false, $chosen));

        $first = $with([$keys[0]]);
        $last = $with([$keys[8]]);
        $stale = $with(['01ZZZZZZZZZZZZZZZZZZZZZZZZ.abcdefabcdef']);

        $this->assertSame($first->scope, $last->scope);
        $this->assertNotSame($first->selection, $last->selection);
        $this->assertSame([], $stale->learningKeys);
        $this->assertStringContainsString('9 de 9 aprendizagens', $stale->scope);
        $this->assertStringNotContainsString('Não há questões com conteúdo', implode(' ', $stale->limitations));
        $this->assertStringNotContainsString('O professor escolheu', implode(' ', $stale->limitations));
    }

    #[Test]
    public function the_learnings_can_all_be_left_out_without_saying_there_are_none(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $this->engine->willReturn(self::ANSWER);

        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment), ['without_learnings' => true]);

        $sent = (string) $this->engine->lastRequest()?->content;
        $this->assertStringNotContainsString('Aprendizagem 1', $sent);
        $this->assertStringContainsString('deixou as aprendizagens de fora', $sent);
        $this->assertStringNotContainsString('Não há questões com conteúdo', $sent);
        $this->assertCount(9, session('aiResults')['evidence']['table']['learnings']);
    }

    #[Test]
    public function more_learnings_than_fit_are_refused_in_words(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $keys = array_map(fn (int $number): string => str_repeat('a', 26).'.'.str_pad((string) $number, 12, '0'), range(1, 31));

        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment), ['learnings' => $keys])
            ->assertSessionHasErrors(['learnings' => 'Escolha no máximo 30 aprendizagens.']);
        $this->assertNull($this->engine->lastRequest());
    }

    #[Test]
    public function the_same_domains_ticked_in_another_order_are_the_same_choice(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $ulids = $this->in($this->demo, fn () => array_column(app(BuildResultsEvidence::class)->options($class)['domains'], 'ulid'));
        $with = fn (array $domains): string => $this->in($this->demo, fn () => app(BuildResultsEvidence::class)->for($class, $enrollment, null, $domains)->selection);

        $this->assertSame($with($ulids), $with(array_reverse($ulids)));
    }

    #[Test]
    public function a_domain_that_was_not_chosen_is_not_judged_from_half_its_elements(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $algebra = $this->in($this->demo, fn () => array_column(app(BuildResultsEvidence::class)->options($class)['domains'], 'ulid', 'name')['Álgebra']);

        $evidence = $this->in($this->demo, fn () => app(BuildResultsEvidence::class)->for($class, $enrollment, null, [$algebra]));

        $this->assertSame(['Álgebra'], array_column($evidence->table['domains'], 'name'));
    }

    #[Test]
    public function a_diagnosis_is_never_cited_as_the_source_of_a_moment(): void
    {
        [$class] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $diagnosis = DB::table('instruments')->where('class_id', $class->id)->where('title', 'like', 'Teste 1%')->value('ulid');
        DB::table('instruments')->where('ulid', $diagnosis)->update(['purpose' => 'diagnostic', 'counts_toward_classification' => false]);

        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);

        foreach ($evidence->facts as $id => $fact) {
            if (! str_starts_with($fact, 'Elemento ') && ! str_starts_with($fact, 'Aprendizagem ')) {
                $this->assertNotContains($diagnosis, $evidence->sources[$id] ?? [], $fact);
            }
        }
    }

    #[Test]
    public function the_purpose_changes_the_wording_asked_for_and_never_the_facts(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $sent = [];

        foreach (AnalysisPurpose::cases() as $purpose) {
            $this->engine->willReturn(self::ANSWER);
            $this->actingAs($this->demoUser)->post($this->action($class, $enrollment), ['purpose' => $purpose->value])->assertSessionHas('aiResults');
            $content = (string) $this->engine->lastRequest()?->content;
            $this->assertStringContainsString($purpose->guidance(), $content);
            $sent[] = str_replace($purpose->guidance(), '', $content);
        }

        $this->assertCount(1, array_unique($sent));
        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment), ['purpose' => 'outra'])->assertSessionHasErrors('purpose');
    }

    // ------------------------------------------------------------------ quem pode pedir

    #[Test]
    public function an_observer_of_the_class_cannot_spend_a_request(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        DB::table('class_teachers')->where('class_id', $class->id)->update(['role' => 'observer']);

        $this->actingAs($this->demoUser)->get($this->page($class, $enrollment))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('individualAnalysis.available', false)
                ->where('individualAnalysis.reason', 'read_only')
                ->etc());
        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment))->assertForbidden();
        $this->assertNull($this->engine->lastRequest());
    }

    #[Test]
    public function an_archived_class_stays_readable_by_who_teaches_it(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        DB::table('classes')->where('id', $class->id)->update(['status' => 'archived']);
        $this->engine->willReturn(self::ANSWER);

        $this->actingAs($this->demoUser)->get($this->page($class, $enrollment))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('individualAnalysis.available', true)->etc());
        $this->actingAs($this->demoUser)->post($this->action($class, $enrollment))->assertSessionHas('aiResults');
    }

    #[Test]
    public function the_preview_describes_the_choice_of_period_domains_and_class(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        [$period, $algebra] = $this->in($this->demo, function () use ($class): array {
            $options = app(BuildResultsEvidence::class)->options($class);

            return [$options['periods'][0], array_column($options['domains'], 'ulid', 'name')['Álgebra']];
        });

        $this->actingAs($this->demoUser)
            ->get($this->page($class, $enrollment)."?analise_periodo={$period['ulid']}&analise_dominios={$algebra},desconhecido&analise_turma=1")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('individualAnalysis.choice', ['period' => $period['ulid'], 'domains' => [$algebra], 'with_class' => true, 'learnings' => [], 'without_learnings' => false])
                ->where('individualAnalysis.preview.scope', $period['label'].', Álgebra, 3 de 3 aprendizagens, com média da turma')
                ->etc());
        $this->assertNull($this->engine->lastRequest());
    }

    #[Test]
    public function a_missed_element_counted_as_zero_is_said_to_weigh_in_the_figures(): void
    {
        [$class] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 5);

        $excluded = implode(' ', $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 5)->limitations);
        $this->assertStringContainsString('Não são lidos como desempenho.', $excluded);
        $this->assertStringNotContainsString('contam como zero no resultado', $excluded);

        DB::table('assessment_profile_versions')->where('id', $class->assessment_profile_version_id)->update(['absence_mode' => 'zero_all']);

        $counted = implode(' ', $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 5)->limitations);
        $this->assertStringContainsString('contam como zero no resultado, segundo a regra configurada: os valores e as variações incluem essas faltas', $counted);
        $this->assertStringNotContainsString('Não são lidos como desempenho.', $counted);
    }

    #[Test]
    public function a_demonstration_session_leaves_its_own_trail_of_the_request(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        $admin = User::factory()->create(['email' => 'administradora-ficticia@example.test']);
        $admin->forceFill(['is_platform_admin' => true, 'is_support_technician' => true])->save();
        $this->engine->willReturn(self::ANSWER);

        $this->actingAs($admin)->post("/admin/accounts/{$this->demo->ulid}/demo-session")->assertRedirect('/dashboard');
        app()->forgetScopedInstances();
        $this->post($this->action($class, $enrollment))->assertSessionHas('aiResults');

        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.demo_session_ai_request')->sole();
        $this->assertSame($admin->id, (int) $event->causer_id);
        $this->assertSame(AiUseCase::IndividualResultsAnalysis->value, $event->properties['use_case']);
    }

    #[Test]
    public function technical_access_is_refused_on_this_route_even_in_the_demonstration_account(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);

        $this->actingAs($this->demoUser)
            ->withSession(['impersonator_id' => 999, 'support_organization_id' => $this->demo->id])
            ->post($this->action($class, $enrollment))
            ->assertSessionMissing('aiResults');

        $this->assertNull($this->engine->lastRequest());
    }

    #[Test]
    public function a_moment_under_other_weights_is_shown_and_never_compared(): void
    {
        [$class] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);

        $this->in($this->demo, function () use ($class): void {
            $export = EvaluationSheetExport::query()->where('class_id', $class->id)->orderBy('id')->firstOrFail();
            $payload = $export->payload;
            $payload['domains'][0]['weight_percent'] = '90.0000';
            DB::table('evaluation_sheet_exports')->where('id', $export->id)->update([
                'payload' => json_encode($payload),
                'payload_hash' => CanonicalPayload::hash($payload),
            ]);
        });

        $evidence = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1);

        $this->assertSame(2, $evidence->comparableMoments);
        $this->assertStringContainsString('Momento 1 usa critérios', implode(' ', $evidence->limitations));
        $this->assertStringNotContainsString('do Momento 1 para o Momento 2', implode(' ', $evidence->facts));
    }

    #[Test]
    public function an_enrolment_of_another_class_is_not_found(): void
    {
        [$class] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);
        [, $other] = $this->student(InternalDemoScenario::SINGLE_CLASS, 1);

        $this->actingAs($this->demoUser)->post($this->action($class, $other))->assertNotFound();
        $this->assertNull($this->engine->lastRequest());
    }

    // ------------------------------------------------------------------ a turma, só se pedida

    #[Test]
    public function the_class_average_needs_five_students_with_result_and_carries_no_count(): void
    {
        [$class, $enrollment] = $this->student(InternalDemoScenario::EVOLUTION_CLASS, 1);

        $asked = $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1, withClass: true);
        $lines = array_values(array_filter($asked->facts, fn (string $fact): bool => str_starts_with($fact, 'Média da turma')));
        $this->assertNotEmpty($lines);

        // Shown to the teacher, never sent: no claim may rest on it.
        $sent = $this->in($this->demo, fn () => app(IndividualResultsAnalyst::class)->context($asked)->toPayload(app(AiPayloadSanitizer::class))->text);
        $this->assertStringNotContainsString('Média da turma', $sent);
        $this->assertStringNotContainsString('média da turma', $sent);

        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^Média da turma( em .+)? no Momento \d: \d+ %\. O resultado (global do aluno|do aluno neste domínio) está (acima|abaixo|ao nível) dessa média\.$/u', $line);
        }

        $this->assertStringNotContainsString('Média da turma', implode(' ', $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1)->facts));

        // Five, four, three and two students with a result, by removing the others' marks.
        foreach ([5 => true, 4 => false, 3 => false, 2 => false] as $students => $shown) {
            $this->keepOnlyMarksOf($class, $students);

            $facts = implode(' ', $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1, withClass: true)->facts);
            $this->assertSame($shown, str_contains($facts, 'Média da turma'), "{$students} alunos com resultado");
        }

        $this->assertStringContainsString(
            'pelo menos 5 alunos',
            implode(' ', $this->evidence(InternalDemoScenario::EVOLUTION_CLASS, 1, withClass: true)->limitations),
        );

        foreach ([InternalDemoScenario::SINGLE_CLASS, InternalDemoScenario::SMALL_CLASS] as $small) {
            $this->assertStringNotContainsString('Média da turma', implode(' ', $this->evidence($small, 1, withClass: true)->facts), $small);
        }
    }

    #[Test]
    public function the_direction_is_the_one_the_shown_figures_give(): void
    {
        $reference = new class(app(BuildResultsProgression::class), app(BuildClassStatistics::class)) extends BuildClassReference
        {
            public function direction(string $student, string $average): string
            {
                return $this->beside($student, $average);
            }
        };

        // 54,6 % beside an average shown as 55 % is level with it, not below.
        $this->assertSame('ao nível', $reference->direction('54.6', '55.4'));
        $this->assertSame('abaixo', $reference->direction('54.4', '55'));
        $this->assertSame('acima', $reference->direction('55.5', '55.4'));
    }

    // ------------------------------------------------------------------ ajudas

    /** Students 1..$students keep their marks; 4 entered late, so the sixth stands in for it. */
    private function keepOnlyMarksOf(SchoolClass $class, int $students): void
    {
        $this->in($this->demo, function () use ($class, $students): void {
            $keep = [1, 2, 3, 5, 6];
            $keep = array_slice($keep, 0, $students);

            $remove = $class->enrollments()->whereNotIn('class_number', $keep)->pluck('id');
            StudentItemScore::query()->whereIn('enrollment_id', $remove)->delete();
        });
    }

    private function evidence(string $label, int $position, bool $withClass = false): ResultsEvidence
    {
        [$class, $enrollment] = $this->student($label, $position);

        return $this->in($this->demo, fn (): ResultsEvidence => app(BuildResultsEvidence::class)->for($class, $enrollment, withClass: $withClass));
    }

    /** @return array{SchoolClass, Enrollment} */
    private function student(string $label, int $position): array
    {
        return $this->in($this->demo, function () use ($label, $position): array {
            $class = SchoolClass::query()->where('label', $label)->where('is_support_class', false)->sole();

            return [$class, $class->enrollments()->where('class_number', $position)->sole()];
        });
    }

    private function page(SchoolClass $class, Enrollment $enrollment): string
    {
        return route('student-progress.student', ['class' => $class->ulid, 'enrollment' => $enrollment->ulid]);
    }

    private function action(SchoolClass $class, Enrollment $enrollment): string
    {
        return route('student-progress.analyse-results', ['class' => $class->ulid, 'enrollment' => $enrollment->ulid]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function in(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    /** @return array<string, string> every table that must not change, with a fingerprint */
    private function snapshot(): array
    {
        $moving = ['ai_usage_events', 'ai_budget_operations', 'ai_budget_months', 'audit_events', 'sessions', 'cache', 'cache_locks', 'users', 'usage_events'];
        $snapshot = [];

        // This schema only: on MySQL the listing would also name the tables of the other parallel databases.
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
            if (! in_array($table, $moving, true)) {
                $snapshot[$table] = md5(json_encode(DB::table($table)->get()) ?: '');
            }
        }

        return $snapshot;
    }
}

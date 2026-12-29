<?php

namespace Tests\Feature\Accompaniment;

use App\Domain\Reporting\SectionCatalogue;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\DiaryTag;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\PedagogicalResource;
use App\Models\Plan;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentExternalActivity;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\StudentGoalReview;
use App\Models\StudentNotebookEntry;
use App\Models\StudentPedagogicalProfile;
use App\Models\SubscriptionStatus;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\LiftsAiUseCaseLock;
use Tests\TestCase;

/**
 * NADA DE `accompaniments` ENTRA NUM `AiContext` (E13, D9): sem IA nos
 * acompanhamentos. Dois testes que se completam:
 *
 *  - ESTÁTICO: nenhum código de IA nem da barreira de privacidade lê o
 *    acompanhamento — uma referência nova faz este teste falhar;
 *  - COMPORTAMENTAL: com um acompanhamento (finalidade, informação partilhada,
 *    aluno sem turma) à volta de um aluno, a síntese de acompanhamento e a
 *    sugestão de estratégia — os dois fluxos que leem UM aluno — enviam ao motor
 *    texto sem nenhuma dessas marcas.
 */
class AccompanimentAiExclusionTest extends TestCase
{
    use LiftsAiUseCaseLock;
    use RefreshDatabase;

    private const PURPOSE = 'FINALIDADE-NAO-PODE-SAIR-DO-EDIFICIO';

    private const NOTE = 'NOTA-PARTILHADA-NAO-PODE-SAIR-DO-EDIFICIO';

    private const UNENROLLED = 'Iniciais Fictícias Sem Turma';

    private const SUPPORT_NOTE = 'OBSERVACAO-DO-APOIO-NAO-PODE-SAIR';

    private const SUPPORT_STEPS = 'PROXIMOS-PASSOS-NAO-PODEM-SAIR';

    private const SUPPORT_SUMMARY = 'SUMARIO-DO-APOIO-NAO-PODE-SAIR';

    // Objetivos individuais (EE10): o objetivo, a observação e a revisão — e partilhado com a
    // turma, que é o caminho mais perto de uma página que a IA lê.
    private const GOAL = 'OBJETIVO-INDIVIDUAL-NAO-PODE-SAIR';

    private const GOAL_STRATEGIES = 'ESTRATEGIAS-DO-OBJETIVO-NAO-PODEM-SAIR';

    private const GOAL_NOTE = 'OBSERVACAO-DO-OBJETIVO-NAO-PODE-SAIR';

    private const GOAL_GROUNDS = 'FUNDAMENTO-DA-REVISAO-NAO-PODE-SAIR';

    private const DIARY_TAG = 'ETIQUETA-PESSOAL-NAO-PODE-SAIR';

    // Banco de recursos e estratégias (EE17): um recurso referido no objetivo e na sessão.
    private const RESOURCE = 'RECURSO-DA-BIBLIOTECA-NAO-PODE-SAIR';

    // Medidas ancoradas no aluno (incremento F).
    private const MEASURE_MOTIVE = 'MOTIVO-DA-MEDIDA-NAO-PODE-SAIR';

    private const MEASURE_GUIDANCE = 'EM-AULA-NAO-PODE-SAIR';

    private const MEASURE_CONTEXT = 'CONTEXTO-NAO-PODE-SAIR';

    private const MEASURE_STRATEGY = 'ESTRATEGIA-DO-ACOMPANHAMENTO-NAO-PODE-SAIR';

    // O perfil pedagógico (§10.20): interesses, potencialidades e uma atividade extraescolar.
    private const PROFILE_INTERESTS = 'INTERESSES-DO-PERFIL-NAO-PODEM-SAIR';

    private const PROFILE_STRENGTHS = 'POTENCIALIDADES-DO-PERFIL-NAO-PODEM-SAIR';

    private const PROFILE_ACTIVITY = 'ATIVIDADE-EXTRAESCOLAR-NAO-PODE-SAIR';

    // A caderneta pedagógica (§10.22): um registo partilhado com os professores do aluno — o
    // caminho mais largo de leitura que existe para ela.
    private const NOTEBOOK_ENTRY = 'REGISTO-DA-CADERNETA-NAO-PODE-SAIR';

    // O bloco «Adaptação curricular» (EE06), numa medida do acompanhamento e numa da turma.
    private const CURRICULAR = 'ADAPTACAO-CURRICULAR-NAO-PODE-SAIR';

    private User $teacher;

    private Organization $organization;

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

        $this->travelTo(Carbon::parse('2027-06-30 12:00:00'));

        $this->seed(EntitlementsSeeder::class);
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->getKey()],
            ['plan_id' => Plan::where('key', 'institutional')->firstOrFail()->getKey(), 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->getKey(),
            'module_id' => Module::where('key', 'accompaniment')->firstOrFail()->getKey(),
            'enabled' => true,
        ]);
        app(Entitlements::class)->flush();

        config(['lapis.ai.driver' => 'fake', 'lapis.ai.model' => 'modelo-de-teste']);

        $this->plantAccompaniments();
    }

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
        return $this->asTenant(fn (): Enrollment => $this->schoolClass()->enrollments()->where('class_number', $classNumber)->firstOrFail());
    }

    private function plantAccompaniments(): void
    {
        $this->asTenant(function (): void {
            $student = $this->enrollment(1)->student;

            $accompaniment = Accompaniment::factory()->recycle($this->organization)->create([
                'student_id' => $student->id, 'user_id' => $this->teacher->id, 'assigned_by' => $this->teacher->id,
                'responsibility' => AccompanimentResponsibility::PlanCoordination,
                'purpose' => self::PURPOSE, 'shared_note' => self::NOTE,
            ]);

            $goal = new StudentGoal;
            $goal->forceFill([
                'student_id' => $student->id, 'accompaniment_id' => $accompaniment->id, 'created_by' => $this->teacher->id,
                'area' => 'reading', 'description' => self::GOAL, 'strategies' => self::GOAL_STRATEGIES, 'initial_situation' => self::GOAL,
                'starts_on' => '2026-09-20', 'indicator_type' => 'narrative', 'status' => 'in_progress', 'share_with_class_teachers' => true,
            ])->save();
            (new StudentGoalObservation)->forceFill([
                'student_goal_id' => $goal->id, 'observed_on' => '2026-10-01', 'autonomy_level' => 'occasional_support',
                'note' => self::GOAL_NOTE, 'created_by' => $this->teacher->id,
            ])->save();
            (new StudentGoalReview)->forceFill([
                'student_goal_id' => $goal->id, 'reviewed_on' => '2026-10-05', 'decision' => 'keep',
                'grounds' => self::GOAL_GROUNDS, 'reviewed_by' => $this->teacher->id,
            ])->save();

            // Uma medida ancorada no aluno (incremento F), viva, com todo o texto livre.
            $measure = new Intervention;
            $measure->forceFill([
                'class_id' => null, 'student_id' => $student->id, 'accompaniment_id' => $accompaniment->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::Other, 'title' => self::MEASURE_STRATEGY, 'strategy_label' => self::MEASURE_STRATEGY,
                'motive_label' => self::MEASURE_MOTIVE, 'description' => self::MEASURE_MOTIVE, 'objective' => self::MEASURE_MOTIVE,
                'class_guidance' => self::MEASURE_GUIDANCE, 'application_context' => self::MEASURE_CONTEXT,
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'support_measure_level' => 'additional', 'support_measure_code' => 'significant_curricular_adaptation',
                'curricular_changes' => self::CURRICULAR, 'curricular_expectations' => self::CURRICULAR, 'curricular_assessment' => self::CURRICULAR,
                'started_on' => '2026-09-20', 'available_for_reports' => false, 'created_by' => $this->teacher->id,
            ])->save();
            $measure->goals()->attach($goal->id);

            // Uma medida DA TURMA com o bloco: está na leitura da «Evolução», mas o bloco não sai.
            $ofClass = Intervention::create([
                'class_id' => $this->enrollment(1)->class_id, 'enrollment_id' => $this->enrollment(1)->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::NonSignificantCurricularAdaptation, 'title' => 'Adaptação curricular não significativa',
                'curricular_changes' => self::CURRICULAR, 'curricular_expectations' => self::CURRICULAR, 'curricular_assessment' => self::CURRICULAR,
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20', 'created_by' => $this->teacher->id,
            ]);
            $ofClass->participants()->attach($this->enrollment(1)->id);
            $ofClass->goals()->attach($goal->id);

            // O diário de intervenção (incremento D): um apoio com o aluno 1, uma sessão e as
            // notas. Nada disto pode chegar a um pedido ao motor de IA.
            $support = TimetableActivity::create([
                'user_id' => $this->teacher->id, 'kind' => 'student_support', 'modality' => 'individual_support',
                'title' => 'Apoio individual', 'day_of_week' => 2, 'starts_at' => '08:00', 'ends_at' => '08:45',
                'starts_on' => '2026-09-14',
            ]);
            (new TimetableActivityParticipant)->forceFill([
                'timetable_activity_id' => $support->id, 'student_id' => $student->id, 'starts_on' => '2026-09-14',
            ])->save();
            $session = new TimetableActivitySession;
            $session->forceFill([
                'user_id' => $this->teacher->id, 'timetable_activity_id' => $support->id, 'activity_kind' => 'student_support',
                'activity_title' => 'Apoio individual', 'occurs_on' => '2026-10-13', 'starts_at' => '08:00', 'ends_at' => '08:45',
                'status' => 'done', 'has_participants' => true, 'summary' => self::SUPPORT_SUMMARY, 'next_steps' => self::SUPPORT_STEPS,
            ])->save();
            (new TimetableActivitySessionParticipant)->forceFill([
                'timetable_activity_session_id' => $session->id, 'student_id' => $student->id, 'presence' => 'present',
                'observation' => self::SUPPORT_NOTE, 'share_with_class_teachers' => true, 'appraisal' => 'with_difficulty',
            ])->save();

            // O diário com etiquetas (decisão 4): uma etiqueta pessoal e um objetivo trabalhado.
            $tag = new DiaryTag;
            $tag->forceFill([
                'organization_id' => $this->organization->id, 'user_id' => $this->teacher->id,
                'label' => self::DIARY_TAG, 'default_sentence' => self::DIARY_TAG,
            ])->save();
            $session->tags()->attach($tag->id);
            $session->workedGoals()->attach($goal->id);

            // O perfil pedagógico do aluno 1 (§10.20), com uma atividade no horário.
            $profile = new StudentPedagogicalProfile;
            $profile->forceFill([
                'student_id' => $student->id, 'interests' => self::PROFILE_INTERESTS, 'strengths' => self::PROFILE_STRENGTHS,
                'interests_updated_by' => $this->teacher->id, 'interests_updated_at' => now(), 'created_by' => $this->teacher->id,
            ])->save();
            (new StudentExternalActivity)->forceFill([
                'student_pedagogical_profile_id' => $profile->id, 'kind' => 'extracurricular', 'label' => self::PROFILE_ACTIVITY,
                'weekday' => 3, 'starts_at' => '17:00', 'ends_at' => '18:00', 'note' => self::PROFILE_ACTIVITY, 'position' => 0,
                'created_by' => $this->teacher->id,
            ])->save();

            // A caderneta pedagógica do aluno 1 (§10.22), partilhada com os professores do aluno.
            (new StudentNotebookEntry)->forceFill([
                'student_id' => $student->id, 'author_id' => $this->teacher->id, 'kind' => 'achievement',
                'body' => self::NOTEBOOK_ENTRY, 'occurred_on' => '2026-10-14', 'context' => 'accompaniment',
                'accompaniment_id' => $accompaniment->id, 'scope' => 'student_teachers',
            ])->save();

            // O banco de recursos e estratégias (EE17): um recurso, referido no objetivo e na sessão.
            $resource = new PedagogicalResource;
            $resource->forceFill([
                'organization_id' => $this->organization->id, 'user_id' => $this->teacher->id, 'kind' => 'strategy',
                'title' => self::RESOURCE, 'description' => self::RESOURCE, 'url' => 'https://exemplo.test/recurso',
                'shared_at' => now(),
            ])->save();
            $goal->resources()->attach($resource->id, ['added_by' => $this->teacher->id]);
            $session->resources()->attach($resource->id);

            $alone = Student::factory()->recycle($this->organization)->create();
            $alone->identity()->create(['organization_id' => $this->organization->id, 'display_name' => self::UNENROLLED]);
            Accompaniment::factory()->recycle($this->organization)->create([
                'student_id' => $alone->id, 'user_id' => $this->teacher->id, 'assigned_by' => $this->teacher->id,
                'purpose' => self::PURPOSE, 'shared_note' => self::NOTE,
            ]);
        });
    }

    private function engine(string $answer): FakeAiTextProvider
    {
        $engine = new FakeAiTextProvider('modelo-de-teste');
        $engine->willReturn($answer);
        $this->app->instance(FakeAiTextProvider::class, $engine);

        return $engine;
    }

    private function sent(FakeAiTextProvider $engine): string
    {
        $request = $engine->lastRequest();
        $this->assertNotNull($request, 'The flow never reached the engine.');

        return $request->instruction."\n".$request->content;
    }

    private function assertNothingOfTheAccompanimentWasSent(string $sent): void
    {
        foreach ([self::PURPOSE, self::NOTE, self::UNENROLLED, self::SUPPORT_NOTE, self::SUPPORT_STEPS, self::SUPPORT_SUMMARY, 'Apoio individual', self::GOAL, self::GOAL_STRATEGIES, self::GOAL_NOTE, self::GOAL_GROUNDS, 'Apoio pontual', self::DIARY_TAG, 'Com dificuldade', self::MEASURE_MOTIVE, self::MEASURE_GUIDANCE, self::MEASURE_CONTEXT, self::MEASURE_STRATEGY, self::CURRICULAR, self::PROFILE_INTERESTS, self::PROFILE_STRENGTHS, self::PROFILE_ACTIVITY, self::NOTEBOOK_ENTRY, self::RESOURCE, 'exemplo.test'] as $marker) {
            $this->assertStringNotContainsString($marker, $sent, "«{$marker}» chegou ao motor de IA.");
        }

        // The responsibility's designation belongs to the accompaniment, not to the reading.
        $this->assertStringNotContainsString(AccompanimentResponsibility::PlanCoordination->label(), $sent);
    }

    /**
     * Todo o código de IA e da barreira de privacidade: `Services/Ai`, `Support/Privacy`, cada
     * `Services/<qualquer>/Ai/` e cada `*AiContext.php`. A mesma recolha para todos os testes estáticos.
     *
     * @return list<\SplFileInfo>
     */
    private function aiCodeFiles(): array
    {
        $roots = [app_path('Services/Ai'), app_path('Support/Privacy')];

        foreach (File::allFiles(app_path('Services')) as $file) {
            if (str_contains($file->getPathname(), DIRECTORY_SEPARATOR.'Ai'.DIRECTORY_SEPARATOR) || str_ends_with($file->getFilename(), 'AiContext.php')) {
                $roots[] = $file->getPathname();
            }
        }

        $files = [];

        foreach ($roots as $root) {
            foreach (is_dir($root) ? File::allFiles($root) : [new \SplFileInfo($root)] as $file) {
                $files[$file->getPathname()] = $file;
            }
        }

        return array_values($files);
    }

    #[Test]
    public function no_ai_code_or_privacy_barrier_reads_the_accompaniment(): void
    {
        $offenders = [];

        foreach ($this->aiCodeFiles() as $file) {
            // The classification of the measure catalogues (`MeasureDisclosure`) names
            // every catalogue item once, among them an adaptation of the assessment
            // process whose designation contains the word. It reads no record and
            // nothing of this module; `AiSensitiveInformationArchitectureTest`
            // guards what the contexts may take from it.
            if ($file->getFilename() === 'MeasureDisclosure.php') {
                continue;
            }

            if (preg_match('/accompaniment|Accompaniment|shared_note|TimetableActivit|timetable_activit|SupportStudentSlice|SupportDiary|share_with_class_teachers|StudentGoal|student_goal|GoalSuggestions|DiaryTag|diary_tag|appraisal|Appraisal|accompaniment_id|application_context|class_guidance|StudentAnchoredMeasures|AnchoredMeasuresForClass|isStudentAnchored|studentAnchored|StudentWeekSchedule|AccompaniedStudentProfile|PedagogicalProfile|pedagogical_profile|StudentExternalActivit|external_activit|SavePedagogicalProfile|StudentNotebook|student_notebook|SupportHandover|support_handover|PedagogicalResource|pedagogical_resource|curricular_(changes|expectations|assessment|adaptation\b)|CurricularAdaptationContent|MeasureGoalLinks|intervention_student_goals|measureConcretisation/', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], array_values(array_unique($offenders)), 'Código de IA que lê o acompanhamento.');
    }

    #[Test]
    public function the_followup_synthesis_sends_nothing_of_the_accompaniment(): void
    {
        $engine = $this->engine(implode("\n", [
            'SINTESE: Os resultados deste período mostram um desempenho globalmente positivo.',
            'PADROES: - Os resultados concentram-se nos níveis intermédios.',
            'FORTES: - A Leitura reúne evidência consistente.',
            'POSITIVOS: - A Leitura reúne evidência consistente.',
            'ATENCAO: - A Escrita apresenta maior dispersão entre alunos.',
            'MUDOU: - Não existe período anterior comparável.',
            'SUGESTOES: - Pode ser útil considerar tarefas de escrita mais frequentes.',
            'PROXIMO: - Pode ser útil verificar com o aluno o que sente na escrita.',
            'CAUTELAS: - Alguns resultados assentam apenas em parte dos elementos previstos.',
        ]));

        $class = $this->schoolClass();
        $enrollment = $this->enrollment(1);

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}")
            ->post("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sintese-ia")
            ->assertRedirect();

        $this->assertNothingOfTheAccompanimentWasSent($this->sent($engine));
    }

    #[Test]
    public function the_strategy_suggestion_sends_nothing_of_the_accompaniment(): void
    {
        $engine = $this->engine("NOME: Leitura orientada\nOBJETIVO: melhorar a leitura.\nAPLICACAO: leitura diária.");

        $class = $this->schoolClass();
        $enrollment = $this->enrollment(1);
        $url = "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sugestao-estrategia";
        $domainId = $this->asTenant(function () use ($class, $enrollment): int {
            $progress = app(BuildStudentProgress::class)->for($class, $enrollment);

            return (int) $progress['domains']['rows'][0]['domain_id'];
        });

        $this->actingAs($this->teacher)->from($url)->post($url, [
            'domain_id' => $domainId, 'purpose' => 'improvement', 'teacher_objective' => 'Melhorar a leitura em voz alta.',
        ])->assertRedirect();

        $this->assertNothingOfTheAccompanimentWasSent($this->sent($engine));
    }

    #[Test]
    public function no_section_of_an_evaluation_synthesis_reaches_the_writing_assistant(): void
    {
        $engine = $this->engine('Texto reescrito.');
        $student = $this->asTenant(fn () => $this->enrollment(1)->student);

        $this->actingAs($this->teacher)
            ->post("/acompanhamento/alunos/{$student->ulid}/sinteses", ['preset' => 'custom', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $synthesis = $this->asTenant(fn () => Report::query()->where('type', ReportType::AccompanimentSynthesis->value)->with('sections')->sole());
        $this->assertStringContainsString(self::SUPPORT_NOTE, (string) $synthesis->sections->firstWhere('key', 'synthesis_observations')?->body);

        // Nenhuma secção é reescrevível, e a rota de «Aperfeiçoar redação» nem resolve a síntese.
        $this->assertSame([], SectionCatalogue::rewritableKeysFor(ReportType::AccompanimentSynthesis));

        foreach ($synthesis->sections as $section) {
            $this->actingAs($this->teacher)
                ->post("/reports/{$synthesis->ulid}/seccoes/{$section->ulid}/aperfeicoar", ['mode' => 'clarity'])
                ->assertNotFound();
        }

        $this->assertNull($engine->lastRequest(), 'Uma síntese de avaliação chegou ao motor de IA.');
    }

    /**
     * «O QUE FAZER NA AULA COM ESTE ALUNO» (`shared_note`, 0.289.0) é texto escrito para os
     * professores das turmas: os dois fluxos de IA que leem a TURMA desse aluno também não o
     * enviam, e nenhum código que chama a IA fora das pastas `Ai` lê o campo.
     */
    #[Test]
    public function the_class_guidance_never_reaches_the_ai_through_the_class_analyses(): void
    {
        $offenders = [];

        foreach (File::allFiles(app_path()) as $file) {
            $code = (string) file_get_contents($file->getPathname());

            if (preg_match('/AiGateway|AiAsk\b|AiTextRequest|AiContext/', $code) === 1 && preg_match('/shared_note|AccompanimentNotice|AccompaniedStudentPayload/', $code) === 1) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        // O único que junta as duas coisas é o controlador da «Evolução»: mostra o bloco no ecrã,
        // e os testes da síntese e da sugestão, acima, provam o que ele envia.
        $this->assertSame(['Http'.DIRECTORY_SEPARATOR.'Controllers'.DIRECTORY_SEPARATOR.'StudentProgressController.php'], $offenders);

        $class = $this->schoolClass();

        foreach (['results/analise-ia', 'results/estatistica/analise-ia'] as $path) {
            $engine = $this->engine('SINTESE: Texto de teste.');

            $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/{$path}");

            $this->assertStringNotContainsString(self::NOTE, $this->sent($engine), $path);
        }
    }

    /**
     * CONTINUIDADE (§10.19): o painel, a decisão de transição de uma medida, o objetivo
     * continuado e a reatribuição não têm porta para a IA — nem no código, nem num pedido.
     */
    #[Test]
    public function nothing_of_the_continuity_reaches_the_ai(): void
    {
        $offenders = [];

        foreach ([app_path('Services/Ai'), app_path('Support/Privacy')] as $root) {
            foreach (File::allFiles($root) as $file) {
                if (preg_match('/Continuity|continuity|continued_from_goal|ContinueStudentGoal|MeasureTransition|GoalTransition|transition_decided|ReassignAccompaniment|reassign|SupportHandover|support_handover|ReassignableSupports/', (string) file_get_contents($file->getPathname())) === 1) {
                    $offenders[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $offenders, 'Código de IA que lê a continuidade.');

        $marker = 'OBJETIVO-CONTINUADO-NAO-PODE-SAIR';
        $grounds = 'FUNDAMENTO-DA-TRANSICAO-NAO-PODE-SAIR';

        $this->asTenant(function () use ($marker, $grounds): void {
            $origin = StudentGoal::query()->sole();
            $continued = new StudentGoal;
            $continued->forceFill([
                'student_id' => $origin->student_id, 'accompaniment_id' => $origin->accompaniment_id, 'continued_from_goal_id' => $origin->id,
                'created_by' => $this->teacher->id, 'area' => 'reading', 'description' => $marker, 'strategies' => $marker,
                'starts_on' => '2027-06-01', 'indicator_type' => 'narrative', 'status' => 'in_progress', 'share_with_class_teachers' => true,
            ])->save();

            $measure = Intervention::query()->whereNotNull('accompaniment_id')->firstOrFail();
            $measure->reviews()->create([
                'reviewed_on' => '2027-06-01', 'implementation' => 'as_planned', 'adequacy' => 'adequate',
                'decision' => 'cease', 'notes' => $grounds, 'reviewed_by' => $this->teacher->id,
            ]);
        });

        $engine = $this->engine(implode("\n", [
            'SINTESE: Os resultados deste período mostram um desempenho globalmente positivo.',
            'PADROES: - Os resultados concentram-se nos níveis intermédios.',
            'FORTES: - A Leitura reúne evidência consistente.',
            'POSITIVOS: - A Leitura reúne evidência consistente.',
            'ATENCAO: - A Escrita apresenta maior dispersão entre alunos.',
            'MUDOU: - Não existe período anterior comparável.',
            'SUGESTOES: - Pode ser útil considerar tarefas de escrita mais frequentes.',
            'PROXIMO: - Pode ser útil verificar com o aluno o que sente na escrita.',
            'CAUTELAS: - Alguns resultados assentam apenas em parte dos elementos previstos.',
        ]));

        $class = $this->schoolClass();
        $enrollment = $this->enrollment(1);

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}")
            ->post("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sintese-ia")
            ->assertRedirect();

        $sent = $this->sent($engine);
        $this->assertStringNotContainsString($marker, $sent);
        $this->assertStringNotContainsString($grounds, $sent);
        $this->assertNothingOfTheAccompanimentWasSent($sent);
    }

    /**
     * PEDIDOS DE COLABORAÇÃO (E14): nem o código de IA lê os pedidos, nem um pedido com texto
     * sobre o aluno chega ao motor pela «Evolução do aluno» — o fluxo de IA que lê UM aluno.
     */
    #[Test]
    public function nothing_of_the_collaboration_requests_reaches_the_ai(): void
    {
        $offenders = [];
        $files = $this->aiCodeFiles();

        $this->assertNotEmpty(array_filter($files, fn (\SplFileInfo $file): bool => ! str_contains($file->getPathname(), DIRECTORY_SEPARATOR.'Services'.DIRECTORY_SEPARATOR.'Ai'.DIRECTORY_SEPARATOR)
            && ! str_contains($file->getPathname(), DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'Privacy'.DIRECTORY_SEPARATOR)), 'A recolha tem de incluir o código de IA fora de Services/Ai.');

        foreach ($files as $file) {
            if (preg_match('/CollaborationRequest|collaboration_request|CollaborationRecipient|external_recipient|strategies_tried|ElementCollaboration|forClassWithEnrollments|PersonalCollaboration|DirectCollaboration|student_label/', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'Código de IA que lê os pedidos de colaboração.');

        $purpose = 'FINALIDADE-DO-PEDIDO-NAO-PODE-SAIR';
        $tried = 'ESTRATEGIAS-TENTADAS-NAO-PODEM-SAIR';
        $note = 'NOTA-DO-PEDIDO-NAO-PODE-SAIR';

        $this->asTenant(function () use ($purpose, $tried, $note): void {
            $request = new CollaborationRequest;
            $request->forceFill([
                'student_id' => $this->enrollment(1)->student_id, 'requester_id' => $this->teacher->id,
                'context_class_id' => $this->schoolClass()->id, 'kind' => 'observation', 'recipient_type' => 'external',
                'external_recipient' => $purpose, 'purpose' => $purpose, 'observations' => $purpose, 'strategies_tried' => $tried,
                'status' => 'sent', 'status_changed_at' => now(),
            ])->save();

            $event = new CollaborationRequestEvent;
            $event->forceFill([
                'collaboration_request_id' => $request->id, 'type' => 'follow_up', 'actor_id' => $this->teacher->id,
                'note' => $note, 'occurred_at' => now(),
            ])->save();
        });

        $engine = $this->engine(implode("\n", [
            'SINTESE: Os resultados deste período mostram um desempenho globalmente positivo.',
            'PADROES: - Os resultados concentram-se nos níveis intermédios.',
            'FORTES: - A Leitura reúne evidência consistente.',
            'POSITIVOS: - A Leitura reúne evidência consistente.',
            'ATENCAO: - A Escrita apresenta maior dispersão entre alunos.',
            'MUDOU: - Não existe período anterior comparável.',
            'SUGESTOES: - Pode ser útil considerar tarefas de escrita mais frequentes.',
            'PROXIMO: - Pode ser útil verificar com o aluno o que sente na escrita.',
            'CAUTELAS: - Alguns resultados assentam apenas em parte dos elementos previstos.',
        ]));

        $class = $this->schoolClass();
        $enrollment = $this->enrollment(1);

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}")
            ->post("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sintese-ia")
            ->assertRedirect();

        $sent = $this->sent($engine);

        foreach ([$purpose, $tried, $note] as $marker) {
            $this->assertStringNotContainsString($marker, $sent);
        }
    }
}

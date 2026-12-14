<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\SupportMeasureCode;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use App\Support\Interventions\CurricularAdaptationContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\TestCase;

/**
 * EE06, parte 1: o conteúdo de uma adaptação curricular (ACNS/ACS) e a ligação de uma medida aos
 * objetivos individuais — quem escreve, quem lê, onde aparece e onde nunca aparece.
 */
class CurricularAdaptationTest extends TestCase
{
    use BuildsAccompanimentFixtures, BuildsGoalFixtures, RefreshDatabase;

    private const CHANGES = 'TEXTOS-MAIS-CURTOS-ESCRITOS-NO-BLOCO';

    private const EXPECTATIONS = 'IDENTIFICA-A-IDEIA-PRINCIPAL-NO-BLOCO';

    private const ASSESSMENT = 'ORTOGRAFIA-NAO-DESCONTA-NO-BLOCO';

    private const BLOCK = ['curricular_changes' => self::CHANGES, 'curricular_expectations' => self::EXPECTATIONS, 'curricular_assessment' => self::ASSESSMENT];

    private User $special;

    private User $teacher;

    private User $observer;

    private User $member;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Student $classmate;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $head = $this->plainUser('Responsável Fictícia');
        $this->special = $this->plainUser('Docente de Apoio Fictícia');
        $this->teacher = $this->plainUser('Professor da Turma Fictício');
        $this->observer = $this->plainUser('Observadora Fictícia');
        $this->member = $this->plainUser('Colega Sem Relação');
        $this->school = $this->institution($head, [$this->special, $this->teacher, $this->observer, $this->member]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia', number: 3);
        $this->classmate = $this->enrolled($this->school, $this->class, 'Colega Fictício', number: 4);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->special, $head);
    }

    private function enrollmentOf(Student $student): Enrollment
    {
        return $this->inTenant($this->school, fn (): Enrollment => $student->enrollments()->firstOrFail());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function classPayload(array $overrides = []): array
    {
        return $overrides + [
            'target_type' => 'student',
            'enrollment_ids' => [$this->enrollmentOf($this->student)->id],
            'intervention_types' => [InterventionType::NonSignificantCurricularAdaptation->value],
            'domain_relation' => 'none',
            'started_on' => '2026-10-15',
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function anchored(array $attributes = [], ?Accompaniment $anchor = null): Intervention
    {
        $anchor ??= $this->accompaniment;

        return $this->inTenant($this->school, function () use ($attributes, $anchor): Intervention {
            $intervention = new Intervention;
            $intervention->forceFill($attributes + self::BLOCK + [
                'class_id' => null,
                'student_id' => $anchor->student_id,
                'accompaniment_id' => $anchor->id,
                'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::SignificantCurricularAdaptation,
                'title' => 'Medida',
                'motive_label' => 'MOTIVO-DA-MEDIDA',
                'description' => 'DESCRICAO-DA-MEDIDA',
                'strategy_label' => 'Leitura orientada',
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20',
                'available_for_reports' => false,
                'created_by' => $this->special->id,
            ])->save();

            return $intervention;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ofClass(array $attributes = []): Intervention
    {
        return $this->measureFor($this->school, $this->class, $this->student, $this->teacher, $attributes + self::BLOCK + [
            'intervention_type' => InterventionType::NonSignificantCurricularAdaptation,
            'support_measure_code' => SupportMeasureCode::NonSignificantCurricularAdaptation,
            'strategy_label' => 'Guião de leitura',
        ]);
    }

    private function fresh(Intervention $measure): Intervention
    {
        return $this->inTenant($this->school, fn (): Intervention => Intervention::query()->whereKey($measure->getKey())->firstOrFail());
    }

    private function assertNoBlock(string $body): void
    {
        foreach (self::BLOCK as $text) {
            $this->assertStringNotContainsString($text, $body);
        }
    }

    // ------------------------------------------------------------- escrever

    #[Test]
    public function a_class_measure_keeps_the_block_encrypted_and_reads_the_strategy_it_already_had(): void
    {
        $this->actAs($this->teacher, $this->school)
            ->post("/classes/{$this->class->ulid}/interventions", $this->classPayload(self::BLOCK + ['strategy_label' => 'Guião de leitura']))
            ->assertRedirect()->assertSessionHasNoErrors();

        $measure = $this->inTenant($this->school, fn (): Intervention => Intervention::query()->with('supportMeasures')->sole());

        $this->assertSame([
            'changes' => self::CHANGES, 'expectations' => self::EXPECTATIONS, 'strategies' => 'Guião de leitura', 'assessment' => self::ASSESSMENT,
        ], CurricularAdaptationContent::for($measure));
        $this->assertSame(self::ASSESSMENT, CurricularAdaptationContent::assessmentFor($measure));

        $raw = (array) DB::table('interventions')->first();
        foreach (CurricularAdaptationContent::COLUMNS as $column) {
            $this->assertNotNull($raw[$column]);
            $this->assertStringNotContainsString('BLOCO', (string) $raw[$column]);
        }
    }

    #[Test]
    public function the_block_is_never_required_and_each_element_stands_alone(): void
    {
        $this->actAs($this->teacher, $this->school)
            ->post("/classes/{$this->class->ulid}/interventions", $this->classPayload())
            ->assertSessionHasNoErrors();

        $measure = $this->inTenant($this->school, fn (): Intervention => Intervention::query()->with('supportMeasures')->sole());
        $this->assertNull(CurricularAdaptationContent::for($measure));
        $this->assertFalse($this->inTenant($this->school, fn (): bool => $measure->needsReview()));

        $this->actAs($this->teacher, $this->school)
            ->put("/interventions/{$measure->ulid}", ['intervention_type' => InterventionType::NonSignificantCurricularAdaptation->value, 'curricular_assessment' => '  '.self::ASSESSMENT.'  '] + array_diff_key($this->classPayload(), ['intervention_types' => 1]))
            ->assertSessionHasNoErrors();

        $content = CurricularAdaptationContent::for($this->fresh($measure));
        $this->assertSame(self::ASSESSMENT, $content['assessment'] ?? null);
        $this->assertNull($content['changes'] ?? null);

        $this->actAs($this->teacher, $this->school)
            ->put("/interventions/{$measure->ulid}", ['intervention_type' => InterventionType::NonSignificantCurricularAdaptation->value, 'curricular_changes' => str_repeat('a', 1001)] + array_diff_key($this->classPayload(), ['intervention_types' => 1]))
            ->assertSessionHasErrors('curricular_changes');
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function types(): array
    {
        return [
            'ACNS em 2026' => ['non_significant_curricular_adaptation', '2026-10-15', true],
            'ACS em 2026' => ['significant_curricular_adaptation', '2026-10-15', true],
            'ACNS em 2027' => ['non_significant_curricular_adaptation', '2027-02-01', true],
            'ACS em 2027' => ['significant_curricular_adaptation', '2027-02-01', true],
            'acomodação curricular' => ['curricular_accommodation', '2026-10-15', false],
        ];
    }

    #[Test]
    #[DataProvider('types')]
    public function only_a_curricular_adaptation_keeps_the_block_in_either_wording_of_the_law(string $type, string $startedOn, bool $keeps): void
    {
        $this->actAs($this->special, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/medidas", self::BLOCK + ['intervention_types' => [$type], 'started_on' => $startedOn])
            ->assertSessionHasNoErrors();

        $measure = $this->inTenant($this->school, fn (): Intervention => Intervention::query()->with('supportMeasures')->sole());
        $this->assertSame($keeps, CurricularAdaptationContent::for($measure) !== null);
        $this->assertSame($keeps, $measure->getRawOriginal('curricular_changes') !== null);
        $this->assertSame($startedOn < '2027-01-01' ? 'pt-inclusive-education-2018' : 'pt-inclusive-education-2027', $measure->legal_framework_code);
    }

    #[Test]
    public function a_measure_that_includes_an_adaptation_by_hand_has_the_block_and_one_that_stops_being_so_loses_it(): void
    {
        $base = ['target_type' => 'student', 'enrollment_ids' => [$this->enrollmentOf($this->student)->id], 'domain_relation' => 'none', 'started_on' => '2026-10-15'];

        $this->actAs($this->teacher, $this->school)->post("/classes/{$this->class->ulid}/interventions", $base + self::BLOCK + [
            'intervention_types' => ['other'], 'legal_framing' => 'manual',
            'support_measures' => [['code' => 'tutorial_support'], ['code' => 'non_significant_curricular_adaptation']],
        ])->assertSessionHasNoErrors();

        $measure = $this->inTenant($this->school, fn (): Intervention => Intervention::query()->sole());
        $this->assertNotNull(CurricularAdaptationContent::for($this->fresh($measure)));

        // Um pedido que não traz o bloco não lhe mexe.
        $edit = $base + ['intervention_type' => 'other', 'legal_framing' => 'manual'];
        $this->actAs($this->teacher, $this->school)->put("/interventions/{$measure->ulid}", $edit + ['support_measures' => [['code' => 'non_significant_curricular_adaptation']]])->assertSessionHasNoErrors();
        $this->assertSame(self::CHANGES, $this->fresh($measure)->curricular_changes);

        $this->actAs($this->teacher, $this->school)->put("/interventions/{$measure->ulid}", $edit + ['support_measures' => [['code' => 'tutorial_support']]])->assertSessionHasNoErrors();
        $this->assertNull($this->fresh($measure)->getRawOriginal('curricular_changes'));
    }

    // ------------------------------------------------------------- ler

    #[Test]
    public function the_reading_table_declares_the_block_and_the_goals(): void
    {
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::CURRICULAR_ADAPTATION));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::CURRICULAR_ADAPTATION));
        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::CURRICULAR_ADAPTATION_OF_CLASS));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::CURRICULAR_ADAPTATION_OF_CLASS));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::ANCHORED_MEASURE_DETAIL));
    }

    #[Test]
    public function class_teachers_and_observers_read_the_block_of_an_accompaniment_measure_but_never_its_grounds(): void
    {
        $measure = $this->anchored();
        $this->inTenant($this->school, fn () => $measure->reviews()->create(['reviewed_on' => '2026-10-01', 'notes' => 'NOTA-DA-REVISAO', 'reviewed_by' => $this->special->id]));
        $enrollment = $this->enrollmentOf($this->student);

        foreach ([$this->teacher, $this->observer] as $reader) {
            $page = $this->actAs($reader, $this->school)->get("/classes/{$this->class->ulid}/interventions")->assertOk();
            $page->assertInertia(fn (AssertableInertia $inertia) => $inertia
                ->where('accompanimentMeasures.0.curricular_adaptation.changes', self::CHANGES)
                ->where('accompanimentMeasures.0.curricular_adaptation.strategies', 'Leitura orientada')
                ->where('accompanimentMeasures.0.curricular_adaptation.assessment', self::ASSESSMENT));

            $evolution = $this->actAs($reader, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")->assertOk();
            $evolution->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('accompanimentQuickView.measures.0.curricular_adaptation.expectations', self::EXPECTATIONS));

            foreach ([$page, $evolution] as $response) {
                $body = $this->propsJson($response);
                foreach (['MOTIVO-DA-MEDIDA', 'DESCRICAO-DA-MEDIDA', 'NOTA-DA-REVISAO'] as $private) {
                    $this->assertStringNotContainsString($private, $body);
                }
            }
        }

        foreach (["/classes/{$this->class->ulid}/interventions", "/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}", "/acompanhamento/alunos/{$this->student->ulid}/medidas"] as $url) {
            $response = $this->actAs($this->member, $this->school)->get($url);
            $this->assertContains($response->status(), [403, 404]);
        }
    }

    #[Test]
    public function a_measure_restricted_to_another_subject_does_not_reach_this_class(): void
    {
        $measure = $this->anchored();
        $other = $this->makeClass($this->school, '7.º B');
        $this->inTenant($this->school, fn () => $measure->subjects()->sync([$other->subject_id]));

        $this->assertNoBlock($this->propsJson($this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/interventions")->assertOk()));
    }

    #[Test]
    public function whoever_accompanies_reads_the_block_of_their_measures_and_only_the_designation_of_the_class_one(): void
    {
        $this->anchored(['curricular_changes' => 'BLOCO-DO-ACOMPANHAMENTO']);
        $this->ofClass();

        $response = $this->actAs($this->special, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();
        $body = $this->propsJson($response);
        $this->assertStringContainsString('BLOCO-DO-ACOMPANHAMENTO', $body);
        $this->assertStringNotContainsString(self::CHANGES, $body);

        // Passa a lecionar a turma: lê também o da medida da turma.
        $this->inTenant($this->school, fn () => $this->class->teachers()->attach($this->special->id, ['role' => 'co_teacher']));
        $body = $this->propsJson($this->actAs($this->special, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk());
        $this->assertStringContainsString(self::CHANGES, $body);

        // A Visão geral e o Diário não levam o bloco.
        $this->assertNoBlock($this->propsJson($this->actAs($this->special, $this->school)->get('/acompanhamento')->assertOk()));
    }

    #[Test]
    public function the_evolution_page_shows_the_block_of_a_class_measure_outside_the_progress_reading(): void
    {
        $measure = $this->ofClass();
        $enrollment = $this->enrollmentOf($this->student);

        $response = $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")->assertOk();
        $response->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where("measureConcretisation.{$measure->ulid}.curricular_adaptation.assessment", self::ASSESSMENT));
        $this->assertNoBlock((string) json_encode(AssertableInertia::fromTestResponse($response)->toArray()['props']['interventions']));

        // O colega não o recebe, e a impressão também não.
        $this->assertNoBlock($this->propsJson($this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$this->enrollmentOf($this->classmate)->ulid}")->assertOk()));
        $this->assertNoBlock((string) $this->actAs($this->teacher, $this->school)->get(route('student-progress.print', ['class' => $this->class->ulid, 'enrollment' => $enrollment->ulid]))->assertOk()->getContent());
    }

    // ------------------------------------------------------------- onde nunca

    #[Test]
    public function the_measures_map_never_carries_the_block(): void
    {
        $measure = $this->ofClass();
        $this->inTenant($this->school, function () use ($measure): void {
            $measure->supportMeasures()->create(['support_measure_level' => 'selective', 'support_measure_code' => SupportMeasureCode::NonSignificantCurricularAdaptation]);
            $measure->forceFill(['legal_mapping_source' => 'manual', 'legal_framework_code' => 'pt-inclusive-education-2018'])->save();
        });
        $this->anchored();

        $response = $this->actAs($this->teacher, $this->school)->get("/reports/turma/{$this->class->ulid}/mapa-de-medidas")->assertOk();
        $body = $this->propsJson($response);
        // A medida está lá — a designação é do Mapa; o bloco não.
        $this->assertStringContainsString('Adaptações curriculares não significativas', $body);
        $this->assertNoBlock($body);
        $this->assertStringNotContainsString('curricular_adaptation"', $body);
    }

    /**
     * Uma lista fechada de quem pode nomear o bloco: o Mapa de Medidas, a Pauta, o pacote de
     * reunião, a pesquisa, os emails e todo o código de IA ficam de fora por construção.
     */
    #[Test]
    public function only_the_declared_readers_name_the_block(): void
    {
        $allowed = [
            'Actions/Accounts/AnonymiseClosedAccount.php', 'Actions/DataExports/GenerateDataExport.php',
            'Actions/DataImports/WriteAccompaniments.php', 'Actions/DataImports/WritePedagogicalRecords.php',
            'Http/Controllers/Concerns/HandlesInterventionPayload.php', 'Http/Controllers/StudentProgressController.php',
            'Models/Intervention.php', 'Services/Accompaniment/AccompaniedMeasures.php',
            'Services/Import/Backup/BuildPedagogicalRecordsPlan.php', 'Services/Import/Backup/ValidateBackupPayload.php',
            'Services/Interventions/AnchoredMeasuresForClass.php',
            // «Como se avalia», na leitura de um elemento de avaliação (§10.1; ElementAdaptationsTest).
            'Services/Interventions/AssessmentAdaptations.php',
            // Os documentos: a síntese e a secção opcional do relatório individual (EE21, §10.17).
            'Services/Reporting/Sections/MeasureBlocks.php', 'Services/Reporting/Source/MeasureFacts.php',
            'Support/Accompaniment/StudentReadingTable.php', 'Support/Import/Backup/BackupSchemaCompatibility.php',
            'Support/Interventions/CurricularAdaptationContent.php',
        ];
        $found = [];

        foreach (File::allFiles(app_path()) as $file) {
            if (preg_match('/(?<!significant_)curricular_(changes|expectations|assessment|adaptation\b)|CurricularAdaptationContent/', $file->getContents()) === 1) {
                $found[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }

        sort($found);
        sort($allowed);
        $this->assertSame($allowed, $found);
    }

    #[Test]
    public function the_audit_trail_says_how_many_goals_changed_and_never_a_word_of_the_text(): void
    {
        $goal = $this->goalOn($this->school, $this->accompaniment);

        $this->actAs($this->special, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/medidas", self::BLOCK + ['intervention_types' => ['significant_curricular_adaptation'], 'started_on' => '2026-10-15', 'goal_ulids' => [$goal->ulid]])
            ->assertSessionHasNoErrors();

        $events = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'intervention.created')->get());
        $this->assertCount(1, $events);
        $this->assertSame(1, $events[0]->properties['goals_added'] ?? null);
        $trail = (string) json_encode($events->toArray());
        $this->assertNoBlock($trail);
        $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', $trail);
    }

    // ------------------------------------------------------------- objetivos

    #[Test]
    public function an_accompaniment_measure_links_to_the_students_goals_and_the_goal_shows_it(): void
    {
        $goal = $this->goalOn($this->school, $this->accompaniment);
        $measure = $this->anchored();

        $this->actAs($this->special, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/medidas")
            ->assertInertia(fn (AssertableInertia $page) => $page->has('goalOptions', 1)->where('goalOptions.0.ulid', $goal->ulid)->has('interventions.0.goals', 0));

        $payload = ['intervention_type' => 'significant_curricular_adaptation', 'started_on' => '2026-09-20'];
        $this->actAs($this->special, $this->school)->put("/acompanhamento/medidas/{$measure->ulid}", $payload + ['goal_ulids' => [$goal->ulid]])->assertSessionHasNoErrors();
        // Sem o campo, nada muda.
        $this->actAs($this->special, $this->school)->put("/acompanhamento/medidas/{$measure->ulid}", $payload)->assertSessionHasNoErrors();

        $this->actAs($this->special, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/medidas")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('interventions.0.goals.0.ulid', $goal->ulid));
        $this->actAs($this->special, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->has('goal.measures', 1)->where('goal.measures.0.ulid', $measure->ulid)->where('goal.measures.0.class_label', null));

        $this->actAs($this->special, $this->school)->put("/acompanhamento/medidas/{$measure->ulid}", $payload + ['goal_ulids' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('intervention_student_goals')->count());
    }

    #[Test]
    public function a_goal_of_another_student_is_refused_without_saying_it_exists(): void
    {
        $theirs = $this->goalOn($this->school, $this->accompany($this->school, $this->classmate, $this->special, $this->special));

        $this->actAs($this->special, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/medidas", ['intervention_types' => ['tutorial_support'], 'started_on' => '2026-10-15', 'goal_ulids' => [$theirs->ulid]])
            ->assertSessionHasErrors(['goal_ulids' => 'O objetivo indicado não existe para os alunos desta medida.']);

        $this->inTenant($this->school, fn () => $this->assertSame(0, Intervention::query()->count()));
    }

    #[Test]
    public function a_class_teacher_links_only_goals_shared_with_the_class_and_never_learns_of_the_others(): void
    {
        $private = $this->goalOn($this->school, $this->accompaniment, attributes: ['description' => 'OBJETIVO-POR-PARTILHAR']);
        $shared = $this->goalOn($this->school, $this->accompaniment, attributes: ['description' => 'OBJETIVO-PARTILHADO', 'share_with_class_teachers' => true]);

        $response = $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/interventions")->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page->has('goalOptions', 1)
            ->where('goalOptions.0.ulid', $shared->ulid)
            ->where('goalOptions.0.enrollment_id', $this->enrollmentOf($this->student)->id)
            ->where('goalOptions.0.href', null));
        $this->assertStringNotContainsString('OBJETIVO-POR-PARTILHAR', $this->propsJson($response));

        $this->actAs($this->teacher, $this->school)->post("/classes/{$this->class->ulid}/interventions", $this->classPayload(['goal_ulids' => [$private->ulid]]))->assertSessionHasErrors('goal_ulids');
        $this->actAs($this->teacher, $this->school)->post("/classes/{$this->class->ulid}/interventions", $this->classPayload(['goal_ulids' => [$shared->ulid]]))->assertSessionHasNoErrors();

        // Quem acompanha e não leciona vê, no objetivo, a medida ativa da turma — sem a abrir.
        $this->actAs($this->special, $this->school)->get("/acompanhamento/objetivos/{$shared->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->has('goal.measures', 1)->where('goal.measures.0.href', null));
    }

    #[Test]
    public function editing_a_measure_keeps_the_links_the_editor_cannot_read_and_drops_those_of_students_it_no_longer_names(): void
    {
        $private = $this->goalOn($this->school, $this->accompaniment, attributes: ['description' => 'OBJETIVO-POR-PARTILHAR']);
        $measure = $this->ofClass();
        $this->inTenant($this->school, fn () => $measure->goals()->attach($private->id));

        $response = $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/interventions");
        $this->assertStringNotContainsString('OBJETIVO-POR-PARTILHAR', $this->propsJson($response));
        $enrollment = $this->enrollmentOf($this->student);
        $this->assertStringNotContainsString('OBJETIVO-POR-PARTILHAR', $this->propsJson($this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")));

        $edit = ['intervention_type' => 'non_significant_curricular_adaptation', 'goal_ulids' => []] + array_diff_key($this->classPayload(), ['intervention_types' => 1]);
        $this->actAs($this->teacher, $this->school)->put("/interventions/{$measure->ulid}", $edit)->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('intervention_student_goals')->count());

        $this->actAs($this->teacher, $this->school)->put("/interventions/{$measure->ulid}", ['enrollment_ids' => [$this->enrollmentOf($this->classmate)->id]] + $edit)->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('intervention_student_goals')->count());
    }

    #[Test]
    public function a_group_measure_never_shows_on_a_students_page_the_goal_of_a_classmate(): void
    {
        $theirs = $this->goalOn($this->school, $this->accompany($this->school, $this->classmate, $this->special, $this->special), attributes: ['description' => 'OBJETIVO-DO-COLEGA', 'share_with_class_teachers' => true]);
        $ids = [$this->enrollmentOf($this->student)->id, $this->enrollmentOf($this->classmate)->id];
        $this->actAs($this->teacher, $this->school)->post("/classes/{$this->class->ulid}/interventions", $this->classPayload(['target_type' => 'group', 'enrollment_ids' => $ids, 'goal_ulids' => [$theirs->ulid]]))->assertSessionHasNoErrors();

        foreach ([[$this->student, false], [$this->classmate, true]] as [$student, $sees]) {
            $body = $this->propsJson($this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$this->enrollmentOf($student)->ulid}")->assertOk());
            $this->assertSame($sees, str_contains($body, '"measureConcretisation"'));
        }

        $this->assertStringNotContainsString('OBJETIVO-DO-COLEGA', $this->propsJson($this->actAs($this->special, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk()));
    }

    // ------------------------------------------------------------- continuidade

    #[Test]
    public function continuing_a_measure_takes_the_block_and_continuing_a_goal_takes_its_open_measures(): void
    {
        $measure = $this->anchored();
        $closed = $this->anchored(['status' => InterventionStatus::Concluded]);
        $goal = $this->goalOn($this->school, $this->accompaniment);
        $this->inTenant($this->school, fn () => $goal->measures()->attach([$measure->id, $closed->id]));
        $this->inTenant($this->school, fn () => $this->accompaniment->forceFill(['ended_at' => now(), 'ends_on' => '2026-10-14'])->save());
        $next = $this->accompany($this->school, $this->student, $this->special, $this->special);

        // Terminado o acompanhamento, a turma deixa de ler o bloco.
        $this->assertNoBlock($this->propsJson($this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/interventions")));

        $this->actAs($this->special, $this->school)->post("/acompanhamento/objetivos/{$goal->ulid}/continuar")->assertSessionHasNoErrors();
        $this->actAs($this->special, $this->school)->post("/acompanhamento/medidas/{$measure->ulid}/continuar")->assertSessionHasNoErrors();

        $continued = $this->fresh($measure);
        $this->assertSame($next->id, (int) $continued->accompaniment_id);
        $this->assertSame(self::ASSESSMENT, CurricularAdaptationContent::assessmentFor($continued));

        $this->inTenant($this->school, function () use ($goal, $measure): void {
            $new = StudentGoal::query()->where('continued_from_goal_id', $goal->id)->sole();
            $this->assertSame([$measure->id], $new->measures()->pluck('interventions.id')->map(fn ($id): int => (int) $id)->all());
            $this->assertSame(2, $goal->measures()->count());
        });
    }

    #[Test]
    public function closing_a_personal_account_erases_the_block(): void
    {
        [$owner, $personal] = $this->personalAccount();
        $anchor = $this->accompany($personal, $this->unenrolled($personal, 'Z.'), $owner, $owner);
        $this->inTenant($personal, function () use ($anchor, $owner): void {
            (new Intervention)->forceFill(self::BLOCK + [
                'student_id' => $anchor->student_id, 'accompaniment_id' => $anchor->id, 'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None, 'intervention_type' => InterventionType::SignificantCurricularAdaptation,
                'title' => 'Medida', 'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20', 'created_by' => $owner->id,
            ])->save();
        });

        app(AnonymiseClosedAccount::class)->execute($owner);

        $row = (array) DB::table('interventions')->where('organization_id', $personal->id)->first();
        foreach (CurricularAdaptationContent::COLUMNS as $column) {
            $this->assertNull($row[$column]);
        }
    }

    // ------------------------------------------------------------- migração

    #[Test]
    public function the_migration_is_idempotent_and_refuses_to_revert_with_data(): void
    {
        $migration = require base_path('database/migrations/2027_02_05_000100_add_curricular_adaptation_to_interventions.php');
        $migration->up();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('interventions', 'curricular_changes'));
        $this->assertFalse(Schema::hasTable('intervention_student_goals'));
        $migration->up();

        $this->anchored();
        $this->expectException(RuntimeException::class);
        $migration->down();
    }
}

<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicYear;
use App\Models\ClassificationScope;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\SubjectParticipation;
use App\Models\SubjectParticipationReason;
use App\Models\SubjectParticipationState;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\AccumulatedBreakdown;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Services\Assessment\AssessmentSummaryQuery;
use App\Services\Assessment\BuildClassElements;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ContinuousAssessment;
use App\Services\Assessment\CoverageExplanation;
use App\Services\Assessment\EvaluationSheetReadiness;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentItemAnalysis;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Assessment\RecordScores;
use App\Services\Assessment\WriteInstrumentResults;
use App\Services\Export\ContinuousResultsSource;
use App\Services\Export\InovarCodeResolver;
use App\Services\Reporting\ClassDocuments\InstrumentGrid;
use App\Services\Reporting\ClassDocuments\InstrumentGridOptions;
use App\Services\Reporting\CreateReport;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\EntitlementsSeeder;
use Database\Seeders\InstrumentTypesSeeder;
use Database\Seeders\SystemScalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cada estado com a sua identidade em cada superfície (DEC-RESP-20261225-L, 13.6), SEM MUDAR NENHUM
 * NÚMERO: só os rótulos, as marcas e as frases. Uma turma fictícia, um elemento com duas questões de 10
 * e um bónus de 5, um aluno por situação.
 *
 *  1 classificado · 2 dispensado com bónus em branco · 3 entrou depois · 4 entrou depois e tem
 *  um valor lançado (Q1) · 5 já tinha saído · 6 não frequentava · 7 parcial (uma questão por avaliar) ·
 *  8 faltou a tudo · 9 transferido sem data de saída (validação A, 3.6) · 10 o mesmo, com classificações (M2) ·
 *  11 o mesmo, com uma questão normal em branco
 */
class StatePresentationTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(SystemScalesSeeder::class);
        $this->seed(InstrumentTypesSeeder::class);

        $this->asTenant(function (): void {
            $year = AcademicYear::create([
                'label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30',
                'status' => 'active', 'country_code' => 'PT',
            ]);
            $year->periods()->create([
                'label' => '1.º Período', 'kind' => 'term', 'sequence' => 1,
                'starts_on' => '2026-09-14', 'ends_on' => '2026-12-19', 'status' => 'open',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício', 'description' => '13.6'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Leitura', 'weight' => 100]],
                ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '8.º Y',
                'grade_level' => '8.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            foreach (range(1, 11) as $n) {
                app(StudentEnrollmentService::class)->enrollNew($class, [
                    'name' => "Ficticio {$n}", 'class_number' => $n,
                    'enrolled_on' => in_array($n, [3, 4], true) ? '2026-11-02' : '2026-09-14',
                ]);
            }

            $domain = Domain::where('name', 'Leitura')->firstOrFail();
            $allocation = [['domain_id' => $domain->id, 'allocation_percent' => 100]];
            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $year->periods()->firstOrFail()->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste estados', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 20,
            ], [
                ['code' => 'Q1', 'points_possible' => 10, 'domains' => $allocation],
                ['code' => 'Q2', 'points_possible' => 10, 'domains' => $allocation],
                ['code' => 'B', 'points_possible' => 5, 'domains' => $allocation, 'is_bonus' => true],
            ]);

            $items = $instrument->items()->orderBy('sequence')->get()->values();
            $enrollments = $class->enrollments()->get()->keyBy('class_number');
            $cell = fn (int $number, int $position, ResultState $state, ?float $points = null): array => [
                'enrollment_id' => $enrollments[$number]->id,
                'instrument_item_id' => $items[$position]->id,
                'result_state' => $state->value,
                ...($points === null ? [] : ['points_earned' => $points]),
            ];

            app(RecordScores::class)->save($instrument, [
                $cell(1, 0, ResultState::Assessed, 8.0), $cell(1, 1, ResultState::Assessed, 6.0),
                $cell(2, 0, ResultState::Exempt), $cell(2, 1, ResultState::Exempt),
                // Q1 (decisão pendente): o professor lançou um valor a quem entrou depois.
                $cell(4, 0, ResultState::Assessed, 7.0),
                $cell(7, 0, ResultState::Assessed, 5.0),
                // Faltou a tudo (D-6).
                $cell(8, 0, ResultState::Absent), $cell(8, 1, ResultState::Absent),
                // M2: transferido sem data de saída, mas COM classificações lançadas antes.
                $cell(10, 0, ResultState::Assessed, 9.0), $cell(10, 1, ResultState::Assessed, 9.0),
                // O mesmo, com uma questão normal em branco (linha fechada incompleta).
                $cell(11, 0, ResultState::Assessed, 6.0),
            ], $this->teacher);

            Enrollment::whereKey($enrollments[5]->id)->update(['left_on' => '2026-10-01']);
            // Validação A, 3.6: um «TR» importado sem data de saída — a linha não aceita classificações (E09).
            Enrollment::whereKey($enrollments[9]->id)->update(['status' => 'transferred_out', 'left_on' => null]);
            Enrollment::whereKey($enrollments[10]->id)->update(['status' => 'transferred_out', 'left_on' => null]);
            Enrollment::whereKey($enrollments[11]->id)->update(['status' => 'transferred_out', 'left_on' => null]);
            SubjectParticipation::create([
                'enrollment_id' => $enrollments[6]->id, 'state' => SubjectParticipationState::NotAttending,
                'reason' => SubjectParticipationReason::AlternativeSubject, 'reason_detail' => 'PLNM',
                'effective_from' => '2026-10-01', 'effective_until' => null,
            ]);
        });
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

    private function instrument(): Instrument
    {
        return Instrument::where('title', 'Teste estados')->firstOrFail();
    }

    /** @return array<int, Enrollment> */
    private function enrollments(): array
    {
        return SchoolClass::where('label', '8.º Y')->firstOrFail()->enrollments()->get()->keyBy('class_number')->all();
    }

    #[Test]
    public function the_reason_why_the_element_does_not_apply_travels_with_the_points(): void
    {
        $this->asTenant(function (): void {
            $instrument = $this->instrument();
            $enrollments = $this->enrollments();
            $points = app(InstrumentPointsSummary::class)->forInstrument($instrument, $enrollments, StudentItemScore::where('instrument_id', $instrument->id)->get());

            $this->assertSame('late_entry', $points[$enrollments[3]->id]['not_applicable_reason']);
            $this->assertSame('late_entry', $points[$enrollments[4]->id]['not_applicable_reason']);
            $this->assertSame('left', $points[$enrollments[5]->id]['not_applicable_reason']);
            $this->assertSame('not_attending', $points[$enrollments[6]->id]['not_applicable_reason']);
            $this->assertTrue($points[$enrollments[6]->id]['not_attending']);
            $this->assertFalse($points[$enrollments[5]->id]['not_attending']);
            $this->assertArrayNotHasKey('not_applicable_reason', $points[$enrollments[1]->id]);
        });
    }

    #[Test]
    public function the_results_screen_says_not_applicable_with_the_reason(): void
    {
        $this->asTenant(function (): void {
            $cells = app(BuildResultsAnalysis::class)->officialCells($this->instrument())['students'];
            $enrollments = $this->enrollments();

            $this->assertSame('Não aplicável — entrou depois', $cells[$enrollments[3]->id]['status_label']);
            $this->assertSame('Não aplicável — já tinha saído', $cells[$enrollments[5]->id]['status_label']);
            $this->assertSame('Não aplicável — não frequentava a disciplina', $cells[$enrollments[6]->id]['status_label']);
            $this->assertSame('out_of_scope', $cells[$enrollments[6]->id]['status']);
            // O número não muda: quem não é abrangido continua sem valor.
            $this->assertNull($cells[$enrollments[4]->id]['global']['value']);
        });
    }

    #[Test]
    public function the_results_workbook_names_every_state_without_touching_a_number(): void
    {
        $rows = $this->asTenant(function (): array {
            $path = storage_path('framework/testing/estados-resultados.xlsx');
            app(WriteInstrumentResults::class)->write($this->instrument(), $path);
            $sheet = IOFactory::load($path)->getSheetByName(WriteInstrumentResults::SHEET);
            $this->assertNotNull($sheet);

            $rows = [];
            foreach (range(3, 10) as $row) {
                $rows[(int) $sheet->getCell('A'.$row)->getValue()] = [
                    'Q1' => $sheet->getCell('C'.$row)->getValue(),
                    'Q2' => $sheet->getCell('D'.$row)->getValue(),
                    'B' => $sheet->getCell('E'.$row)->getValue(),
                    'percent' => $sheet->getCell('I'.$row)->getValue(),
                    'classification' => $sheet->getCell('J'.$row)->getValue(),
                    'note_Q1' => $sheet->getComment('C'.$row)->getText()->getPlainText(),
                    'note_percent' => $sheet->getComment('I'.$row)->getText()->getPlainText(),
                ];
            }
            unlink($path);

            return $rows;
        });

        // Classificado: os números como sempre; o bónus em branco diz «Por avaliar».
        $this->assertEquals(8, $rows[1]['Q1']);
        $this->assertEquals(6, $rows[1]['Q2']);
        $this->assertSame('Por avaliar', $rows[1]['B']);
        $this->assertEqualsWithDelta(0.7, (float) $rows[1]['percent'], 0.000001);

        // Dispensado: o bónus em branco continua «Por avaliar» — a conclusão assistida ainda o pede.
        $this->assertSame('Dispensado', $rows[2]['Q1']);
        $this->assertSame('Por avaliar', $rows[2]['B']);

        // Faltou a tudo (B2): o bónus não se aplica e nunca é pedido.
        $this->assertSame('Ausente', $rows[8]['Q1']);
        $this->assertSame('Não aplicável', $rows[8]['B']);

        // a / b / c: «Não aplicável» com o motivo, em cada questão e na classificação.
        $this->assertSame('Não aplicável — entrou depois', $rows[3]['Q1']);
        $this->assertSame('Não aplicável — entrou depois', $rows[3]['classification']);
        $this->assertSame('Não aplicável — já tinha saído', $rows[5]['Q2']);
        $this->assertSame('Não aplicável — não frequentava a disciplina', $rows[6]['Q1']);
        $this->assertSame('Não aplicável — não frequentava a disciplina', $rows[6]['classification']);

        // Q1: o valor lançado fica como está, com uma nota a dizer que não conta.
        $this->assertEquals(7, $rows[4]['Q1']);
        $this->assertStringContainsString('Não conta', $rows[4]['note_Q1']);
        $this->assertSame('Não aplicável — entrou depois', $rows[4]['Q2']);
        $this->assertNull($rows[4]['percent']);

        // Parcial (A14): o número igual, «parcial» ao lado da menção e numa nota.
        $this->assertSame('Por avaliar', $rows[7]['Q2']);
        $this->assertEqualsWithDelta(0.5, (float) $rows[7]['percent'], 0.000001);
        $this->assertStringEndsWith('(parcial)', (string) $rows[7]['classification']);
        $this->assertStringContainsString('Parcial', $rows[7]['note_percent']);
    }

    #[Test]
    public function a_blank_bonus_of_a_full_absence_is_not_por_avaliar_and_the_rest_is_what_the_conclusion_asks(): void
    {
        $this->asTenant(function (): void {
            $instrument = $this->instrument();
            $enrollments = $this->enrollments();

            $summary = app(AssessmentSummaryQuery::class)->summaryFor($instrument);
            $students = collect($summary['students'])->keyBy('enrollment_id');
            // O dispensado com o bónus em branco continua «Por avaliar»: a conclusão ainda lho pede (a
            // regra da conclusão não muda nesta PR).
            $this->assertSame('pending', $students[$enrollments[2]->id]['state_key']);
            $this->assertSame('absent', $students[$enrollments[8]->id]['state_key']);
            $this->assertSame('Por avaliar', $students[$enrollments[7]->id]['state_label']);

            $notApplicable = collect($summary['nonApplicableStudents'])->keyBy('enrollment_id');
            $this->assertSame('late_entry', $notApplicable[$enrollments[3]->id]['not_applicable_reason']);
            $this->assertSame('not_attending', $notApplicable[$enrollments[6]->id]['not_applicable_reason']);

            // A conclusão não muda: pede o bónus do dispensado (e escreve o «sem bónus»), nunca o de quem faltou.
            $completion = app(InstrumentCompleteness::class)->completion($instrument);
            $asked = array_column($completion['empty_bonus_cells'], 'enrollment_id');
            $this->assertContains($enrollments[1]->id, $asked);
            $this->assertContains($enrollments[2]->id, $asked);
            $this->assertNotContains($enrollments[8]->id, $asked);

            // Análise por questão: como antes — o bónus em branco de quem faltou conta como falta (B2).
            $bonus = collect(app(InstrumentItemAnalysis::class)->forInstrument($instrument)['questions'])->firstWhere('code', 'B');
            $this->assertSame(0, $bonus['not_applicable']);
            // 1, 2, 7 e os três transferidos sem data de saída (o roster da análise segue as datas, como antes).
            $this->assertSame(6, $bonus['pending']);
            $this->assertSame(1, $bonus['absent']);

            // PDF do elemento: «N/A» no bónus de quem faltou (nunca pedido), «—» no do dispensado (ainda pedido).
            $grid = app(InstrumentGrid::class)->build($instrument, new InstrumentGridOptions);
            $row = fn (string $number): array => collect($grid['blocks'][0]['rows'])->first(fn (array $candidate): bool => (string) $candidate['number'] === $number);
            $this->assertSame('N/A', $row('8')['cells'][2]['text']);
            $this->assertSame('—', $row('2')['cells'][2]['text']);
            $this->assertContains('Não aplicável', array_column($grid['legend']['states'], 'label'));
            $this->assertStringContainsString('não lhes é aplicável', (string) $grid['excluded_note']);
            $this->assertStringContainsString('entrou depois (2)', (string) $grid['excluded_note']);
        });
    }

    #[Test]
    public function the_pauta_the_synopsis_and_the_accumulated_detail_name_the_reason_and_never_enrolment_for_non_attendance(): void
    {
        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º Y')->firstOrFail();
            $period = $class->academicYear->periods()->firstOrFail();
            $enrollments = $this->enrollments();
            $domain = Domain::where('name', 'Leitura')->firstOrFail();

            // Pauta: o motivo cru viaja com o motivo do «não aplicável».
            $sheet = collect(app(BuildEvaluationSheet::class)->for($class, $period, ClassificationScope::Period, withElements: true)['students'])->keyBy('enrollment_id');
            $reasons = fn (int $number): array => $sheet[$enrollments[$number]->id]['domains'][0]['elements'][0]['reasons'] ?? [];
            $this->assertSame([['reason' => 'not_applicable_to_enrollment', 'item_count' => 3, 'not_applicable_reason' => 'not_attending']], $reasons(6));
            $this->assertSame('left', $reasons(5)[0]['not_applicable_reason']);
            $this->assertSame('late_entry', $reasons(3)[0]['not_applicable_reason']);

            // Quadro Síntese: a mesma palavra.
            $byStudent = app(BuildClassElements::class)->for($class, collect([$period]))['by_student'];
            $label = fn (int $number): string => $byStudent[$enrollments[$number]->id][0]['state_label'];
            $this->assertSame('Não aplicável — não frequentava a disciplina', $label(6));
            $this->assertSame('Não aplicável — já tinha saído', $label(5));
            $this->assertSame('Não aplicável — entrou depois', $label(3));

            // Detalhe do acumulado.
            $excluded = app(AccumulatedBreakdown::class)->for($class, $period, $enrollments[6], $domain->id)['excluded'];
            $this->assertSame(['Não aplicável — não frequentava a disciplina'], array_values(array_unique(array_column($excluded, 'reason_label'))));
        });
    }

    #[Test]
    public function the_student_page_names_the_state_of_an_element_without_a_result(): void
    {
        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º Y')->firstOrFail();
            $enrollments = $this->enrollments();

            $recent = fn (int $number): array => collect(app(BuildStudentProgress::class)->for($class, $enrollments[$number])['recentInstruments'])->firstWhere('title', 'Teste estados');

            $this->assertSame('not_attending', $recent(6)['not_applicable_reason']);
            $this->assertSame('left', $recent(5)['not_applicable_reason']);
            $this->assertArrayNotHasKey('pending', $recent(6));
            $this->assertArrayNotHasKey('not_applicable_reason', $recent(2));
            $this->assertArrayNotHasKey('pending', $recent(2));
            $this->assertArrayNotHasKey('not_applicable_reason', $recent(1));
            $this->assertArrayNotHasKey('pending', $recent(1));
        });
    }

    #[Test]
    public function the_individual_report_says_why_elements_did_not_apply(): void
    {
        $bodies = $this->asTenant(function (): array {
            $class = SchoolClass::where('label', '8.º Y')->firstOrFail();
            $period = $class->academicYear->periods()->firstOrFail();
            $enrollments = $this->enrollments();
            $body = fn (int $number): string => (string) app(CreateReport::class)->forStudent($enrollments[$number], $this->teacher, $period)
                ->sections()->get()->first(fn ($section): bool => ($section->key instanceof \BackedEnum ? $section->key->value : (string) $section->key) === 'student_identification')?->body;

            return [3 => $body(3), 5 => $body(5), 6 => $body(6), 1 => $body(1)];
        });

        $this->assertStringContainsString('não realizou os instrumentos anteriores à sua entrada', $bodies[3]);
        $this->assertStringContainsString('depois da sua saída da turma não lhe são aplicáveis', $bodies[5]);
        $this->assertStringContainsString('não frequentou a disciplina', $bodies[6]);
        $this->assertStringNotContainsString('não frequentou a disciplina', $bodies[1]);
        $this->assertStringNotContainsString('anteriores à sua entrada', $bodies[1]);
    }

    /** D-6, achado da revisão da #485: a grelha de Resultados diz «Faltou» como a Pauta e o Quadro Síntese. */
    #[Test]
    public function the_results_grid_carries_the_full_absence_beside_the_unchanged_number(): void
    {
        $this->seed(EntitlementsSeeder::class);
        [$classUlid, $periodUlid, $absentUlid, $presentUlid] = $this->asTenant(function (): array {
            $class = SchoolClass::where('label', '8.º Y')->firstOrFail();
            $enrollments = $this->enrollments();

            return [$class->ulid, $class->academicYear->periods()->firstOrFail()->ulid, $enrollments[8]->ulid, $enrollments[1]->ulid];
        });

        $this->actingAs($this->teacher)->get("/classes/{$classUlid}/results/{$periodUlid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('results/Show')->where('rows', function ($rows) use ($absentUlid, $presentUlid): bool {
                $rows = collect($rows)->keyBy('enrollment_ulid');
                $absent = $rows[$absentUlid];

                $this->assertSame('absent', $absent['full_absence']);
                $this->assertSame('absent', $absent['domains'][0]['full_absence']);
                // O número é o do motor: com faltas excluídas, sem valor; com faltas a zero, 0.
                $this->assertContains($absent['overall'], [null, '0.000000']);
                $this->assertArrayNotHasKey('full_absence', $rows[$presentUlid]);
                $this->assertArrayNotHasKey('full_absence', $rows[$presentUlid]['domains'][0]);

                return true;
            }));
    }

    // ================================================== fix/coerencia-2 (DEC-RESP-20261225-L, fila de coerência)

    /** Validação A, 3.6: o transferido sem data de saída conta da mesma maneira nos três ecrãs. */
    #[Test]
    public function a_student_who_left_without_an_exit_date_is_out_of_the_correction_on_every_screen(): void
    {
        $this->asTenant(function (): void {
            $instrument = $this->instrument();
            $enrollments = $this->enrollments();
            $summary = app(AssessmentSummaryQuery::class)->summaryFor($instrument);

            // «Avaliações»: fora da contagem, listado à parte com o selo da grelha.
            $this->assertNotContains($enrollments[9]->id, array_column($summary['students'], 'enrollment_id'));
            $out = collect($summary['nonApplicableStudents'])->keyBy('enrollment_id');
            $this->assertSame('Saiu da turma — sem data de saída', $out[$enrollments[9]->id]['locked_label']);
            // A mesma contagem que a conclusão (InstrumentCompleteness), em todos os casos — também quando há
            // classificações (o n.º 10 mostra-se, com a nota, mas não entra nas contas).
            $this->assertSame(app(InstrumentCompleteness::class)->for($instrument)['applicable'], $summary['summary']['applicable']);

            // Resultados: o mesmo nome, em vez de «Por avaliar»; o número fica o do motor (nenhum).
            $cells = app(BuildResultsAnalysis::class)->officialCells($instrument)['students'];
            $this->assertSame('Saiu da turma — sem data de saída', $cells[$enrollments[9]->id]['status_label']);
            $this->assertNull($cells[$enrollments[9]->id]['global']['value']);
        });
    }

    /** Validação B, N4: «Preparar fecho» não diz «Sem elementos avaliados — Resolver» de quem faltou ou entrou depois. */
    #[Test]
    public function preparar_fecho_names_the_absence_and_the_not_applicable_instead_of_sem_elementos(): void
    {
        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º Y')->firstOrFail();
            $period = $class->academicYear->periods()->firstOrFail();
            $enrollments = $this->enrollments();
            $sheet = app(BuildEvaluationSheet::class)->for($class, $period);
            $readiness = app(EvaluationSheetReadiness::class)->for($class, $period, $sheet, true);
            $lines = collect($readiness['students'])->mapWithKeys(fn (array $student): array => [$student['name'] => $student['pending']]);

            $absent = collect($lines['Ficticio 8'])->firstWhere('action', 'results');
            $this->assertSame('Faltou a todos os elementos deste momento', $absent['label']);
            $this->assertSame('view', $absent['verb']);
            $this->assertSame('attention', $absent['state'], 'o estado da linha (e as contagens) ficam como estavam');

            $late = collect($lines['Ficticio 3'])->firstWhere('action', 'results');
            $this->assertStringStartsWith('Não aplicável', $late['label']);
            $this->assertSame('view', $late['verb']);
        });
    }

    /** Validação B, N3: a pré-visualização do INOVAR diz «Faltou» ao lado da menção ou da célula por preencher. */
    #[Test]
    public function the_inovar_reading_carries_the_full_absence_beside_the_mention(): void
    {
        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º Y')->firstOrFail();
            $period = $class->academicYear->periods()->firstOrFail();
            $enrollments = $this->enrollments();
            $domain = Domain::where('name', 'Leitura')->firstOrFail();

            $cells = (new ContinuousResultsSource(
                $class, $period, app(ClassResultsCalculator::class), app(CoverageExplanation::class),
                app(ContinuousAssessment::class), app(InovarCodeResolver::class),
            ))->cells();

            $this->assertSame('absent', $cells[$enrollments[8]->id][$domain->id]['full_absence']);
            $this->assertArrayNotHasKey('full_absence', $cells[$enrollments[1]->id][$domain->id] ?? []);
        });
    }

    /** Validação B, N2: «Ao longo do ano» lê «Faltou» de cada momento. */
    #[Test]
    public function the_year_timeline_carries_the_full_absence_of_each_moment(): void
    {
        // «Ao longo do ano» é Pro (análise avançada).
        $this->seed(EntitlementsSeeder::class);
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->id],
            ['plan_id' => Plan::where('key', 'pro')->firstOrFail()->id, 'status' => SubscriptionStatus::Active, 'starts_at' => now()->subYear(), 'ends_at' => null],
        );
        app(Entitlements::class)->flush();

        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º Y')->firstOrFail();
            $enrollments = $this->enrollments();
            $timeline = app(BuildAssessmentTimeline::class)->for($class);
            $students = collect($timeline['students'])->keyBy('enrollment_ulid');

            $absent = collect($students[$enrollments[8]->ulid]['cells'])->first();
            $this->assertSame('absent', $absent['result']['full_absence']);
            $present = collect($students[$enrollments[1]->ulid]['cells'])->first();
            $this->assertArrayNotHasKey('full_absence', $present['result']);
        });
    }

    // ============================================== revisão da #498 (correções da coordenação)

    /** M2: o transferido sem data de saída que TEM classificações continua a contar, com a nota do que falta. */
    #[Test]
    public function a_student_who_left_without_an_exit_date_but_has_marks_still_counts_and_says_what_is_missing(): void
    {
        $this->asTenant(function (): void {
            $instrument = $this->instrument();
            $enrollments = $this->enrollments();
            $summary = app(AssessmentSummaryQuery::class)->summaryFor($instrument);
            $students = collect($summary['students'])->keyBy('enrollment_id');

            $this->assertArrayHasKey($enrollments[10]->id, $students->all());
            $this->assertSame('assessed', $students[$enrollments[10]->id]['state_key'], 'o bónus em branco de uma linha fechada não fica «por avaliar»');
            $this->assertStringContainsString('continuam a contar', $students[$enrollments[10]->id]['locked_note']);
            $this->assertStringContainsString('data de saída', $students[$enrollments[10]->id]['locked_note']);
            $this->assertNotContains($enrollments[10]->id, array_column($summary['nonApplicableStudents'], 'enrollment_id'));

            // Linha fechada com uma questão normal em branco: nunca «Corrigida».
            $this->assertSame('incomplete', $students[$enrollments[11]->id]['state_key']);
            $this->assertNotSame('Corrigida', $students[$enrollments[11]->id]['state_label']);

            // O resumo conta o mesmo que a conclusão, com ou sem classificações nas linhas fechadas.
            $this->assertSame(app(InstrumentCompleteness::class)->for($instrument)['applicable'], $summary['summary']['applicable']);

            // Resultados: o valor do motor, como sempre, e não um rótulo de «saiu».
            $cells = app(BuildResultsAnalysis::class)->officialCells($instrument)['students'];
            $this->assertSame('90.0', $cells[$enrollments[10]->id]['global']['value']);
            $this->assertStringNotContainsString('Saiu da turma', (string) $cells[$enrollments[10]->id]['status_label']);
        });
    }

    /** A1/N4: o PDF do elemento corta a partir do valor exato, como os ecrãs — nunca 72,4 % para 72,35 %. */
    #[Test]
    public function the_element_pdf_cuts_the_exact_value_like_every_screen(): void
    {
        $grid = app(InstrumentGrid::class);
        $percent = new \ReflectionMethod($grid, 'percent');

        $this->assertSame('72,3 %', $percent->invoke($grid, ['value' => '72.4', 'value_precise' => null, 'exact' => '72.350000']));
        $this->assertSame('49,45 %', $percent->invoke($grid, ['value' => '49.5', 'value_precise' => '49.45', 'exact' => '49.459999']));
        $this->assertNull($percent->invoke($grid, ['value' => null, 'value_precise' => null, 'exact' => null]));
    }

    /** A1: o XLSX guarda o valor exato e diz, na própria folha, que o Excel arredonda o que mostra. */
    #[Test]
    public function the_results_workbook_keeps_exact_values_and_says_excel_rounds_the_display(): void
    {
        $note = $this->asTenant(function (): string {
            $path = storage_path('framework/testing/estados-nota.xlsx');
            app(WriteInstrumentResults::class)->write($this->instrument(), $path);
            $sheet = IOFactory::load($path)->getSheetByName(WriteInstrumentResults::SHEET);
            $this->assertNotNull($sheet);
            $text = $sheet->getComment('I1')->getText()->getPlainText();
            unlink($path);

            return $text;
        });

        $this->assertSame(WriteInstrumentResults::EXACT_VALUES_NOTE, $note);
        $this->assertStringContainsString('arredonda', $note);
    }
}

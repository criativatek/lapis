<?php

namespace Tests\Feature\Interventions;

use App\Models\EvaluationAdaptationCode;
use App\Models\Intervention;
use App\Models\InterventionType;
use App\Models\LegalMappingSource;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Interventions\AssessmentAdaptations;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contributo 3 (2026-12-13), pelos formulários: escolher uma medida ou adaptação que a
 * lei nomeia e nenhum tipo pedagógico representa («measure:…», «adaptation:…») grava o
 * mesmo que «Adicionar medida» da Caracterização sempre gravou — tipo «Outro», a
 * designação estampada e o enquadramento à mão — na redação da data de início; e as
 * medidas registadas mostram «grupo · designação · referência» pela sua própria redação.
 *
 * `travelTo` SEMPRE antes de criar dados.
 */
class MeasureCatalogueEntriesTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private SchoolClass $class;

    /** @var list<int> */
    private array $enrollments;

    private function boot(string $now): void
    {
        $this->travelTo($now);
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        [$this->class, $this->enrollments] = $this->inTenant(function (): array {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();

            return [$class, $class->enrollments()->orderBy('class_number')->pluck('id')->all()];
        });
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    /**
     * @param  list<string>  $choices
     * @param  array<string, mixed>  $overrides
     */
    private function store(array $choices, string $startedOn, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->teacher)->postJson("/classes/{$this->class->ulid}/interventions", array_merge([
            'target_type' => 'student',
            'enrollment_ids' => [$this->enrollments[0]],
            'intervention_types' => $choices,
            'domain_relation' => 'none',
            'started_on' => $startedOn,
            'available_for_reports' => true,
        ], $overrides));
    }

    #[Test]
    public function a_legal_measure_with_no_type_of_its_own_is_recorded_by_name_without_a_description(): void
    {
        $this->boot('2026-12-10 10:00:00');

        $this->store(['measure:subject_by_subject_year_attendance'], '2026-12-10')->assertRedirect();

        $this->inTenant(function (): void {
            $intervention = Intervention::with('supportMeasures')->sole();

            $this->assertSame(InterventionType::Other, $intervention->intervention_type);
            $this->assertSame('Frequência do ano de escolaridade por disciplinas', $intervention->intervention_type_label);
            $this->assertSame(SupportMeasureCode::SubjectBySubjectYearAttendance, $intervention->support_measure_code);
            $this->assertSame(SupportMeasureLevel::Additional, $intervention->support_measure_level);
            $this->assertSame(LegalMappingSource::Manual, $intervention->legal_mapping_source);
            $this->assertSame('pt-inclusive-education-2018', $intervention->legal_framework_code);
            $this->assertSame([SupportMeasureCode::SubjectBySubjectYearAttendance], $intervention->supportMeasures->pluck('support_measure_code')->all());
        });
    }

    #[Test]
    public function a_measure_recorded_by_name_is_edited_without_being_asked_for_a_description(): void
    {
        $this->boot('2026-12-10 10:00:00');
        $this->store(['measure:subject_by_subject_year_attendance'], '2026-12-10')->assertRedirect();
        $ulid = $this->inTenant(fn (): string => Intervention::sole()->ulid);

        // O formulário de edição reenvia o enquadramento que carregou.
        $this->actingAs($this->teacher)->putJson("/interventions/{$ulid}", [
            'target_type' => 'student',
            'enrollment_ids' => [$this->enrollments[0]],
            'intervention_type' => InterventionType::Other->value,
            'domain_relation' => 'none',
            'started_on' => '2026-12-10',
            'objective' => 'Frequentar Português e Matemática no 7.º ano.',
            'available_for_reports' => true,
            'support_measures' => [['level' => 'additional', 'code' => 'subject_by_subject_year_attendance']],
        ])->assertRedirect();

        $this->inTenant(function (): void {
            $intervention = Intervention::sole();
            $this->assertSame('Frequentar Português e Matemática no 7.º ano.', $intervention->objective);
            $this->assertSame(SupportMeasureCode::SubjectBySubjectYearAttendance, $intervention->support_measure_code);
        });

        // Um «Outro» sem medida nem adaptação continua a pedir a descrição.
        $this->store([InterventionType::Other->value], '2026-12-10')->assertUnprocessable()->assertJsonValidationErrors('description');
    }

    #[Test]
    public function a_new_other_framed_by_hand_as_a_named_measure_or_adaptation_needs_no_description(): void
    {
        $this->boot('2026-12-10 10:00:00');

        // «Outro» com uma medida escolhida à mão no enquadramento: a designação diz o que é.
        $this->store([InterventionType::Other->value], '2026-12-10', [
            'legal_framing' => 'manual',
            'support_measures' => [['code' => SupportMeasureCode::SubjectBySubjectYearAttendance->value]],
        ])->assertRedirect();

        // E com uma adaptação ao processo de avaliação.
        $this->store([InterventionType::Other->value], '2026-12-10', [
            'enrollment_ids' => [$this->enrollments[1]],
            'legal_framing' => 'manual',
            'evaluation_adaptation_code' => EvaluationAdaptationCode::SupervisedBreaks->value,
        ])->assertRedirect();

        $this->inTenant(function (): void {
            $rows = Intervention::orderBy('id')->get();

            $this->assertCount(2, $rows);
            $this->assertSame([InterventionType::Other, InterventionType::Other], $rows->pluck('intervention_type')->all());
            $this->assertSame([null, null], $rows->pluck('description')->all());
            $this->assertSame(SupportMeasureCode::SubjectBySubjectYearAttendance, $rows[0]->support_measure_code);
            $this->assertSame(EvaluationAdaptationCode::SupervisedBreaks, $rows[1]->evaluation_adaptation_code);
        });

        // «Sem enquadramento» não nomeia nada: a descrição volta a ser obrigatória.
        $this->store([InterventionType::Other->value], '2026-12-10', [
            'legal_framing' => 'none',
            'support_measures' => [['code' => SupportMeasureCode::SubjectBySubjectYearAttendance->value]],
        ])->assertUnprocessable()->assertJsonValidationErrors('description');
    }

    #[Test]
    public function an_entry_is_checked_against_the_wording_of_its_start_date(): void
    {
        $this->boot('2026-12-10 10:00:00');

        // As tutorias psicopedagógicas só existem na redação de 2027.
        $this->store(['measure:psychopedagogical_tutoring'], '2026-12-10')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('intervention_types.0');
        // O plano individual de transição foi revogado em 2027.
        $this->store(['measure:individual_transition_plan'], '2027-01-15')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('intervention_types.0');
        // Um valor que não é do catálogo nunca passa.
        $this->store(['measure:inventada'], '2026-12-10')->assertUnprocessable();

        $this->store(['measure:psychopedagogical_tutoring'], '2027-01-15')->assertRedirect();

        $this->inTenant(function (): void {
            $intervention = Intervention::sole();

            $this->assertSame('pt-inclusive-education-2027', $intervention->legal_framework_code);
            $this->assertSame(SupportMeasureLevel::Universal, $intervention->support_measure_level);
        });
    }

    #[Test]
    public function an_adaptation_entry_is_recorded_with_its_code_and_reaches_the_assessment_notice(): void
    {
        $this->boot('2026-12-10 10:00:00');

        // Uma entrada e um tipo, no mesmo lote: cada um com o seu enquadramento.
        $this->store(['adaptation:supervised_breaks', InterventionType::ExtraTime->value], '2026-12-10')->assertRedirect();

        $this->inTenant(function (): void {
            $rows = Intervention::orderBy('id')->get();

            $this->assertSame(EvaluationAdaptationCode::SupervisedBreaks, $rows[0]->evaluation_adaptation_code);
            $this->assertSame('Pausas vigiadas', $rows[0]->intervention_type_label);
            $this->assertNull($rows[0]->support_measure_level);
            $this->assertSame(EvaluationAdaptationCode::ExtraTime, $rows[1]->evaluation_adaptation_code);
            $this->assertSame(InterventionType::ExtraTime, $rows[1]->intervention_type);

            $adaptations = app(AssessmentAdaptations::class)->forClass($this->class);

            $this->assertSame([
                'Pausas vigiadas · art. 28.º, n.º 2, al. i)',
                'Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)',
            ], $adaptations['students'][0]['adaptations']);
        });
    }

    #[Test]
    public function the_shortcut_marks_the_same_catalogue_option_as_the_list(): void
    {
        $this->boot('2026-12-10 10:00:00');

        // O atalho «Tempo suplementar» é o valor do tipo do catálogo: gravar pelo
        // atalho ou pela lista é o mesmo pedido, e o mesmo registo.
        $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}/interventions")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('types', fn ($types): bool => collect($types)->firstWhere('shortcut', 1)['value'] === InterventionType::ExtraTime->value)
                ->where('catalogueEntries', fn ($entries): bool => collect($entries)->every(fn (array $entry): bool => $entry['shortcut'] === null)));

        $this->store([InterventionType::ExtraTime->value], '2026-12-10')->assertRedirect();

        $this->inTenant(fn () => $this->assertSame(1, Intervention::where('evaluation_adaptation_code', EvaluationAdaptationCode::ExtraTime->value)->count()));
    }

    #[Test]
    public function measures_already_recorded_keep_their_code_and_wording_and_show_their_reference(): void
    {
        $this->boot('2026-12-10 10:00:00');

        $this->store([InterventionType::SeparateRoomAssessment->value], '2026-12-10')->assertRedirect();
        $this->store(['measure:structured_teaching_methodologies'], '2026-12-10')->assertRedirect();

        $this->travelTo('2027-02-01 10:00:00');
        $this->store(['measure:structured_teaching_methodologies'], '2027-02-01')->assertRedirect();

        $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}/interventions")
            ->assertInertia(function (AssertableInertia $page): void {
                $rows = collect($page->toArray()['props']['interventions'])->keyBy(fn (array $row): string => $row['started_on'].' '.$row['intervention_type_label']);

                $room = $rows['2026-12-10 Realização de prova em sala à parte']['legal_references'][0];
                $this->assertSame('Adaptações ao processo de avaliação — artigo 28.º', $room['group_label']);
                $this->assertSame('Utilização de sala separada', $room['label']);
                $this->assertSame('art. 28.º, n.º 2, al. h)', $room['reference']);

                // O mesmo código em duas redações: cada registo lê a sua.
                $old = $rows['2026-12-10 Desenvolvimento de metodologias e estratégias de ensino estruturado']['legal_references'][0];
                $new = $rows['2027-02-01 Implementação de metodologias e estratégias de ensino estruturado']['legal_references'][0];
                $this->assertSame('Desenvolvimento de metodologias e estratégias de ensino estruturado', $old['label']);
                $this->assertSame('DL 54/2018, na redação do DL 62/2023', $old['wording']);
                $this->assertSame('Implementação de metodologias e estratégias de ensino estruturado', $new['label']);
                $this->assertSame('DL 54/2018, na redação do DL 208/2026', $new['wording']);
                $this->assertSame('art. 10.º, n.º 4, al. d)', $new['reference']);
            });

        // Nada foi re-estampado nem reclassificado.
        $this->inTenant(function (): void {
            $this->assertSame(
                ['pt-inclusive-education-2018', 'pt-inclusive-education-2018', 'pt-inclusive-education-2027'],
                Intervention::orderBy('id')->pluck('legal_framework_code')->all(),
            );
            $this->assertSame(
                [EvaluationAdaptationCode::SeparateRoom->value, null, null],
                Intervention::orderBy('id')->get()->map(fn (Intervention $row): ?string => $row->evaluation_adaptation_code?->value)->all(),
            );
        });
    }

    #[Test]
    public function the_form_offers_the_entries_and_grouped_adaptations_of_each_wording(): void
    {
        $this->boot('2026-12-10 10:00:00');

        $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}/interventions")
            ->assertInertia(function (AssertableInertia $page): void {
                $versions = collect($page->toArray()['props']['legalFrameworkVersions'])->keyBy('code');
                $entries2018 = array_column($versions['pt-inclusive-education-2018']['entries'], 'value');
                $entries2027 = array_column($versions['pt-inclusive-education-2027']['entries'], 'value');

                $this->assertContains('measure:individual_transition_plan', $entries2018);
                $this->assertNotContains('measure:individual_transition_plan', $entries2027);
                $this->assertContains('adaptation:enlarged_tests', $entries2027);
                $this->assertNotContains('adaptation:enlarged_tests', $entries2018);

                $levels = $versions['pt-inclusive-education-2027']['supportMeasureLevels'];
                $this->assertSame('Medidas adicionais — artigo 10.º', $levels[2]['group_label']);
                $adaptation = collect($versions['pt-inclusive-education-2027']['evaluationAdaptations'])->firstWhere('value', 'separate_room');
                $this->assertSame('art. 28.º, n.º 2, al. h)', $adaptation['short_citation']);
                $this->assertSame(3, $adaptation['shortcut']);
            });
    }
}

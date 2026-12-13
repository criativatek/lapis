<?php

namespace Tests\Feature\Interventions;

use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Interventions\AssessmentAdaptations;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\LegalFrameworkResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Classes\ClassAccessTestCase;

/**
 * EE07 (D7, D9): as adaptações à avaliação à vista de quem corrige — uma
 * leitura DERIVADA das medidas que já existem, só com designações, que nunca
 * muda o que a medida diz nem o que a turma vê.
 *
 * A turma é a «7.º A» da demonstração; o titular, um coprofessor e um
 * observador vêm de ClassAccessTestCase.
 */
class AssessmentAdaptationsTest extends ClassAccessTestCase
{
    private const MOTIVE = 'Motivo reservado sobre o aluno';

    private const OBJECTIVE = 'Objetivo reservado do aluno';

    private const DESCRIPTION = 'Descrição reservada da medida';

    private Instrument $instrument;

    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // O elemento é aplicado a 2026-12-10; a «hoje» do teste é 2026-12-15.
        $this->instrument = $this->asTenant(function (): Instrument {
            $instrument = $this->class->instruments()->orderBy('id')->firstOrFail();
            $instrument->forceFill(['applied_on' => '2026-12-10'])->save();

            return $instrument;
        });
        $this->ids = $this->asTenant(fn (): array => $this->class->enrollments()->orderBy('class_number')->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * @param  list<int>  $enrollmentIds
     * @param  array<string, mixed>  $attributes
     */
    private function adaptation(array $enrollmentIds, array $attributes = []): Intervention
    {
        $target = match (true) {
            $enrollmentIds === [] => InterventionTargetType::SchoolClass,
            count($enrollmentIds) === 1 => InterventionTargetType::Student,
            default => InterventionTargetType::Group,
        };

        return $this->asTenant(function () use ($enrollmentIds, $attributes, $target): Intervention {
            $intervention = Intervention::create(array_merge([
                'class_id' => $this->class->id,
                'enrollment_id' => count($enrollmentIds) === 1 ? $enrollmentIds[0] : null,
                'target_type' => $target,
                'intervention_type' => InterventionType::ExtraTime,
                'intervention_type_label' => InterventionType::ExtraTime->label(),
                'domain_relation' => InterventionDomainRelation::None,
                'title' => 'Título livre do professor',
                'description' => self::DESCRIPTION,
                'motive_label' => self::MOTIVE,
                'objective' => self::OBJECTIVE,
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-11-01',
                'available_for_reports' => true,
                'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime,
                'created_by' => $this->teacher->id,
            ], $attributes));
            $intervention->participants()->sync($enrollmentIds);

            return $intervention;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function notice(string $routeName = 'instruments.show', ?User $as = null): ?array
    {
        $found = null;

        $this->as($as ?? $this->teacher)
            ->get(route($routeName, $this->instrument->ulid, false))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$found): void {
                $props = $page->toArray()['props'];
                $found = $props['assessmentAdaptations'] ?? null;
            });

        return $found;
    }

    private function nameOf(int $enrollmentId): string
    {
        return $this->asTenant(fn (): string => (string) Enrollment::findOrFail($enrollmentId)->student->identity->display_name);
    }

    #[Test]
    public function the_grid_and_the_edit_page_say_how_many_students_have_adaptations_with_only_the_designations(): void
    {
        [$one, $two] = $this->ids;
        $this->adaptation([$one]);
        $this->adaptation([$two], ['evaluation_adaptation_code' => EvaluationAdaptationCode::StatementReading]);

        foreach (['instruments.show', 'instruments.edit'] as $page) {
            $notice = $this->notice($page);

            $this->assertSame(2, $notice['count']);
            $this->assertSame([$this->nameOf($one), $this->nameOf($two)], array_column($notice['students'], 'name'));
            $this->assertSame(['Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)'], $notice['students'][0]['adaptations']);
            $this->assertSame(['Leitura de enunciados · art. 28.º, n.º 2, al. g)'], $notice['students'][1]['adaptations']);
        }
    }

    #[Test]
    public function the_notice_carries_no_motive_objective_description_or_title(): void
    {
        $this->adaptation([$this->ids[0]]);

        $encoded = (string) json_encode($this->notice(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString(self::MOTIVE, $encoded);
        $this->assertStringNotContainsString(self::OBJECTIVE, $encoded);
        $this->assertStringNotContainsString(self::DESCRIPTION, $encoded);
        $this->assertStringNotContainsString('Título livre', $encoded);
    }

    #[Test]
    public function planned_and_in_progress_count_but_concluded_suspended_and_cancelled_do_not(): void
    {
        [$one, $two, $three, $four, $five] = $this->ids;

        $this->adaptation([$one], ['status' => InterventionStatus::New]);
        $this->adaptation([$two], ['status' => InterventionStatus::InProgress]);
        $this->adaptation([$three], ['status' => InterventionStatus::Concluded, 'concluded_on' => '2026-12-01']);
        $this->adaptation([$four], ['status' => InterventionStatus::Suspended]);
        $this->adaptation([$five], ['status' => InterventionStatus::Cancelled]);

        $notice = $this->notice();

        $this->assertSame(2, $notice['count']);
        $this->assertSame([$this->nameOf($one), $this->nameOf($two)], array_column($notice['students'], 'name'));
    }

    #[Test]
    public function a_group_measure_reaches_only_its_participants_and_a_class_wide_one_is_listed_apart(): void
    {
        [$one, $two, $three] = $this->ids;

        $this->adaptation([$one, $two], ['evaluation_adaptation_code' => EvaluationAdaptationCode::SeparateRoom]);
        $this->adaptation([], ['evaluation_adaptation_code' => EvaluationAdaptationCode::StatementReading]);

        $notice = $this->notice();

        $this->assertSame(2, $notice['count']);
        $names = array_column($notice['students'], 'name');
        $this->assertContains($this->nameOf($one), $names);
        $this->assertNotContains($this->nameOf($three), $names);
        $this->assertSame(['Leitura de enunciados · art. 28.º, n.º 2, al. g)'], $notice['class_wide']);
    }

    #[Test]
    public function the_elements_date_decides_by_the_start_and_the_end_of_validity(): void
    {
        [$one, $two, $three, $four] = $this->ids;

        // Começa depois da data do elemento (2026-12-10): ainda não se aplicava.
        $this->adaptation([$one], ['started_on' => '2026-12-12']);
        // A vigência terminou antes da data do elemento.
        $this->adaptation([$two], ['expected_end_on' => '2026-12-05']);
        // A vigência termina precisamente na data do elemento: ainda se aplica.
        $this->adaptation([$three], ['expected_end_on' => '2026-12-10']);
        $this->adaptation([$four], ['started_on' => '2026-12-10']);

        $notice = $this->notice();

        $this->assertSame([$this->nameOf($three), $this->nameOf($four)], array_column($notice['students'], 'name'));
    }

    #[Test]
    public function a_curricular_adaptation_measure_counts_with_its_catalogue_designation(): void
    {
        $this->adaptation([$this->ids[0]], [
            'evaluation_adaptation_code' => null,
            'intervention_type' => InterventionType::TutorialSupport,
            'support_measure_code' => SupportMeasureCode::NonSignificantCurricularAdaptation,
            'support_measure_level' => SupportMeasureLevel::Selective,
        ]);

        $notice = $this->notice();

        $this->assertSame(1, $notice['count']);
        $this->assertSame([SupportMeasureCode::NonSignificantCurricularAdaptation->label().' · art. 9.º, n.º 2, al. b)'], $notice['students'][0]['adaptations']);
    }

    #[Test]
    public function a_measure_framed_in_the_2027_wording_is_named_by_the_wording_stamped_on_it(): void
    {
        $framework2027 = app(LegalFrameworkResolver::class)
            ->for($this->teacher->personalOrganization(), Carbon::parse('2027-02-01'));
        $framework2026 = app(LegalFrameworkResolver::class)
            ->for($this->teacher->personalOrganization(), Carbon::parse('2026-11-01'));
        $this->assertNotSame($framework2026->code(), $framework2027->code());

        [$one, $two] = $this->ids;
        $attributes = [
            'evaluation_adaptation_code' => null,
            'intervention_type' => InterventionType::TutorialSupport,
            'support_measure_code' => SupportMeasureCode::NonSignificantCurricularAdaptation,
            'support_measure_level' => SupportMeasureLevel::Selective,
        ];
        // Uma de 2027 (a vigorar à data do elemento, aplicado em 2027) e uma de 2026.
        $this->asTenant(fn () => $this->instrument->forceFill(['applied_on' => '2027-03-01'])->save());
        $this->adaptation([$one], $attributes + ['started_on' => '2027-02-01', 'legal_framework_code' => $framework2027->code()]);
        $this->adaptation([$two], $attributes + ['started_on' => '2026-11-01', 'legal_framework_code' => $framework2026->code()]);

        $notice = $this->notice();

        $this->assertSame(2, $notice['count']);
        $this->assertSame([$framework2027->measureLabel(SupportMeasureCode::NonSignificantCurricularAdaptation).' · art. 9.º, n.º 2, al. b)'], $notice['students'][0]['adaptations']);
        $this->assertSame([$framework2026->measureLabel(SupportMeasureCode::NonSignificantCurricularAdaptation).' · art. 9.º, n.º 2, al. b)'], $notice['students'][1]['adaptations']);
    }

    #[Test]
    public function an_ordinary_measure_makes_no_notice_and_the_prop_is_absent(): void
    {
        $this->adaptation([$this->ids[0]], ['evaluation_adaptation_code' => null, 'intervention_type' => InterventionType::TutorialSupport]);

        $this->assertNull($this->notice());
    }

    #[Test]
    public function a_student_who_left_the_class_is_not_listed(): void
    {
        [$one] = $this->ids;
        $this->adaptation([$one]);

        $this->asTenant(fn () => Enrollment::findOrFail($one)->forceFill(['status' => 'left', 'left_on' => '2026-12-12'])->save());

        $this->assertNull($this->notice());
    }

    #[Test]
    public function the_observer_sees_the_notice_read_only(): void
    {
        $this->adaptation([$this->ids[0]]);

        $this->assertSame(1, $this->notice('instruments.show', $this->observer)['count']);
    }

    #[Test]
    public function someone_outside_the_class_organization_cannot_read_the_notice(): void
    {
        $this->adaptation([$this->ids[0]]);
        $stranger = User::factory()->create();
        $this->subscribeOrganizationTo($stranger->personalOrganization(), 'pro');

        $this->as($stranger)
            ->get(route('instruments.show', $this->instrument->ulid, false))
            ->assertNotFound();
    }

    #[Test]
    public function without_the_interventions_module_there_is_no_notice(): void
    {
        $this->adaptation([$this->ids[0]]);

        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->teacher->personalOrganization()->getKey(),
            'module_id' => Module::where('key', 'interventions')->firstOrFail()->getKey(),
            'enabled' => false,
            'reason' => 'Teste de override.',
        ]);
        app(Entitlements::class)->flush();

        $this->assertNull($this->notice());
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_the_class(): void
    {
        $service = app(AssessmentAdaptations::class);
        $count = function () use ($service): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->asTenant(fn (): array => $service->forClass($this->class, Carbon::parse('2026-12-10'), elementDated: true));
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->adaptation([$this->ids[0]]);
        // Aquece a relação da organização da turma, que só se carrega uma vez.
        $count();
        $few = $count();

        foreach (array_slice($this->ids, 1) as $id) {
            $this->adaptation([$id]);
        }
        $this->adaptation([$this->ids[0], $this->ids[1]], ['evaluation_adaptation_code' => EvaluationAdaptationCode::SeparateRoom]);
        $this->adaptation([], ['evaluation_adaptation_code' => EvaluationAdaptationCode::StatementReading]);
        $many = $count();

        $this->assertSame($few, $many);
    }

    // ------------------------------------------------------ Mapa de Medidas

    private function mapDocument(array $query = []): array
    {
        $document = [];

        $this->as($this->teacher)
            ->get('/reports/turma/'.$this->class->ulid.'/mapa-de-medidas'.($query === [] ? '' : '?'.http_build_query($query)))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$document): void {
                $document = $page->toArray()['props']['document'];
            });

        return $document;
    }

    #[Test]
    public function the_class_map_has_an_opt_in_adaptations_section_and_is_unchanged_without_it(): void
    {
        $this->adaptation([$this->ids[0]]);

        $this->assertArrayNotHasKey('adaptations', $this->mapDocument());

        $with = $this->mapDocument(['adaptacoes' => '1']);
        // A legenda da redação da lei e a secção convivem no mesmo documento.
        $this->assertArrayHasKey('framework_legend', $with);
        $section = $with['adaptations'];
        $this->assertSame('Adaptações à avaliação da turma', $section['title']);
        $this->assertSame(1, $section['count']);
        $this->assertSame(['Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)'], $section['students'][0]['adaptations']);
        $this->assertStringNotContainsString(self::MOTIVE, (string) json_encode($section, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function the_printable_map_carries_the_section_and_respects_the_report_flag(): void
    {
        $this->adaptation([$this->ids[0]]);
        $this->adaptation([$this->ids[1]], ['available_for_reports' => false, 'evaluation_adaptation_code' => EvaluationAdaptationCode::SeparateRoom]);

        $section = $this->mapDocument(['adaptacoes' => '1'])['adaptations'];
        $this->assertSame(1, $section['count']);

        $pdf = $this->as($this->teacher)
            ->get('/reports/turma/'.$this->class->ulid.'/mapa-de-medidas/pdf?adaptacoes=1');
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
    }

    #[Test]
    public function the_map_section_is_not_available_to_someone_who_cannot_view_the_class(): void
    {
        $stranger = User::factory()->create();
        $this->subscribeOrganizationTo($stranger->personalOrganization(), 'pro');

        $this->as($stranger)
            ->get('/reports/turma/'.$this->class->ulid.'/mapa-de-medidas?adaptacoes=1')
            ->assertNotFound();
    }
}

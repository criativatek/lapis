<?php

namespace Tests\Feature\Reports;

use App\Actions\Interventions\CreateIntervention;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\LegalMappingSource;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Reporting\ClassDocuments\ClassMeasuresMap;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O Mapa de Medidas Educativas com medidas das duas redações do Decreto-Lei
 * n.º 54/2018: cada medida aparece no nível com que foi registada e com o nome
 * da redação que a enquadrou — nada é reclassificado por o mapa ser emitido em
 * 2027.
 */
class ClassMeasuresMap2027Test extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_map_issued_in_2027_reads_each_measure_under_its_own_wording(): void
    {
        $this->travelTo('2027-02-10 10:00:00');

        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $organization = $teacher->personalOrganization();

        $document = app(CurrentOrganization::class)->runFor($organization, function () use ($teacher): array {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $enrollment = $class->enrollments()->orderBy('class_number')->firstOrFail();

            $make = function (string $startedOn, SupportMeasureCode $code, SupportMeasureLevel $level, string $stamp, string $label) use ($class, $enrollment, $teacher): Intervention {
                return app(CreateIntervention::class)->create(
                    class: $class,
                    attributes: [
                        'enrollment_id' => $enrollment->id,
                        'target_type' => InterventionTargetType::Student,
                        'intervention_type' => InterventionType::Other,
                        'intervention_type_label' => $label,
                        'domain_relation' => InterventionDomainRelation::None,
                        'title' => $label,
                        'description_source' => InterventionDescriptionSource::Manual,
                        'status' => InterventionStatus::InProgress,
                        'started_on' => $startedOn,
                        'available_for_reports' => true,
                        'include_in_report' => true,
                        'support_measure_level' => $level,
                        'support_measure_code' => $code,
                        'legal_mapping_source' => LegalMappingSource::Manual,
                        'legal_framework_code' => $stamp,
                    ],
                    supportMeasures: [['level' => $level->value, 'code' => $code->value]],
                    participantIds: [$enrollment->id],
                    createdBy: $teacher,
                );
            };

            // Made in 2026: a universal measure the 2027 wording no longer lists,
            // and the selective «percursos curriculares diferenciados».
            $make('2026-11-02', SupportMeasureCode::PedagogicalDifferentiation, SupportMeasureLevel::Universal, 'pt-inclusive-education-2018', 'Diferenciação pedagógica');
            $make('2026-11-03', SupportMeasureCode::DifferentiatedCurricularPaths, SupportMeasureLevel::Selective, 'pt-inclusive-education-2018', 'Percursos curriculares diferenciados');
            // Made in 2027: the ADDITIONAL «percursos curriculares diferenciados».
            $make('2027-01-11', SupportMeasureCode::AdditionalDifferentiatedCurricularPaths, SupportMeasureLevel::Additional, 'pt-inclusive-education-2027', 'Desenvolvimento de percursos curriculares diferenciados');

            return app(ClassMeasuresMap::class)->build($class, true, true);
        });

        $framings = collect($document['students'])->flatMap(fn (array $student) => array_column($student['implemented'], 'framing'))->all();

        // The measure's own level, as stored, and its own designation.
        $this->assertContains('Medida universal', $framings);
        $this->assertContains('Medida seletiva', $framings);
        $this->assertContains('Medida adicional', $framings);
        $this->assertCount(3, $framings);
    }
}

<?php

namespace Tests\Feature\Interventions;

use App\Actions\Interventions\CreateIntervention;
use App\Models\DataExport;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\LegalMappingSource;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Reporting\Source\StudentReportSource;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\PortugalInclusiveEducationFramework;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * 0.219.2 — versão de recuperação.
 *
 * A later version of the application records measures under the three codes
 * Decreto-Lei n.º 208/2026 introduced. If the code is ever put back to this
 * line, those records must still READ: every page that shows a measure answers
 * and names it. And this version must never offer or start one — it knows the
 * codes, not the regime that names them.
 */
class LaterRegimeMeasuresReadTest extends TestCase
{
    use RefreshDatabase;

    /** code => [level, label] exactly as the 2027 wording names them. */
    private const LATER = [
        'psychopedagogical_tutoring' => ['universal', 'Tutorias psicopedagógicas e outros tipos de apoio tutorial preventivo e temporário'],
        'flexible_attendance_regime' => ['selective', 'Gestão flexível e temporária do regime de assiduidade'],
        'additional_differentiated_curricular_paths' => ['additional', 'Desenvolvimento de percursos curriculares diferenciados'],
    ];

    protected User $teacher;

    protected Organization $organization;

    protected SchoolClass $class;

    protected Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();

        $this->travelTo(Carbon::parse('2026-10-19 18:30:00'));

        $this->seed(EntitlementsSeeder::class);
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->id],
            [
                'plan_id' => Plan::where('key', 'base')->firstOrFail()->id,
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );
        app(Entitlements::class)->flush();

        $this->class = $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
        $this->enrollment = $this->asTenant(fn (): Enrollment => $this->class->enrollments()->orderBy('class_number')->firstOrFail());
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    /**
     * The rows a later version leaves behind: one measure per code, each with
     * its support measure stamped with the 2027 wording.
     *
     * @return list<Intervention>
     */
    private function recordedByALaterVersion(): array
    {
        return $this->asTenant(function (): array {
            $created = [];

            foreach (self::LATER as $code => [$level]) {
                $created[] = app(CreateIntervention::class)->create(
                    class: $this->class,
                    attributes: [
                        'enrollment_id' => $this->enrollment->id,
                        'target_type' => InterventionTargetType::Student,
                        'intervention_type' => InterventionType::TutorialSupport,
                        'intervention_type_label' => InterventionType::TutorialSupport->label(),
                        'domain_relation' => InterventionDomainRelation::None,
                        'title' => InterventionType::TutorialSupport->label(),
                        'description_source' => InterventionDescriptionSource::Manual,
                        'status' => InterventionStatus::InProgress,
                        'started_on' => '2026-10-01',
                        'available_for_reports' => true,
                        'include_in_report' => true,
                        'support_measure_level' => $level,
                        'support_measure_code' => $code,
                        'legal_mapping_source' => LegalMappingSource::Manual,
                        'legal_framework_code' => 'pt-inclusive-education-2027',
                    ],
                    supportMeasures: [['level' => $level, 'code' => $code]],
                    participantIds: [$this->enrollment->id],
                    createdBy: $this->teacher,
                );
            }

            return $created;
        });
    }

    private function assertNamesEveryLaterMeasure(string $content, string $where): void
    {
        foreach (self::LATER as [, $label]) {
            $this->assertStringContainsString($label, $content, "{$where} não mostra «{$label}».");
        }
    }

    // ------------------------------------------------------------- catalogue

    #[Test]
    public function the_three_codes_resolve_with_the_label_and_level_of_the_2027_wording(): void
    {
        foreach (self::LATER as $value => [$level, $label]) {
            $code = SupportMeasureCode::from($value);

            $this->assertTrue($code->belongsToLaterRegime());
            $this->assertSame($label, $code->label());
            $this->assertSame(SupportMeasureLevel::from($level), $code->currentPortugueseLevel());
            $this->assertSame(SupportMeasureLevel::from($level), $code->level());
        }

        $this->assertCount(18, SupportMeasureCode::cases());
    }

    #[Test]
    public function the_framework_of_this_version_neither_places_nor_cites_them(): void
    {
        $framework = new PortugalInclusiveEducationFramework;

        foreach (array_keys(self::LATER) as $value) {
            $code = SupportMeasureCode::from($value);

            $this->assertNull($framework->levelFor($code));
            $this->assertNull($framework->legalReferenceFor($code));
        }

        // Every measure it did name keeps its level and its article.
        foreach (SupportMeasureCode::cases() as $code) {
            if (! $code->belongsToLaterRegime()) {
                $this->assertNotNull($framework->levelFor($code));
                $this->assertNotNull($framework->legalReferenceFor($code));
            }
        }
    }

    #[Test]
    public function nothing_that_builds_a_list_to_choose_from_offers_them(): void
    {
        $offered = [];

        foreach (SupportMeasureLevel::cases() as $level) {
            foreach (SupportMeasureCode::forLevel($level) as $code) {
                $offered[] = $code->value;
            }
        }

        foreach ((new PortugalInclusiveEducationFramework)->supportMeasureLevels() as $level) {
            foreach ($level['measures'] as $measure) {
                $offered[] = $measure['value'];
            }
        }

        $this->assertCount(30, $offered);
        $this->assertSame([], array_values(array_intersect($offered, array_keys(self::LATER))));

        $page = $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}/interventions")->assertOk();
        $levels = $page->viewData('page')['props']['supportMeasureLevels'];
        $values = array_merge(...array_map(fn (array $level): array => array_column($level['measures'], 'value'), $levels));

        $this->assertCount(15, $values);
        $this->assertSame([], array_values(array_intersect($values, array_keys(self::LATER))));
    }

    // ----------------------------------------------------------------- pages

    #[Test]
    public function the_measures_page_reads_them(): void
    {
        $this->recordedByALaterVersion();

        $response = $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}/interventions")->assertOk();

        $this->assertNamesEveryLaterMeasure((string) json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE), 'Estratégias e Medidas');
    }

    #[Test]
    public function the_characterisation_page_reads_them(): void
    {
        $this->recordedByALaterVersion();

        $response = $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}/characterisation")->assertOk();

        $this->assertNamesEveryLaterMeasure((string) json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE), 'A Caracterização');
    }

    #[Test]
    public function the_measures_map_reads_them(): void
    {
        $this->recordedByALaterVersion();

        $response = $this->actingAs($this->teacher)->get("/reports/turma/{$this->class->ulid}/mapa-de-medidas")->assertOk();

        $this->assertNamesEveryLaterMeasure((string) json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE), 'O Mapa de Medidas');
    }

    #[Test]
    public function the_individual_report_reads_its_measures(): void
    {
        $this->recordedByALaterVersion();

        $facts = $this->asTenant(function (): array {
            $report = new Report(['class_id' => $this->class->id, 'enrollment_id' => $this->enrollment->id, 'academic_period_id' => null]);
            $report->enrollment_id = $this->enrollment->id;

            $source = app(StudentReportSource::class);
            $method = new \ReflectionMethod($source, 'interventionFacts');

            /** @var array<string, mixed> $facts */
            $facts = $method->invoke($source, $report, $this->class);

            return $facts;
        });

        $this->assertNotSame([], $facts);
        $this->assertStringContainsString(InterventionType::TutorialSupport->label(), (string) json_encode($facts, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function student_progress_opens_for_a_student_who_has_them(): void
    {
        $this->recordedByALaterVersion();

        $this->actingAs($this->teacher)
            ->get("/classes/{$this->class->ulid}/evolucao/{$this->enrollment->ulid}")
            ->assertOk();
    }

    #[Test]
    public function the_personal_export_carries_them_unchanged(): void
    {
        Storage::fake('local');
        $this->recordedByALaterVersion();

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->post('/data-exports')->assertRedirect();

        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->firstOrFail();
        $this->assertTrue($export->isReady());

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)));
        $backup = (string) $zip->getFromName('backup-lapis.json');
        $zip->close();

        foreach (array_keys(self::LATER) as $code) {
            $this->assertStringContainsString('"'.$code.'"', $backup);
        }
    }

    // ---------------------------------------------------------------- writes

    #[Test]
    public function a_new_measure_cannot_be_started_under_them(): void
    {
        foreach (self::LATER as $code => [$level]) {
            $this->actingAs($this->teacher)->postJson("/classes/{$this->class->ulid}/interventions", [
                'target_type' => 'student',
                'enrollment_ids' => [$this->enrollment->id],
                'intervention_type' => InterventionType::WritingOrganizationSupport->value,
                'domain_relation' => 'none',
                'description' => null,
                'started_on' => '2026-10-01',
                'available_for_reports' => true,
                'legal_framing' => 'manual',
                'support_measures' => [['level' => $level, 'code' => $code]],
            ])->assertJsonValidationErrors('support_measures.0.code');

            $this->actingAs($this->teacher)
                ->postJson("/classes/{$this->class->ulid}/students/{$this->enrollment->ulid}/characterisation/measures", ['support_measure_code' => $code])
                ->assertJsonValidationErrors('support_measure_code');
        }

        $this->assertSame(0, DB::table('interventions')->count());
        $this->assertSame(0, DB::table('intervention_support_measures')->count());
    }

    #[Test]
    public function editing_a_record_that_holds_one_keeps_the_measure_and_its_level(): void
    {
        [$first] = $this->recordedByALaterVersion();

        $this->actingAs($this->teacher)->putJson("/interventions/{$first->ulid}", [
            'target_type' => 'student',
            'enrollment_ids' => [$this->enrollment->id],
            'intervention_type' => InterventionType::TutorialSupport->value,
            'domain_relation' => 'none',
            'description' => 'Texto acrescentado na versão de recuperação.',
            'started_on' => '2026-10-01',
            'available_for_reports' => true,
            'legal_framing' => 'manual',
            'support_measures' => [['level' => 'universal', 'code' => 'psychopedagogical_tutoring']],
        ])->assertRedirect();

        $row = DB::table('interventions')->where('id', $first->id)->first();
        $this->assertSame('psychopedagogical_tutoring', $row->support_measure_code);
        $this->assertSame('universal', $row->support_measure_level);

        $measures = DB::table('intervention_support_measures')->where('intervention_id', $first->id)->get();
        $this->assertCount(1, $measures);
        $this->assertSame('psychopedagogical_tutoring', $measures[0]->support_measure_code);
        $this->assertSame('universal', $measures[0]->support_measure_level);
        $this->assertSame(3, DB::table('intervention_support_measures')->count());
    }
}

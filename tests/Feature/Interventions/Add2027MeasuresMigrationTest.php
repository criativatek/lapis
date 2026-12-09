<?php

namespace Tests\Feature\Interventions;

use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The migration that widens the `support_measure_code` CHECK to the three
 * measures of Decreto-Lei n.º 208/2026.
 *
 * The CHECK exists only on MySQL, so the assertions about it run there — in CI,
 * against MySQL 9.7 — and are skipped on SQLite, which does not add a CHECK to
 * an existing table. What is defended on both: the migration is repeatable, and
 * its rollback REFUSES rather than discard a record only the wider catalogue can
 * hold.
 */
class Add2027MeasuresMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_11_000100_add_2027_support_measures_to_catalogue.php';

    private const NEW_CODES = ['psychopedagogical_tutoring', 'flexible_attendance_regime', 'additional_differentiated_curricular_paths'];

    /** DDL is not rolled back with the test on MySQL: leave the constraint as the migrations left it. */
    protected function tearDown(): void
    {
        $this->migration()->up();

        parent::tearDown();
    }

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }

    private function isMysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    private function checkClause(): string
    {
        return (string) DB::table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::connection()->getDatabaseName())
            ->where('CONSTRAINT_NAME', 'intervention_support_measures_code_check')
            ->value('CHECK_CLAUSE');
    }

    private function insertMeasure(int $interventionId, string $code): void
    {
        DB::table('intervention_support_measures')->insert([
            'ulid' => (string) Str::ulid(),
            'intervention_id' => $interventionId,
            'support_measure_level' => 'universal',
            'support_measure_code' => $code,
            'legal_mapping_source' => 'manual',
            'legal_framework_code' => 'pt-inclusive-education-2027',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function intervention(): int
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        return app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), fn () => Intervention::query()->create([
            'class_id' => SchoolClass::where('label', '7.º A')->firstOrFail()->id,
            'target_type' => InterventionTargetType::SchoolClass,
            'intervention_type' => InterventionType::Other,
            'domain_relation' => InterventionDomainRelation::None,
            'title' => 'Outra',
            'description_source' => InterventionDescriptionSource::Manual,
            'status' => InterventionStatus::New,
            'started_on' => '2027-01-12',
            'created_by' => $teacher->id,
        ])->id);
    }

    #[Test]
    public function the_constraint_names_the_new_codes_after_up_and_not_after_down(): void
    {
        if (! $this->isMysql()) {
            $this->markTestSkipped('O CHECK só existe em MySQL; corre na CI (MySQL 9.7).');
        }

        foreach (self::NEW_CODES as $code) {
            $this->assertStringContainsString($code, $this->checkClause());
        }

        // The codes the 2018 wording holds are never dropped by it.
        $this->assertStringContainsString('individual_transition_plan', $this->checkClause());
        $this->assertStringContainsString('pedagogical_differentiation', $this->checkClause());

        $this->migration()->down();

        foreach (self::NEW_CODES as $code) {
            $this->assertStringNotContainsString($code, $this->checkClause());
        }

        $this->assertStringContainsString('individual_transition_plan', $this->checkClause());
    }

    #[Test]
    public function it_can_be_applied_again_without_failing_or_duplicating_the_constraint(): void
    {
        $migration = $this->migration();

        $migration->up();
        $migration->up();

        $interventionId = $this->intervention();
        $this->insertMeasure($interventionId, 'psychopedagogical_tutoring');

        $this->assertSame(1, DB::table('intervention_support_measures')->where('support_measure_code', 'psychopedagogical_tutoring')->count());
    }

    #[Test]
    public function the_rollback_refuses_rather_than_discard_a_measure_only_2027_names(): void
    {
        $interventionId = $this->intervention();
        $this->insertMeasure($interventionId, 'flexible_attendance_regime');

        try {
            $this->migration()->down();
            $this->fail('O rollback devia ter sido recusado.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('flexible_attendance_regime', $exception->getMessage());
        }

        // Nothing was touched: the record is still there.
        $this->assertSame(1, DB::table('intervention_support_measures')->where('support_measure_code', 'flexible_attendance_regime')->count());

        if ($this->isMysql()) {
            $this->assertStringContainsString('flexible_attendance_regime', $this->checkClause());
        }
    }
}

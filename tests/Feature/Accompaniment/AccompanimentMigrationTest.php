<?php

namespace Tests\Feature\Accompaniment;

use App\Models\StudentGoal;
use App\Models\SupportHandover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\TestCase;

/**
 * A migração do acompanhamento nunca perde a história: com acompanhamentos
 * gravados a reversão recusa-se (o rollback é só de código), e sem eles desfaz-se.
 */
class AccompanimentMigrationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsGoalFixtures;
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_13_000100_create_accompaniments_table.php');
    }

    #[Test]
    public function the_reversal_refuses_when_accompaniments_exist(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $this->accompany($organization, $this->unenrolled($organization), $owner, $owner);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não é reversível com dados');

        $this->migration()->down();
    }

    #[Test]
    public function the_reversal_works_on_an_empty_table_and_up_is_idempotent(): void
    {
        $migration = $this->migration();
        // As migrações posteriores com chaves para `accompaniments` (diretas ou em cadeia)
        // saem primeiro, da mais recente para a mais antiga, e voltam depois, como num
        // rollback real. O SQLite não recusa o DROP; o MySQL recusa — daí a lista completa.
        $later = array_map(
            static fn (string $file): object => require base_path('database/migrations/'.$file),
            [
                '2027_03_02_000100_add_kind_other_and_widen_kind_of_collaboration_requests.php',
                '2027_02_28_000100_create_intervention_reading_anchors_table.php',
                '2027_02_08_000100_create_assessment_adaptation_exceptions_table.php',
                '2027_02_05_000100_add_curricular_adaptation_to_interventions.php',
                '2027_01_11_000100_add_moment_and_completion_to_collaboration_requests.php',
                '2027_01_02_000100_create_accompaniment_responsibilities_table.php',
                '2026_12_27_000200_link_collaboration_requests_to_instruments.php',
                '2026_12_25_000100_create_pedagogical_resources_tables.php',
                '2026_12_24_000100_create_collaboration_requests_tables.php',
                '2026_12_23_000100_create_student_notebook_entries_table.php',
                '2026_12_21_000200_create_support_handovers_table.php',
                '2026_12_20_000100_add_continued_from_goal_id_to_student_goals.php',
                '2026_12_19_000100_anchor_reports_on_accompaniments.php',
                '2026_12_18_000100_create_diary_tags_tables.php',
                '2026_12_17_000100_create_student_goals_tables.php',
                '2026_12_16_000100_anchor_interventions_on_accompaniments.php',
            ],
        );

        foreach ($later as $dependent) {
            $dependent->down();
        }

        $migration->down();
        $this->assertFalse(Schema::hasTable('accompaniments'));

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('accompaniments'));

        foreach (array_reverse($later) as $dependent) {
            $dependent->up();
        }

        $this->assertTrue(Schema::hasColumn('interventions', 'accompaniment_id'));
        $this->assertTrue(Schema::hasTable('student_goals'));
        $this->assertTrue(Schema::hasTable('timetable_activity_session_goals'));
        $this->assertTrue(Schema::hasColumn('reports', 'accompaniment_id'));
        $this->assertTrue(Schema::hasColumn('student_goals', 'continued_from_goal_id'));
        $this->assertTrue(Schema::hasTable('student_goal_resources'));
        $this->assertTrue(Schema::hasColumn('student_notebook_entries', 'accompaniment_id'));
        $this->assertTrue(Schema::hasTable('support_handovers'));
        $this->assertTrue(Schema::hasTable('collaboration_requests'));
        $this->assertTrue(Schema::hasTable('collaboration_request_events'));
        $this->assertTrue(Schema::hasColumn('collaboration_requests', 'instrument_id'));
        $this->assertTrue(Schema::hasTable('accompaniment_responsibilities'));
        $this->assertTrue(Schema::hasTable('intervention_student_goals'));
        $this->assertTrue(Schema::hasColumn('interventions', 'curricular_changes'));
    }

    /**
     * A ligação dos pedidos de colaboração aos elementos de avaliação (0.239.0), sem dados:
     * `up()` duas vezes não faz nada de novo, e a reversão retira a coluna e volta a pô-la.
     */
    #[Test]
    public function the_link_from_requests_to_assessment_elements_is_idempotent_and_reversible_without_data(): void
    {
        $migration = require base_path('database/migrations/2026_12_27_000200_link_collaboration_requests_to_instruments.php');

        $migration->up();
        $this->assertTrue(Schema::hasColumn('collaboration_requests', 'instrument_id'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('collaboration_requests', 'instrument_id'));
        $migration->down();

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('collaboration_requests', 'instrument_id'));

        // A lista dos tipos de evento é também da migração seguinte (`moment_changed`, E14-3):
        // voltar a aplicá-la deixa a CHECK como a deixa a sequência completa.
        (require base_path('database/migrations/2027_01_11_000100_add_moment_and_completion_to_collaboration_requests.php'))->up();
    }

    private function continuation(): object
    {
        return require base_path('database/migrations/2026_12_20_000100_add_continued_from_goal_id_to_student_goals.php');
    }

    #[Test]
    public function the_continuation_column_refuses_to_go_when_a_goal_was_continued(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $accompaniment = $this->accompany($organization, $this->unenrolled($organization), $owner, $owner);
        $origin = $this->goalOn($organization, $accompaniment);
        $this->goalOn($organization, $accompaniment, null, ['continued_from_goal_id' => $origin->getKey()]);

        try {
            $this->continuation()->down();
            $this->fail('A reversão devia recusar-se com objetivos continuados.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('student_goals', 'continued_from_goal_id'));
    }

    #[Test]
    public function the_continuation_column_goes_and_comes_back_without_continued_goals(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $goal = $this->goalOn($organization, $this->accompany($organization, $this->unenrolled($organization), $owner, $owner));

        $migration = $this->continuation();
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('student_goals', 'continued_from_goal_id'));

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('student_goals', 'continued_from_goal_id'));
        $this->assertNull($this->inTenant($organization, fn () => StudentGoal::query()->findOrFail($goal->getKey())->continued_from_goal_id));
    }

    private function handovers(): object
    {
        return require base_path('database/migrations/2026_12_21_000200_create_support_handovers_table.php');
    }

    #[Test]
    public function the_support_handovers_table_refuses_to_go_with_rows_and_goes_and_comes_back_empty(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $accompaniment = $this->accompany($organization, $this->unenrolled($organization), $owner, $owner);

        $migration = $this->handovers();
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('support_handovers'));

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('support_handovers'));

        $this->inTenant($organization, fn () => (new SupportHandover)->forceFill([
            'student_id' => $accompaniment->student_id,
            'accompaniment_id' => $accompaniment->getKey(),
            'from_accompaniment_id' => $accompaniment->getKey(),
            'modality' => 'individual_support',
            'starts_on' => '2026-10-15',
            'created_by' => $owner->getKey(),
        ])->save());

        try {
            $migration->down();
            $this->fail('A reversão devia recusar-se com apoios por agendar gravados.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('support_handovers'));
    }
}

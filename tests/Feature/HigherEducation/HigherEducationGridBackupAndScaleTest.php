<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\DataExports\HigherEducationBackupRows;
use App\Models\Enrollment;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationGrid;
use App\Models\SchoolClass;
use App\Services\EnrollmentHistory;
use App\Services\Import\Backup\ValidateHigherEducationRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationGrids;
use Tests\TestCase;

/** A grelha na cópia de segurança e com uma unidade cheia (250 estudantes fictícios). */
class HigherEducationGridBackupAndScaleTest extends TestCase
{
    use BuildsHigherEducationGrids;
    use RefreshDatabase;

    #[Test]
    public function the_backup_carries_the_grid_and_the_exact_fraction_and_the_validator_accepts_them(): void
    {
        $this->higherUnit(2);
        $grid = $this->grid(0, ['10', '20']);
        $this->cells($grid, [0 => ['8', '6'], 1 => ['blank', 'na']]);
        $this->statuses($grid, [1 => 'excused']);
        $this->confirm($grid);

        $rows = $this->inTenant($this->heOrganization, fn () => app(HigherEducationBackupRows::class)->for(
            SchoolClass::query()->get(), Enrollment::query()->get(),
        ));
        $this->assertSame(['14.00', '30.00'], [$rows['scores'][0]['raw_points'], $rows['scores'][0]['raw_max']]);
        $this->assertCount(1, $rows['grids']);
        $this->assertCount(2, $rows['grids'][0]['items']);
        $this->assertCount(4, $rows['grids'][0]['cells']);

        $decoded = json_decode((string) json_encode([
            'classes' => [['ulid' => $this->heClass->ulid]],
            'enrollments' => array_map(fn (Enrollment $enrollment) => ['ulid' => $enrollment->ulid, 'class_ulid' => $this->heClass->ulid], $this->heEnrollments),
            'higher_education_regimes' => $rows['regimes'],
            'higher_education_components' => $rows['components'],
            'higher_education_component_scores' => $rows['scores'],
            'higher_education_score_events' => $rows['events'],
            'higher_education_grids' => $rows['grids'],
        ]), true);
        $issues = [];
        $valid = app(ValidateHigherEducationRows::class)->validate($decoded, $issues);

        $this->assertSame([], $issues);
        $this->assertCount(1, $valid['higher_education_grids']);
        $this->assertSame('14.00', $valid['higher_education_component_scores'][0]['raw_points']);

        // Uma pontuação acima da cotação no ficheiro deixa a grelha inteira de fora.
        $decoded['higher_education_grids'][0]['cells'][0] = [...$decoded['higher_education_grids'][0]['cells'][0], 'state' => 'scored', 'points' => '11.00'];
        $issues = [];
        $this->assertSame([], app(ValidateHigherEducationRows::class)->validate($decoded, $issues)['higher_education_grids']);
        $this->assertSame('higher_education_grids', $issues[0]['domain']);
    }

    #[Test]
    public function a_corrected_enrollment_is_never_removable_in_silence(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['20']);
        $this->cells($grid, [0 => ['8']]);

        $blocking = $this->inTenant($this->heOrganization, fn () => app(EnrollmentHistory::class)->blocking($this->heEnrollments[0]));
        $this->assertContains('correção por questões', $blocking);
    }

    #[Test]
    public function two_hundred_and_fifty_students_load_save_and_confirm_in_reasonable_time(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, array_fill(0, 10, '2'));
        $this->inTenant($this->heOrganization, function (): void {
            $template = $this->heEnrollments[0];
            for ($index = 2; $index <= 250; $index++) {
                $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => "Estudante Fictício {$index}", 'number' => "F{$index}x"]);
            }
        });
        $enrollments = $this->inTenant($this->heOrganization, fn () => $this->heClass->enrollments()->orderBy('id')->get()->all());
        $items = $this->items($grid);
        $cells = [];
        foreach ($enrollments as $enrollment) {
            foreach ($items as $item) {
                $cells[] = ['enrollment' => $enrollment->ulid, 'item' => $item->ulid, 'state' => 'scored', 'points' => '1,5', 'version' => 0];
            }
        }

        $timings = [];
        $time = function (string $label, \Closure $work) use (&$timings) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = hrtime(true);
            $result = $work();
            $timings[$label] = [round((hrtime(true) - $start) / 1e6), count(DB::getQueryLog())];
            DB::disableQueryLog();

            return $result;
        };

        $time('gravar 1 célula', fn () => $this->heAct()->put("/superior/grelhas/{$grid->ulid}/celulas", ['cells' => [$cells[0]], 'students' => []])->assertOk());
        foreach (array_chunk($cells, 1500) as $index => $chunk) {
            $time('gravar lote '.($index + 1).' ('.count($chunk).' células)', fn () => $this->heAct()->put("/superior/grelhas/{$grid->ulid}/celulas", ['cells' => $chunk, 'students' => []])->assertOk());
        }
        $time('abrir a grelha', fn () => $this->heAct()->get("/superior/grelhas/{$grid->ulid}")->assertOk());
        $time('conferência', fn () => $this->heAct()->get("/superior/grelhas/{$grid->ulid}/conferencia")->assertOk());
        $rows = array_map(fn ($enrollment) => ['enrollment' => $enrollment->ulid, 'key' => 'complete:15.00/20.00:15.00:20.00', 'revision' => null], $enrollments);
        $time('confirmar 250', fn () => $this->heAct()->post("/superior/grelhas/{$grid->ulid}/confirmar", ['rows' => $rows])->assertSessionHasNoErrors());

        // Em lote: um número fixo de consultas, não várias por estudante.
        $this->assertLessThan(80, $timings['confirmar 250'][1]);

        fwrite(STDERR, "\n[grelha 250x10] ".json_encode($timings, JSON_UNESCAPED_UNICODE)." (ms, consultas)\n");
        $this->assertSame(250, $this->inTenant($this->heOrganization, fn () => HigherEducationComponentScore::query()->count()));
        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => HigherEducationGrid::query()->count()));
    }

    #[Test]
    public function confirming_a_whole_exam_is_batched_too(): void
    {
        $this->higherUnit();
        for ($index = 2; $index <= 40; $index++) {
            $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => "Estudante Fictício {$index}", 'number' => "F{$index}x"]);
        }
        $this->heEnrollments = $this->inTenant($this->heOrganization, fn () => $this->heClass->enrollments()->orderBy('id')->get()->all());
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/grelhas", ['season' => 'normal']);
        $grid = $this->inTenant($this->heOrganization, fn () => HigherEducationGrid::query()->sole());
        $this->structure($grid, ['20']);
        $this->cells($grid, array_fill(0, 40, ['12']));
        $rows = array_map(fn (array $row): array => ['enrollment' => $row['enrollment'], 'key' => $row['key'], 'revision' => $row['revision']], $this->reviewRows($grid));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->confirm($grid, $rows)->assertSessionHasNoErrors();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(60, $queries);
        $this->assertSame(['same'], array_values(array_unique(array_column($this->reviewRows($grid), 'action'))));
        $this->assertSame(40, DB::table('higher_education_score_events')->where('action', 'exam_recorded')->count());

        // Atualizar as 40 também é em lote, com a mesma linha de histórico.
        $this->cells($grid, array_fill(0, 40, ['15']));
        $rows = array_map(fn (array $row): array => ['enrollment' => $row['enrollment'], 'key' => $row['key'], 'revision' => $row['revision']], $this->reviewRows($grid));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->confirm($grid, $rows)->assertSessionHasNoErrors();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(60, $queries);
        $this->assertSame(40, DB::table('higher_education_exam_attempts')->where('score', 15)->count());
        $this->assertSame(40, DB::table('higher_education_exam_attempts')->count());
        $this->assertSame(40, DB::table('higher_education_score_events')->where('action', 'exam_corrected')->where('previous_value', 12)->count());
        $this->assertSame(['same'], array_values(array_unique(array_column($this->reviewRows($grid), 'action'))));
    }
}

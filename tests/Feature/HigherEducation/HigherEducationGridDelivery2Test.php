<?php

namespace Tests\Feature\HigherEducation;

use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridItem;
use App\Models\HigherEducationGridStudent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationGrids;
use Tests\TestCase;

/**
 * Grelhas, entrega 2: reutilizar a estrutura, critérios, exportação, impressão e comentários.
 * Só dados fictícios.
 */
class HigherEducationGridDelivery2Test extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsHigherEducationGrids;
    use RefreshDatabase;

    #[Test]
    public function an_empty_grid_offers_the_structure_of_other_grids_without_scores_or_students(): void
    {
        $this->higherUnit();
        $source = $this->grid(0, ['10', '8']);
        $this->criterion($source, 'Define o conceito e dá um exemplo.');
        $this->cells($source, [0 => ['8', '6']])->assertOk();
        $empty = $this->emptyGrid(1);

        $this->heAct()->get(route('higher-education.grids.structure', $empty))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('sources', 1)
                ->where('sources.0.ulid', $source->ulid)
                ->where('sources.0.items.0.max_points', '10.00')
                ->where('sources.0.items.0.criterion', 'Define o conceito e dá um exemplo.')
                ->missing('sources.0.items.0.ulid')
                ->missing('sources.0.students')
                ->missing('sources.0.cells'));

        // Com questões gravadas já não se oferece a cópia.
        $this->heAct()->get(route('higher-education.grids.structure', $source))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('sources', 0));
    }

    #[Test]
    public function the_structure_of_a_unit_of_another_teacher_is_never_offered(): void
    {
        $this->higherUnit();
        $this->grid(0, ['10']);
        $empty = $this->emptyGrid(1);
        DB::table('class_teachers')->where('class_id', $empty->class_id)->delete();

        $this->heAct()->get(route('higher-education.grids.structure', $empty))->assertForbidden();
    }

    #[Test]
    public function a_criterion_is_saved_and_an_older_window_without_the_field_does_not_erase_it(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['10']);
        $this->criterion($grid, "Rigor.\r\nClareza.");
        $this->assertSame("Rigor.\nClareza.", $this->item($grid)->criterion_note);

        $item = $this->item($grid);
        $this->heAct()->put(route('higher-education.grids.structure.update', $grid), [
            'revision' => $this->fresh($grid)->revision,
            'items' => [['ulid' => $item->ulid, 'label' => 'Q1', 'max_points' => '12']],
        ])->assertSessionHasNoErrors();

        $this->assertSame("Rigor.\nClareza.", $this->item($grid)->criterion_note);
    }

    #[Test]
    public function the_grid_is_exported_in_csv_and_excel_keeping_every_state(): void
    {
        $this->higherUnit(3);
        $grid = $this->grid(0, ['10', '8']);
        $item = $this->item($grid);
        $item->getConnection()->table('higher_education_grid_items')->where('id', $item->id)->update(['label' => '=HYPERLINK("x")', 'group_label' => 'I']);
        $this->cells($grid, [0 => ['7,5', 'blank'], 1 => ['0']])->assertOk();
        $this->setStatus($grid, 2, 'absent')->assertOk();

        $csv = $this->export($grid, ['formato' => 'csv'])->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $lines = explode("\n", (string) $csv->getContent());
        $header = collect($lines)->first(fn (string $line): bool => str_starts_with($line, 'Número;'));
        $this->assertStringContainsString('"I · =HYPERLINK(""x"")"', (string) $header);
        $rows = collect($lines)->filter(fn (string $line): bool => str_contains($line, ';7,5;B;') || str_contains($line, ';Faltou') || str_contains($line, '"Por corrigir (em curso)"'));
        $this->assertCount(3, $rows);

        $xlsx = $this->export($grid)->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'grid');
        file_put_contents($path, (string) $xlsx->getContent());
        $cells = IOFactory::load($path)->getActiveSheet()->toArray(null, false, false);
        unlink($path);
        $first = collect($cells)->first(fn (array $row): bool => ($row[2] ?? null) === 7.5);
        $this->assertNotNull($first);
        $this->assertSame('B', $first[3]);
        // Vazio não é zero: quem faltou não tem total nem classificação.
        $absent = collect($cells)->first(fn (array $row): bool => in_array('Faltou', $row, true));
        $this->assertNull($absent[2]);
    }

    #[Test]
    public function export_and_print_stay_closed_to_others_and_open_on_an_archived_unit(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['10']);

        $this->heAct()->get(route('higher-education.grids.print', $grid))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('higher-education/GridPrint')->has('sheet.students', 1)->where('sheet.total', '10.00'));

        DB::table('classes')->where('id', $grid->class_id)->update(['archived_at' => now()]);
        $this->export($grid)->assertOk();

        DB::table('class_teachers')->where('class_id', $grid->class_id)->delete();
        $this->export($grid)->assertForbidden();
        $this->heAct()->get(route('higher-education.grids.print', $grid))->assertForbidden();
    }

    #[Test]
    public function comments_are_off_until_enabled(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['10']);

        $this->comment($grid, 0, 'Texto', 0)->assertNotFound();
        $this->heAct()->get(route('higher-education.grids.show', $grid))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('commentsEnabled', false));
    }

    #[Test]
    public function a_comment_is_private_encrypted_versioned_and_counts_as_work(): void
    {
        config(['lapis.higher_education.grid_comments' => true]);
        $this->higherUnit();
        $grid = $this->grid(0, ['10']);

        $this->comment($grid, 0, 'Rever a questão 2 na aula.', 0)->assertOk()->assertJson(['result' => 'saved', 'version' => 1]);
        $this->comment($grid, 0, 'Outro texto', 0)->assertStatus(409)->assertJson(['comment' => 'Rever a questão 2 na aula.', 'version' => 1]);
        $this->assertStringNotContainsString('Rever', (string) DB::table('higher_education_grid_students')->value('comment'));

        // O comentário não entra em conflito com o estado nem muda pontuações.
        $this->setStatus($grid, 0, 'absent')->assertOk()->assertJsonPath('students.0.result', 'saved');
        $this->setStatus($grid, 0, 'pending', 1)->assertOk();
        $this->assertSame('Rever a questão 2 na aula.', $this->inTenant($this->heOrganization, fn () => HigherEducationGridStudent::query()->sole()->comment));

        // Só sai na exportação quando o docente pede.
        $this->assertStringNotContainsString('Rever', (string) $this->export($grid, ['formato' => 'csv'])->getContent());
        $this->assertStringContainsString('Rever', (string) $this->export($grid, ['formato' => 'csv', 'comentarios' => 1])->getContent());

        $this->heAct()->delete(route('higher-education.grids.destroy', $grid))->assertSessionHasErrors('grid');
    }

    private function emptyGrid(int $component): HigherEducationGrid
    {
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/grelhas", ['component' => $this->heComponents[$component]->ulid])->assertSessionHasNoErrors();

        return $this->inTenant($this->heOrganization, fn () => HigherEducationGrid::query()->where('component_id', $this->heComponents[$component]->id)->sole());
    }

    private function setStatus(HigherEducationGrid $grid, int $student, string $status, int $version = 0): TestResponse
    {
        return $this->heAct()->put("/superior/grelhas/{$grid->ulid}/celulas", ['cells' => [], 'students' => [
            ['enrollment' => $this->heEnrollments[$student]->ulid, 'status' => $status, 'version' => $version],
        ]]);
    }

    private function item(HigherEducationGrid $grid): HigherEducationGridItem
    {
        return $this->inTenant($this->heOrganization, fn () => HigherEducationGridItem::query()->where('grid_id', $grid->id)->orderBy('position')->firstOrFail());
    }

    private function fresh(HigherEducationGrid $grid): HigherEducationGrid
    {
        return $this->inTenant($this->heOrganization, fn () => HigherEducationGrid::query()->findOrFail($grid->id));
    }

    private function criterion(HigherEducationGrid $grid, string $text): void
    {
        $items = $this->inTenant($this->heOrganization, fn () => $this->fresh($grid)->items->map(fn (HigherEducationGridItem $item, int $index): array => [
            'ulid' => $item->ulid, 'label' => $item->label, 'max_points' => $item->max_points, 'criterion' => $index === 0 ? $text : null,
        ])->all());

        $this->heAct()->put(route('higher-education.grids.structure.update', $grid), ['revision' => $this->fresh($grid)->revision, 'items' => $items])
            ->assertSessionHasNoErrors();
    }

    /** @param  array<string, mixed>  $query */
    private function export(HigherEducationGrid $grid, array $query = []): TestResponse
    {
        return $this->heAct()->get(route('higher-education.grids.export', ['grid' => $grid, ...$query]));
    }

    private function comment(HigherEducationGrid $grid, int $student, string $text, int $version): TestResponse
    {
        return $this->heAct()->putJson(route('higher-education.grids.comment.update', $grid), [
            'enrollment' => $this->heEnrollments[$student]->ulid, 'comment' => $text, 'version' => $version,
        ]);
    }
}

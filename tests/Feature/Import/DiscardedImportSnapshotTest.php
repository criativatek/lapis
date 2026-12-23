<?php

namespace Tests\Feature\Import;

use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * An import nobody is going to confirm keeps no record of the students.
 *
 * Cancelling said «Os dados analisados foram descartados» while the parsed grid
 * — every student's name as the file wrote it, every answer and mark — stayed in
 * `canonical_snapshot` with no deadline; the prune of abandoned imports kept it
 * on purpose (lapis-31, S6). Both now keep only the description of the test and
 * how much was read, and the message says what actually happened.
 *
 * Only from now on: imports cancelled before this change are history, and
 * clearing them is a decision of its own.
 */
class DiscardedImportSnapshotTest extends CorrectionImportHttpTest
{
    protected function raw(CorrectionImport $import): string
    {
        return (string) DB::table('correction_imports')->where('id', $import->id)->value('canonical_snapshot');
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    protected function assertNothingAboutTheStudents(array $snapshot, string $raw): void
    {
        $this->assertSame([], $snapshot['students']);
        $this->assertSame([], $snapshot['results']);
        $this->assertSame([], $snapshot['summaries']);
        $this->assertSame([], $snapshot['issues']);
        $this->assertTrue($snapshot['students_minimised']);
        $this->assertTrue($snapshot['discarded']);

        // The fixture's students are «Ana Exemplo», «Bruno Exemplo» and «Carla
        // Exemplo» (first and last name in separate columns); neither half may
        // survive anywhere in the stored JSON. «Exemplo» alone also names the
        // test itself, which is what the file said about the TEST and stays.
        foreach (['"Ana', '"Bruno', '"Carla', 'Ana Exemplo', 'Bruno Exemplo', 'Carla Exemplo'] as $name) {
            $this->assertStringNotContainsString($name, $raw);
        }
    }

    #[Test]
    public function cancelling_discards_what_was_read_about_the_students_and_says_so(): void
    {
        $import = $this->upload();
        $this->assertStringContainsString('"Ana', $this->raw($import), 'Pré-condição: o ficheiro foi lido com os nomes.');

        $this->actingAs($this->teacher)->delete("/imports/correction/{$import->ulid}")
            ->assertRedirect()
            ->assertSessionHas('success', 'Importação cancelada. O ficheiro e os dados dos alunos foram descartados.');

        $fresh = app(CurrentOrganization::class)->runFor($this->organization, fn () => $import->fresh());

        $this->assertSame(CorrectionImportStatus::Cancelled, $fresh->status);
        $this->assertNull($fresh->stored_path);
        $this->assertNothingAboutTheStudents($fresh->canonical_snapshot, $this->raw($import));

        // What the file said about the TEST stays: three questions, three rows read.
        $this->assertCount(3, $fresh->canonical_snapshot['items']);
        $this->assertSame(3, $fresh->canonical_snapshot['counts']['students']);
    }

    #[Test]
    public function the_prune_of_an_abandoned_import_discards_it_the_same_way(): void
    {
        $import = $this->upload();
        DB::table('correction_imports')->where('id', $import->id)->update(['updated_at' => now()->subDays(3)]);

        $this->artisan('correction-imports:prune')->assertSuccessful();

        $fresh = app(CurrentOrganization::class)->runFor($this->organization, fn () => $import->fresh());

        $this->assertSame(CorrectionImportStatus::Cancelled, $fresh->status);
        $this->assertNothingAboutTheStudents($fresh->canonical_snapshot, $this->raw($import));
    }

    #[Test]
    public function an_import_cancelled_before_this_change_is_left_as_it_is(): void
    {
        // No backfill and no clean-up of history: a row already cancelled with
        // its full snapshot is not something the prune ever selects.
        $import = $this->upload();
        DB::table('correction_imports')->where('id', $import->id)->update([
            'status' => CorrectionImportStatus::Cancelled->value,
            'stored_path' => null,
            'updated_at' => now()->subDays(30),
        ]);
        $before = $this->raw($import);

        $this->artisan('correction-imports:prune')->assertSuccessful();

        $this->assertSame($before, $this->raw($import));
        $this->assertStringContainsString('"Ana', $before);
    }

    #[Test]
    public function a_confirmed_import_keeps_its_provenance(): void
    {
        $import = $this->upload();
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->completeMapping());
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();
        $before = $this->raw($import);

        $this->artisan('correction-imports:prune')->assertSuccessful();

        $snapshot = app(CurrentOrganization::class)->runFor($this->organization, fn () => $import->fresh()->canonical_snapshot);
        $this->assertSame($before, $this->raw($import));
        $this->assertArrayNotHasKey('discarded', $snapshot);
        $this->assertNotEmpty($snapshot['results']);
    }
}

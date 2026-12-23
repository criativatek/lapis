<?php

namespace Tests\Feature\Import;

use App\Domain\Import\Correction\ImportMapping;
use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Services\Import\Correction\DiscardCorrectionImport;
use App\Support\Import\CorrectionImportTempStorage;
use App\Support\Storage\RemovalOutcome;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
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

        // What the file wrote freely about itself goes too: the title comes from
        // its first cell («Teste de Exemplo - 7X (25/26)») or, for Intuitivo,
        // from the file name, and either can name a student.
        $this->assertSame(['applied_on', 'source_total'], array_keys($snapshot['instrument']));
        $this->assertStringNotContainsString('7X', $raw);
        $this->assertSame([], $snapshot['source_metadata']);
    }

    /**
     * @return object{original_filename: string|null, source_metadata: string|null, mapping_snapshot: string|null, stored_path: string|null, status: string}
     */
    protected function row(CorrectionImport $import): object
    {
        return DB::table('correction_imports')->where('id', $import->id)->first();
    }

    protected function assertRowForgetsWhoItWas(CorrectionImport $import): void
    {
        $row = $this->row($import);
        $this->assertNull($row->original_filename);
        $this->assertNull($row->source_metadata);

        // Only what kind of import it was. Not who each row was, not the
        // conflict choices, not the instrument's title (pre-filled from the file).
        $mapping = json_decode((string) $row->mapping_snapshot, true);
        if (is_array($mapping)) {
            $this->assertSame([], array_diff(array_keys($mapping), ['mode', 'result_mode']));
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
        $this->assertRowForgetsWhoItWas($import);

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
        $this->assertRowForgetsWhoItWas($import);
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

    #[Test]
    public function the_mapping_forgets_who_each_row_was(): void
    {
        $import = $this->upload();
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->completeMapping());
        $this->assertNotSame([], json_decode((string) $this->row($import)->mapping_snapshot, true)['students']);

        $this->actingAs($this->teacher)->delete("/imports/correction/{$import->ulid}")->assertRedirect();

        $raw = (string) $this->row($import)->mapping_snapshot;
        $mapping = json_decode($raw, true);
        $this->assertSame(['mode', 'result_mode'], array_keys($mapping));
        $this->assertSame(ImportMapping::RESULT_PER_QUESTION, $mapping['result_mode'], 'O modo fica: não diz nada sobre ninguém.');
        // The title the teacher (or the wizard, from the file) wrote is gone too.
        $this->assertStringNotContainsString('Grelha importada', $raw);
    }

    #[Test]
    public function when_the_disk_refuses_the_file_the_message_says_so_and_the_prune_retries_it(): void
    {
        $import = $this->upload();
        $path = $import->stored_path;

        // The disk refuses once…
        $refusing = Mockery::mock(CorrectionImportTempStorage::class)->makePartial();
        $refusing->shouldReceive('delete')->andReturn(RemovalOutcome::Failed);
        $this->app->instance(CorrectionImportTempStorage::class, $refusing);

        $this->actingAs($this->teacher)->delete("/imports/correction/{$import->ulid}")
            ->assertRedirect()
            ->assertSessionHas('success', 'Importação cancelada. Os dados dos alunos foram descartados; o ficheiro carregado será removido na próxima limpeza automática.');

        $row = $this->row($import);
        $this->assertSame(CorrectionImportStatus::Cancelled->value, $row->status);
        $this->assertSame($path, $row->stored_path, 'O ponteiro só sai quando o ficheiro sair.');
        $this->assertNothingAboutTheStudents(json_decode((string) $row->canonical_snapshot, true), $this->raw($import));
        Storage::disk('local')->assertExists($path);

        // …and the next prune collects it, cancelled row and all.
        $this->app->forgetInstance(CorrectionImportTempStorage::class);
        $this->app->forgetInstance(DiscardCorrectionImport::class);
        $this->artisan('correction-imports:prune')->assertSuccessful();

        Storage::disk('local')->assertMissing($path);
        $this->assertNull($this->row($import)->stored_path);
    }

    #[Test]
    public function the_prune_does_not_retry_files_of_imports_that_ended_before_this_change(): void
    {
        // History: cancelled by the old code, file pointer still there, no
        // «discarded» marker. Not touched — not the row, not the file.
        $import = $this->upload();
        $path = $import->stored_path;
        DB::table('correction_imports')->where('id', $import->id)->update([
            'status' => CorrectionImportStatus::Cancelled->value,
            'updated_at' => now()->subDays(30),
        ]);
        $before = (array) $this->row($import);

        $this->artisan('correction-imports:prune')->assertSuccessful();

        $this->assertSame($before, (array) $this->row($import));
        Storage::disk('local')->assertExists($path);
    }

    /**
     * The two requests run one after the other here, so this proves the
     * re-check under the lock — a cancel holding an import that is no longer
     * open changes nothing — not real concurrency, which a single PHP process
     * cannot reproduce.
     */
    #[Test]
    public function a_cancel_that_loses_the_race_to_a_confirmation_changes_nothing(): void
    {
        $import = $this->upload();
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->completeMapping());

        // The request loaded the import while it was open; the confirmation
        // committed in between.
        $stale = app(CurrentOrganization::class)->runFor($this->organization, fn () => $import->fresh());
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();
        $confirmed = (array) $this->row($import);
        $this->assertSame(CorrectionImportStatus::Imported->value, $confirmed['status']);

        $outcome = app(CurrentOrganization::class)->runFor($this->organization, fn () => app(DiscardCorrectionImport::class)->discard($stale));

        $this->assertNull($outcome);
        $this->assertSame($confirmed, (array) $this->row($import), 'A proveniência de uma importação confirmada nunca é apagada.');
    }

    #[Test]
    public function the_prune_leaves_an_import_the_teacher_came_back_to_after_its_query(): void
    {
        // Old enough when the prune read it; touched again before the lock.
        $import = $this->upload();
        $stale = app(CurrentOrganization::class)->runFor($this->organization, fn () => $import->fresh());
        $before = (array) $this->row($import);

        $outcome = app(DiscardCorrectionImport::class)->discard($stale, untouchedBefore: now()->subDay());

        $this->assertNull($outcome);
        $this->assertSame($before, (array) $this->row($import));
    }
}

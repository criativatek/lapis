<?php

namespace Tests\Feature\Reports\Handover;

use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Lesson;
use App\Models\LessonSummary;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Reporting\SealedReportContent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * COMO SE GUARDA E COMO VIAJA a síntese de passagem de testemunho (E15-6).
 *
 *  - Em repouso: cifrada, como todos os relatórios (docs/domain-model.md §10.21) — as
 *    secções, a nota de quem passa a turma e o documento congelado. A prova é a consulta
 *    crua à tabela, sem o modelo.
 *  - Na exportação pessoal: a FINALIZADA viaja na coleção `reports`, com as outras da
 *    turma, em claro e com o hash; o rascunho nunca. O restauro copia-a tal como está,
 *    volta a cifrá-la, nunca a duplica — e um ficheiro sem ela restaura como sempre.
 *  - No esquema: a CHECK do âmbito (só MySQL) exige a turma e recusa a inscrição.
 */
class ClassHandoverStorageTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private const NOTE = 'NOTA-DE-QUEM-PASSA-A-TURMA';

    private const SUMMARY = 'SUMARIO-DA-TURMA-NA-SINTESE';

    private const STUDENT = 'Aluna Fictícia Da Síntese';

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        // O relógio pára ANTES de qualquer dado: 15 de outubro de 2026, 10:00.
        $this->freezeToday('2026-10-15');

        [$this->owner, $this->personal] = $this->personalAccount('Professora Origem');
        $this->subscribeOrganizationTo($this->personal, 'pro');
        $this->grantAccompaniment($this->personal);

        $this->class = $this->makeClass($this->personal, '7.º A', [$this->owner->id => 'owner']);
        $student = $this->enrolled($this->personal, $this->class, self::STUDENT, 'active', 1);
        $this->measureFor($this->personal, $this->class, $student, $this->owner, ['intervention_type' => 'tutorial_support']);

        $this->inTenant($this->personal, function (): void {
            $lesson = Lesson::create([
                'class_id' => $this->class->id, 'starts_at' => '2026-10-08 09:30:00', 'ends_at' => '2026-10-08 10:20:00',
                'status' => 'taught', 'outcome' => 'taught', 'lesson_number' => 7, 'created_by' => $this->owner->id,
            ]);
            LessonSummary::create(['lesson_id' => $lesson->id, 'content' => self::SUMMARY]);
        });
    }

    private function prepare(bool $finalize, string $note = self::NOTE): Report
    {
        $this->actAs($this->owner, $this->personal)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id, 'name_students' => true, 'handover_note' => $note])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $report = $this->inTenant($this->personal, fn (): Report => Report::query()->latest('id')->firstOrFail());

        if ($finalize) {
            $this->actAs($this->owner, $this->personal)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        }

        return $this->inTenant($this->personal, fn (): Report => $report->fresh());
    }

    private function backupUpload(): UploadedFile
    {
        $this->actAs($this->owner, $this->personal)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->owner->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return $json;
    }

    /** O mesmo ficheiro, com o JSON alterado por `$change`. */
    private function rewritten(UploadedFile $file, callable $change): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-passagem-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->addFromString('backup-lapis.json', (string) json_encode($change($json)));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    /** @return array{User, Organization} */
    private function freshDestination(string $email = 'destino-passagem@example.test'): array
    {
        $actor = User::factory()->create(['email' => $email]);
        $destination = $actor->personalOrganization();
        $this->subscribeOrganizationTo($destination, 'pro');

        return [$actor, $destination];
    }

    private function upload(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actAs($actor, $organization)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    private function restore(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        $import = $this->upload($organization, $actor, $file);
        $this->actAs($actor, $organization)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        return $import->fresh();
    }

    /** @return list<Report> */
    private function handoversIn(Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => Report::query()->where('type', ReportType::ClassHandover->value)->orderBy('id')->get()->all());
    }

    // ------------------------------------------------------- cifra em repouso

    #[Test]
    public function the_sections_the_note_and_the_frozen_document_are_encrypted_at_rest(): void
    {
        $draft = $this->prepare(finalize: false);

        // Pelo modelo lê-se em claro; a tabela, crua, não tem uma letra do conteúdo.
        $this->assertSame(self::NOTE, $draft->input('handover_note'));

        $rawInput = (string) DB::table('reports')->where('id', $draft->id)->value('teacher_input');
        $this->assertTrue(SealedReportContent::isSealedJson($rawInput));
        $this->assertStringNotContainsString(self::NOTE, $rawInput);

        $sections = DB::table('report_sections')->where('report_id', $draft->id)->get();
        $this->assertNotEmpty($sections);

        foreach ($sections as $section) {
            foreach (['body', 'generated_body'] as $column) {
                if ($section->{$column} !== null) {
                    $this->assertTrue(SealedReportContent::isSealedText($section->{$column}), "{$section->key}.{$column} está em claro");
                }
            }

            if ($section->data !== null) {
                $this->assertTrue(SealedReportContent::isSealedJson($section->data), "{$section->key}.data está em claro");
            }
        }

        $rawSections = (string) json_encode($sections, JSON_UNESCAPED_UNICODE);

        foreach ([self::NOTE, self::SUMMARY, self::STUDENT, 'Apoio tutorial', '7.º A'] as $content) {
            $this->assertStringNotContainsString($content, $rawSections);
        }

        $finalized = $this->prepare(finalize: true);
        $rawDocument = (string) DB::table('reports')->where('id', $finalized->id)->value('document');

        $this->assertTrue(SealedReportContent::isSealedJson($rawDocument));
        $this->assertStringNotContainsString(self::NOTE, $rawDocument);
        $this->assertStringNotContainsString(self::SUMMARY, $rawDocument);
        $this->assertStringNotContainsString(self::STUDENT, $rawDocument);

        // O hash é o do documento em claro, e confere.
        $this->assertTrue($finalized->isIntact());
        $this->assertStringContainsString(self::SUMMARY, (string) json_encode($finalized->document, JSON_UNESCAPED_UNICODE));

        // O envelope fica em claro e não leva conteúdo: a turma e as datas.
        $envelope = (array) DB::table('reports')->where('id', $finalized->id)->first(['title', 'scope_label', 'options']);
        $this->assertSame('Passagem de testemunho · 7.º A · de 14/09/2026 a 15/10/2026', $envelope['title']);
        $this->assertStringNotContainsString(self::STUDENT, (string) json_encode($envelope, JSON_UNESCAPED_UNICODE));
    }

    // ---------------------------------------------------------- portabilidade

    #[Test]
    public function the_export_carries_the_finalized_handover_in_clear_with_its_hash_and_never_a_draft(): void
    {
        $finalized = $this->prepare(finalize: true);
        $draft = $this->prepare(finalize: false, note: 'NOTA-DO-RASCUNHO-QUE-NAO-VIAJA');

        $backup = $this->backupJson($this->backupUpload());

        // A versão do esquema é a que o código escreve hoje; o tipo novo viaja na coleção
        // dos relatórios da turma, que já existia.
        $this->assertSame(BackupSchemaCompatibility::CURRENT, $backup['schema_version']);

        $rows = collect($backup['reports'])->where('type', 'class_handover')->values();
        $this->assertCount(1, $rows);

        $row = $rows[0];
        $this->assertSame($finalized->ulid, $row['ulid']);
        $this->assertSame($this->class->ulid, $row['class_ulid']);
        $this->assertNull($row['enrollment_ulid']);
        $this->assertSame('date_range', $row['scope_kind']);
        $this->assertSame(['2026-09-14', '2026-10-15'], [$row['starts_on'], $row['ends_on']]);
        $this->assertSame($finalized->document_hash, $row['document_hash']);
        $this->assertSame(Report::hashFor($row['document']), $row['document_hash']);
        $this->assertSame(self::NOTE, data_get($row['document'], 'teacher_input.handover_note'));

        $everything = (string) json_encode($backup, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString(self::SUMMARY, (string) json_encode($row['document'], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString(SealedReportContent::PREFIX, (string) json_encode($backup['reports']), 'no ficheiro viaja em claro');
        $this->assertStringNotContainsString($draft->ulid, $everything);
        $this->assertStringNotContainsString('NOTA-DO-RASCUNHO-QUE-NAO-VIAJA', $everything);
    }

    #[Test]
    public function restoring_copies_it_as_frozen_encrypts_it_again_and_twice_never_duplicates(): void
    {
        $finalized = $this->prepare(finalize: true);
        $file = $this->backupUpload();
        [$actor, $destination] = $this->freshDestination();

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(1, $plan['counts']['reports']['new']);

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $restored = $this->handoversIn($destination);
        $this->assertCount(1, $restored);

        $this->inTenant($destination, function () use ($restored, $finalized): void {
            $report = $restored[0];

            $this->assertTrue($report->isFinalized());
            $this->assertTrue($report->isIntact());
            $this->assertSame($finalized->document_hash, $report->document_hash);
            $this->assertSame('7.º A', $report->schoolClass?->label);
            $this->assertNull($report->enrollment_id);
            $this->assertNull($report->student_id);
            $this->assertSame(self::NOTE, data_get($report->document, 'teacher_input.handover_note'));

            // O ficheiro levava o documento em claro; restaurado, volta a guardar-se cifrado.
            $raw = (string) DB::table('reports')->where('id', $report->id)->value('document');
            $this->assertTrue(SealedReportContent::isSealedJson($raw));
            $this->assertStringNotContainsString(self::NOTE, $raw);
        });

        // Abre-se e exporta-se na conta que o restaurou, que passou a lecionar a turma.
        $this->actAs($actor, $destination)->get("/reports/{$restored[0]->ulid}")->assertOk();
        $this->actAs($actor, $destination)->get("/reports/{$restored[0]->ulid}/pdf")->assertOk();

        // Segunda vez: nada de novo.
        $this->restore($destination, $actor, $file);
        $this->assertCount(1, $this->handoversIn($destination));
    }

    #[Test]
    public function a_file_without_handovers_restores_as_before(): void
    {
        $this->prepare(finalize: true);
        [$actor, $destination] = $this->freshDestination();

        // Um ficheiro anterior a este tipo: os relatórios da turma sem nenhuma passagem
        // de testemunho.
        $older = $this->rewritten($this->backupUpload(), function (array $json): array {
            $json['reports'] = array_values(array_filter($json['reports'], fn (array $row): bool => $row['type'] !== 'class_handover'));

            return $json;
        });

        $this->restore($destination, $actor, $older);

        $this->assertSame([], $this->handoversIn($destination));
        $this->assertSame(1, $this->inTenant($destination, fn (): int => SchoolClass::query()->count()), 'a turma restaurou-se como sempre');
    }

    #[Test]
    public function a_handover_without_its_class_with_an_enrollment_or_with_a_tampered_document_is_refused(): void
    {
        $this->prepare(finalize: true);
        $file = $this->backupUpload();

        $cases = [
            'sem turma' => function (array $row): array {
                $row['class_ulid'] = null;

                return $row;
            },
            'com inscrição' => function (array $row): array {
                $row['enrollment_ulid'] = '01HZZZZZZZZZZZZZZZZZZZZZZZ';

                return $row;
            },
            'documento alterado' => function (array $row): array {
                data_set($row['document'], 'teacher_input.handover_note', 'NOTA-ALTERADA-NO-FICHEIRO');

                return $row;
            },
        ];

        foreach (array_values($cases) as $index => $tamper) {
            [$actor, $destination] = $this->freshDestination("destino-{$index}@example.test");

            $tampered = $this->rewritten($file, function (array $json) use ($tamper): array {
                $json['reports'] = array_map(fn (array $row): array => $row['type'] === 'class_handover' ? $tamper($row) : $row, $json['reports']);

                return $json;
            });

            $import = $this->upload($destination, $actor, $tampered);
            $this->assertSame(0, $this->planFor($import, $actor, $destination)['counts']['reports']['new'] ?? 0, array_keys($cases)[$index]);

            $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm");

            $this->assertSame([], $this->handoversIn($destination), array_keys($cases)[$index]);
            $this->assertStringNotContainsString(
                'NOTA-ALTERADA-NO-FICHEIRO',
                (string) json_encode(DB::table('reports')->where('organization_id', $destination->id)->get(), JSON_UNESCAPED_UNICODE),
            );
        }
    }

    // ---------------------------------------------------------------- esquema

    #[Test]
    public function the_scope_check_requires_the_class_and_refuses_an_enrollment(): void
    {
        $report = $this->prepare(finalize: false);

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('A CHECK do âmbito só existe em MySQL (corre no ensaio em MySQL 8.0 e na CI).');
        }

        $enrollmentId = $this->inTenant($this->personal, fn () => $this->class->enrollments()->value('id'));

        $rejected = function (callable $write, string $what): void {
            try {
                DB::transaction($write);
            } catch (QueryException) {
                $this->addToAssertionCount(1);

                return;
            }

            $this->fail("A base de dados aceitou {$what}.");
        };

        $rejected(fn () => DB::table('reports')->where('id', $report->id)->update(['class_id' => null]), 'uma passagem de testemunho sem turma');
        $rejected(fn () => DB::table('reports')->where('id', $report->id)->update(['enrollment_id' => $enrollmentId]), 'uma passagem de testemunho com inscrição');

        // E os outros tipos continuam como eram: um relatório de turma com a mesma turma.
        DB::table('reports')->where('id', $report->id)->update(['type' => 'class']);
        $this->assertSame('class', DB::table('reports')->where('id', $report->id)->value('type'));
    }

    #[Test]
    public function the_migration_refuses_to_roll_back_over_existing_handovers(): void
    {
        $this->prepare(finalize: false);

        $migration = require database_path('migrations/2026_12_31_000100_allow_class_handover_reports.php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('O rollback é só de código.');

        $migration->down();
    }
}

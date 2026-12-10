<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\Accompaniment;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportType;
use App\Models\Student;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Reporting\SealedReportContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * As sínteses de avaliação na exportação pessoal, no restauro e no encerramento de conta
 * (E13, contributo 1, decisão 1; esquema v38). Viajam só as FINALIZADAS do exportador, com
 * o documento congelado e o hash — como os relatórios da turma —; restauram-se numa conta
 * pessoal, para a mesma conta, copiadas tal como estão; numa instituição não; um documento
 * alterado no ficheiro recusa-se. Encerrar uma conta pessoal apaga-lhes o texto.
 * Exportação e importação REAIS.
 */
class SynthesisPortabilityTest extends TestCase
{
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private Student $student;

    private Accompaniment $accompaniment;

    private Report $finalized;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->student = $this->unenrolled($this->personal, 'S. T.');
        $this->accompaniment = $this->accompany($this->personal, $this->student, $this->owner, $this->owner);
        $support = $this->support($this->owner, $this->personal);
        $this->join($this->personal, $support, $this->student);
        $this->sessionRow($this->personal, $this->owner, $support->id, $this->student, '2026-10-13', ['next_steps' => 'PASSOS-DA-SINTESE'], ['presence' => 'present', 'observation' => 'OBS-DA-SINTESE']);

        $this->finalized = $this->synthesisBy($this->owner, $this->personal, $this->student);
        $this->actAs($this->owner, $this->personal)->post("/acompanhamento/sinteses/{$this->finalized->ulid}/finalizar")->assertRedirect();
        $this->finalized = $this->inTenant($this->personal, fn () => $this->finalized->fresh());

        // Um rascunho, que não viaja.
        $this->synthesisBy($this->owner, $this->personal, $this->student);
    }

    private function backupUpload(User $user, Organization $organization): UploadedFile
    {
        $this->actAs($user, $organization)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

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

    /**
     * O ficheiro como se escrito pela conta que o restaura (o autor identifica-se pelo email).
     */
    private function signedBy(UploadedFile $file, User $actor, ?callable $also = null): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-sinteses-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);

        foreach (['accompaniments' => 'professional_email', 'timetable_activities' => 'author_email', 'timetable_activity_occurrences' => 'author_email', 'accompaniment_syntheses' => 'author_email'] as $collection => $field) {
            foreach ($json[$collection] as &$row) {
                $row[$field] = $actor->email;
            }
            unset($row);
        }

        $zip->addFromString('backup-lapis.json', (string) json_encode($also === null ? $json : $also($json)));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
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

    /** @return array{User, Organization} */
    private function freshPersonal(): array
    {
        $actor = User::factory()->create(['email' => 'destino-sinteses@example.test']);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    #[Test]
    public function the_export_carries_only_the_finalized_syntheses_with_their_frozen_document(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertSame(38, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(38, $backup['schema_version']);
        $this->assertContains('accompaniment_syntheses', $backup['capabilities']);
        $this->assertCount(1, $backup['accompaniment_syntheses']);

        $row = $backup['accompaniment_syntheses'][0];
        $this->assertSame([
            'ulid', 'accompaniment_ulid', 'author_email', 'title', 'scope_label', 'starts_on', 'ends_on', 'created_at',
            'finalized_at', 'document_version', 'document', 'document_hash', 'based_on_ulid',
        ], array_keys($row));
        $this->assertSame($this->finalized->ulid, $row['ulid']);
        $this->assertSame($this->accompaniment->ulid, $row['accompaniment_ulid']);
        $this->assertSame($this->finalized->document_hash, $row['document_hash']);
        $this->assertSame(Report::hashFor($row['document']), $row['document_hash']);
        $this->assertStringContainsString('OBS-DA-SINTESE', (string) json_encode($row['document'], JSON_UNESCAPED_UNICODE));

        // Os relatórios da turma não a levam.
        $this->assertSame([], array_values(array_filter($backup['reports'] ?? [], fn (array $report): bool => ($report['type'] ?? null) === 'accompaniment_synthesis')));
    }

    #[Test]
    public function the_same_account_restores_it_as_frozen_and_twice_never_duplicates(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(1, $plan['counts']['accompaniment_syntheses']['new']);
        $this->assertStringNotContainsString('OBS-DA-SINTESE', (string) json_encode($plan['rows']['accompaniment_syntheses'], JSON_UNESCAPED_UNICODE));

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $this->inTenant($destination, function () use ($actor): void {
            $report = Report::query()->where('type', ReportType::AccompanimentSynthesis->value)->sole();

            $this->assertTrue($report->isFinalized());
            $this->assertTrue($report->isIntact());
            $this->assertSame($this->finalized->document_hash, $report->document_hash);
            $this->assertSame((int) $actor->id, (int) $report->created_by);
            $this->assertSame((int) $report->accompaniment->student_id, (int) $report->student_id);
            $this->assertSame((int) $actor->id, (int) $report->accompaniment->user_id);

            // O ficheiro levava o documento em claro; restaurado, volta a guardar-se cifrado.
            $this->assertStringContainsString('OBS-DA-SINTESE', (string) json_encode($report->document, JSON_UNESCAPED_UNICODE));
            $raw = (string) DB::table('reports')->where('id', $report->id)->value('document');
            $this->assertStringNotContainsString('OBS-DA-SINTESE', $raw);
            $this->assertStringStartsWith(SealedReportContent::PREFIX, (string) json_decode($raw, true));
        });
        $this->assertSame(1, $import->fresh()->summary['accompaniment_syntheses_created']);

        // A restaurada abre-se na conta que a restaurou.
        $restored = $this->inTenant($destination, fn () => Report::query()->where('type', ReportType::AccompanimentSynthesis->value)->sole());
        $this->actAs($actor, $destination)->get("/acompanhamento/sinteses/{$restored->ulid}")->assertOk();

        $second = $this->upload($destination, $actor, $file);
        $this->assertSame(1, $this->planFor($second, $actor, $destination)['counts']['accompaniment_syntheses']['existing']);
    }

    #[Test]
    public function a_document_altered_in_the_file_is_refused(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            $json['accompaniment_syntheses'][0]['document']['sections'][0]['body'] = 'TEXTO-ALTERADO';

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $this->assertSame([], $this->planFor($import, $actor, $destination)['rows']['accompaniment_syntheses'] ?? []);
        $reasons = (string) json_encode(collect($import->canonical_snapshot['validation_issues'] ?? [])->where('domain', 'accompaniment_syntheses')->pluck('reason')->values(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('não corresponde ao que foi finalizado', $reasons);
    }

    #[Test]
    public function into_an_institution_none_is_restored(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->owner]);

        $plan = $this->planFor($this->upload($school, $head, $file), $head, $school);

        $this->assertSame(1, $plan['counts']['accompaniment_syntheses']['unsupported']);
        $this->assertStringContainsString('instituição', (string) $plan['rows']['accompaniment_syntheses'][0]['reason']);
    }

    #[Test]
    public function an_older_file_without_the_collection_restores_as_before(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $older = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            unset($json['accompaniment_syntheses']);
            $json['schema_version'] = 37;
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['accompaniment_syntheses']));

            return $json;
        });

        $import = $this->upload($destination, $actor, $older);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame([], $plan['rows']['accompaniment_syntheses']);
        $this->assertTrue($plan['can_confirm']);
    }

    #[Test]
    public function closing_a_personal_account_erases_the_synthesis_texts_and_keeps_an_intact_skeleton(): void
    {
        $removed = app(AnonymiseClosedAccount::class)->execute($this->owner);

        $this->assertSame(2, $removed['accompaniment_synthesis_texts']);

        $left = (string) json_encode([DB::table('reports')->get(), DB::table('report_sections')->get()], JSON_UNESCAPED_UNICODE);
        foreach (['OBS-DA-SINTESE', 'PASSOS-DA-SINTESE', 'S. T.'] as $marker) {
            $this->assertStringNotContainsString($marker, $left, $marker);
        }

        $report = Report::withoutGlobalScope('organization')->findOrFail($this->finalized->id);
        $this->assertTrue($report->isFinalized());
        $this->assertTrue($report->isIntact());
        $this->assertTrue((bool) data_get($report->document, 'erased'));
        $this->assertSame('synthesis_scope', data_get($report->document, 'sections.0.key'));
        // Até o esqueleto se guarda cifrado, como o documento que substitui.
        $this->assertTrue(SealedReportContent::isSealedJson(DB::table('reports')->where('id', $report->id)->value('document')));
    }

    #[Test]
    public function in_an_institution_the_syntheses_stay_as_school_history(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $leaving = User::factory()->create(['name' => 'Profissional Que Sai']);
        $school = $this->institution($head, [$leaving]);
        $student = $this->unenrolled($school, 'U. V.');
        $this->accompany($school, $student, $leaving, $head);
        $support = $this->support($leaving, $school);
        $this->join($school, $support, $student);
        $this->sessionRow($school, $leaving, $support->id, $student, '2026-10-13', [], ['presence' => 'present', 'observation' => 'OBS-DA-ESCOLA']);
        $synthesis = $this->synthesisBy($leaving, $school, $student);

        $removed = app(AnonymiseClosedAccount::class)->execute($leaving);

        $this->assertSame(0, $removed['accompaniment_synthesis_texts']);
        // Fica, e fica cifrada: lida pelo modelo, o texto continua lá; na tabela, não em claro.
        $section = ReportSection::withoutGlobalScope('organization')->where('report_id', $synthesis->id)->where('key', 'synthesis_observations')->firstOrFail();
        $this->assertStringContainsString('OBS-DA-ESCOLA', (string) $section->body);
        $this->assertStringNotContainsString('OBS-DA-ESCOLA', (string) DB::table('report_sections')->where('id', $section->id)->value('body'));
    }
}

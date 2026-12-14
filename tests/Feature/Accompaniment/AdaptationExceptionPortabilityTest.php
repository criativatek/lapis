<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AcademicPeriod;
use App\Models\AssessmentAdaptationException;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Esquema v51 (EE06): as exceções à aplicação de uma adaptação num elemento de avaliação — de uma
 * medida da turma e de uma do acompanhamento — viajam na exportação pessoal e voltam no restauro,
 * ligadas ao mesmo elemento, aluno e medida. Um ficheiro v50 restaura como antes. Exportação,
 * importação e encerramento da conta REAIS.
 */
class AdaptationExceptionPortabilityTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private const NOTE = 'NOTA-DA-EXCECAO-QUE-VIAJA';

    private User $owner;

    private Organization $personal;

    private Intervention $ofClass;

    private Intervention $anchored;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $class = $this->makeClass($this->personal, '7.º A', [$this->owner->id => 'owner']);
        $student = $this->enrolled($this->personal, $class, 'A. B.', number: 1);
        $accompaniment = $this->accompany($this->personal, $student, $this->owner, $this->owner);

        $this->ofClass = $this->measureFor($this->personal, $class, $student, $this->owner, [
            'intervention_type' => InterventionType::ExtraTime,
            'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime,
            'title' => 'Medida da turma',
        ]);
        $this->anchored = $this->inTenant($this->personal, function () use ($accompaniment): Intervention {
            $measure = new Intervention;
            $measure->forceFill([
                'student_id' => $accompaniment->student_id, 'accompaniment_id' => $accompaniment->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::ExtraTime, 'evaluation_adaptation_code' => EvaluationAdaptationCode::SeparateRoom, 'title' => 'Medida do acompanhamento',
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20', 'available_for_reports' => false, 'created_by' => $this->owner->id,
            ])->save();

            return $measure;
        });
        $this->inTenant($this->personal, function () use ($class): void {
            $period = AcademicPeriod::factory()->recycle($this->personal)->create(['academic_year_id' => $class->academic_year_id]);
            $element = Instrument::factory()->recycle($this->personal)->create(['class_id' => $class->id, 'academic_period_id' => $period->id, 'title' => 'Teste com exceções', 'applied_on' => '2026-10-08']);

            foreach ([[$this->ofClass, 'extra_time', 'not_applied', self::NOTE], [$this->anchored, 'separate_room', 'applied_differently', null]] as [$measure, $code, $outcome, $note]) {
                AssessmentAdaptationException::create([
                    'instrument_id' => $element->id, 'enrollment_id' => $class->enrollments()->sole()->id, 'intervention_id' => $measure->id,
                    'adaptation_code' => $code, 'outcome' => $outcome, 'note' => $note, 'lock_version' => 3, 'created_by' => $this->owner->id, 'updated_by' => $this->owner->id,
                ]);
            }
        });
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

    /**
     * Restaura o ficheiro numa conta pessoal nova, como se fosse a mesma pessoa.
     *
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $also
     */
    private function restoreElsewhere(UploadedFile $file, ?callable $also = null): Organization
    {
        $actor = User::factory()->create(['email' => 'destino-ee06b@example.test']);
        $destination = $actor->personalOrganization();
        $this->grantAccompaniment($destination);

        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }

        $json = $this->backupJson($file);

        foreach ($json['accompaniments'] as $index => $row) {
            $json['accompaniments'][$index]['professional_email'] = $actor->email;
        }

        $copy = tempnam(sys_get_temp_dir(), 'lapis-ee06-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($also === null ? $json : $also($json)));
        $zip->close();

        $this->actAs($actor, $destination)->post('/data-imports', ['file' => new UploadedFile($copy, 'backup.zip', 'application/zip', null, true)])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        return $destination;
    }

    #[Test]
    public function the_export_carries_them_in_the_clear_and_only_with_a_measure_that_travels(): void
    {
        $backup = $this->backupJson($this->backupUpload());

        $this->assertSame(51, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(51, $backup['schema_version']);
        $this->assertContains('assessment_adaptation_exceptions', $backup['capabilities']);
        $this->assertSame(
            [[$this->ofClass->ulid, 'extra_time', 'not_applied', self::NOTE], [$this->anchored->ulid, 'separate_room', 'applied_differently', null]],
            array_map(fn (array $row): array => [$row['measure_ulid'], $row['adaptation_code'], $row['outcome'], $row['note']], $backup['assessment_adaptation_exceptions']),
        );

        $this->inTenant($this->personal, fn () => $this->ofClass->delete());
        $this->assertSame([$this->anchored->ulid], array_column($this->backupJson($this->backupUpload())['assessment_adaptation_exceptions'], 'measure_ulid'));
    }

    #[Test]
    public function the_restore_brings_them_back_on_the_same_element_student_and_measure(): void
    {
        $destination = $this->restoreElsewhere($this->backupUpload());

        $this->inTenant($destination, function (): void {
            $rows = AssessmentAdaptationException::query()->with(['instrument', 'intervention', 'enrollment'])->orderBy('id')->get();
            $this->assertSame(['Medida da turma', 'Medida do acompanhamento'], $rows->pluck('intervention.title')->all());
            $this->assertSame([self::NOTE, null], $rows->pluck('note')->all());
            $this->assertSame([1, 1], $rows->pluck('lock_version')->all());
            $this->assertSame(['Teste com exceções'], $rows->pluck('instrument.title')->unique()->all());
            $this->assertStringNotContainsString(self::NOTE, (string) $rows[0]->getRawOriginal('note'));
        });
    }

    #[Test]
    public function restoring_over_what_is_there_neither_repeats_nor_overwrites(): void
    {
        $file = $this->backupUpload();
        DB::table('assessment_adaptation_exceptions')->where('adaptation_code', 'separate_room')->update(['outcome' => 'not_applied']);

        if (! app(Entitlements::class)->allowsFor($this->personal, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($this->personal, 'pro');
        }

        $this->actAs($this->owner, $this->personal)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->latest('id')->firstOrFail();
        $this->actAs($this->owner, $this->personal)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(['not_applied', 'not_applied'], DB::table('assessment_adaptation_exceptions')->orderBy('id')->pluck('outcome')->all());
    }

    #[Test]
    public function an_older_file_restores_as_before_and_a_malformed_row_falls_on_its_own(): void
    {
        $destination = $this->restoreElsewhere($this->backupUpload(), function (array $json): array {
            $json['assessment_adaptation_exceptions'][0]['outcome'] = 'applied_as_planned';

            return $json;
        });
        $this->assertSame(['applied_differently'], $this->inTenant($destination, fn (): array => AssessmentAdaptationException::query()->pluck('outcome')->map->value->all()));
    }

    #[Test]
    public function a_v50_file_has_none_and_is_still_accepted(): void
    {
        $destination = $this->restoreElsewhere($this->backupUpload(), function (array $json): array {
            $json['schema_version'] = 50;
            unset($json['assessment_adaptation_exceptions']);

            return $json;
        });
        $this->assertSame(0, $this->inTenant($destination, fn (): int => AssessmentAdaptationException::query()->count()));
        $this->assertSame(2, $this->inTenant($destination, fn (): int => Intervention::query()->count()));
    }

    #[Test]
    public function closing_the_account_erases_the_notes_and_keeps_what_was_chosen(): void
    {
        $removed = app(AnonymiseClosedAccount::class)->execute($this->owner);

        $this->assertSame(1, $removed['adaptation_exception_notes']);
        $this->assertSame([null, null], DB::table('assessment_adaptation_exceptions')->orderBy('id')->pluck('note')->all());
        $this->assertSame(['not_applied', 'applied_differently'], DB::table('assessment_adaptation_exceptions')->orderBy('id')->pluck('outcome')->all());
    }
}

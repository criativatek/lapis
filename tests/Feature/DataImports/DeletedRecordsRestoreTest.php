<?php

namespace Tests\Feature\DataImports;

use App\Actions\DataImports\ExecuteDataImport;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\AuditEvent;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\HomeworkStatus;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\ItemDomainAllocation;
use App\Models\Organization;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\RestoreBlockedException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Issue #61 and the express recovery (E04): a record the teacher deleted in the
 * destination AFTER the export must never collide with the restore (the ulid is
 * unique across deleted rows too), never come back by omission, and come back
 * exactly as it was when deleted only when the teacher chose it and may do it.
 * Everything is fictitious.
 */
class DeletedRecordsRestoreTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private const string CHANGED_MESSAGE = 'Os dados desta conta mudaram desde a análise do backup';

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    /** @var list<Enrollment> */
    private array $enrollments = [];

    private AcademicYear $year;

    private Subject $subject;

    private EvidenceRecord $noteA;

    private EvidenceRecord $noteB;

    private EvidenceRecord $homework;

    private Intervention $intervention;

    private InterventionReview $review;

    private Instrument $instrument;

    private AssessmentProfile $draftProfile;

    /** @var list<InstrumentItem> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->scenario();
    }

    private function inTenant(callable $callback, ?Organization $organization = null): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization ?? $this->organization, $callback);
    }

    private function scenario(): void
    {
        $this->inTenant(function (): void {
            $organization = $this->organization;
            $this->year = AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
            $period = AcademicPeriod::factory()->recycle($organization)->for($this->year)->create([
                'label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-12-31',
            ]);
            $this->subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática']);
            $scale = Scale::where('name', 'Escala 1 a 5')->with('levels')->firstOrFail();
            $domains = collect([
                Domain::factory()->recycle($organization)->create(['subject_id' => $this->subject->id, 'name' => 'Conhecimento', 'code' => 'CON', 'sequence' => 1]),
                Domain::factory()->recycle($organization)->create(['subject_id' => $this->subject->id, 'name' => 'Raciocínio', 'code' => 'RAC', 'sequence' => 2]),
            ]);

            $profile = AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $this->year->id, 'subject_id' => $this->subject->id, 'name' => 'Perfil de Matemática']);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create([
                'assessment_profile_id' => $profile->id, 'scale_id' => $scale->id, 'domain_weight_mode' => 'must_total_100',
            ]);

            foreach ($domains as $index => $domain) {
                $version->domains()->create(['domain_id' => $domain->id, 'weight_percent' => 50, 'sequence' => $index + 1]);
            }
            $version->periods()->create(['academic_period_id' => $period->id, 'contributes_to_accumulated' => true]);
            $version = app(ActivateProfileVersion::class)->activate($version->refresh(), $this->teacher);

            // A second profile that never went live: the kind that may be deleted.
            $this->draftProfile = AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $this->year->id, 'subject_id' => $this->subject->id, 'name' => 'Perfil de rascunho']);
            $draftVersion = AssessmentProfileVersion::factory()->recycle($organization)->create([
                'assessment_profile_id' => $this->draftProfile->id, 'scale_id' => $scale->id, 'domain_weight_mode' => 'must_total_100',
            ]);

            foreach ($domains as $index => $domain) {
                $draftVersion->domains()->create(['domain_id' => $domain->id, 'weight_percent' => 50, 'sequence' => $index + 1]);
            }
            $draftVersion->periods()->create(['academic_period_id' => $period->id, 'contributes_to_accumulated' => true]);

            $this->class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $this->year->id, 'subject_id' => $this->subject->id, 'label' => '7.º A Eliminados',
                'assessment_profile_version_id' => $version->id,
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);

            // The draft profile reaches the backup through a class that uses its version.
            $draftClass = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $this->year->id, 'subject_id' => $this->subject->id, 'label' => '7.º B Rascunho',
                'assessment_profile_version_id' => $draftVersion->id,
            ]);
            $draftClass->teachers()->attach($this->teacher, ['role' => 'owner']);

            foreach (['Aluno Um', 'Aluna Dois'] as $index => $name) {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name]);
                $this->enrollments[] = Enrollment::factory()->recycle($organization)->create([
                    'class_id' => $this->class->id, 'student_id' => $student->id, 'class_number' => $index + 1, 'enrolled_on' => '2025-09-01',
                ]);
            }

            $this->instrument = Instrument::factory()->recycle($organization)->create([
                'class_id' => $this->class->id, 'academic_period_id' => $period->id, 'title' => 'Ficha de avaliação',
                'applied_on' => '2025-10-15', 'status' => 'completed', 'counts_toward_classification' => true, 'total_points' => 20,
            ]);

            foreach ([1, 2] as $index => $sequence) {
                $item = InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $this->instrument->id, 'code' => "Q{$sequence}", 'sequence' => $sequence, 'points_possible' => 10]);
                $this->items[] = $item;
                ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $domains[$index]->id, 'allocation_percent' => 100]);

                foreach ($this->enrollments as $enrollment) {
                    StudentItemScore::create([
                        'instrument_id' => $this->instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollment->id,
                        'result_state' => ResultState::Assessed, 'points_earned' => 6 + $index, 'assessed_at' => '2025-10-20 12:00:00',
                        'assessed_by' => $this->teacher->id,
                    ]);
                }
            }

            $this->noteA = $this->note('Resolve problemas com autonomia.', '2025-10-21 09:00:00');
            $this->noteB = $this->note('Participa com entusiasmo.', '2025-10-22 09:00:00');
            $this->homework = EvidenceRecord::create([
                'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[0]->id, 'occurred_at' => '2025-10-23 00:00:00',
                'kind' => EvidenceKind::Homework, 'homework_status' => HomeworkStatus::NotDone, 'description' => '', 'created_by' => $this->teacher->id,
            ]);

            $this->intervention = Intervention::create([
                'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[0]->id, 'academic_period_id' => $period->id,
                'domain_id' => $domains[0]->id, 'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::Specific,
                'title' => 'Treino orientado', 'description' => 'Resolver dois problemas por semana.',
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2025-10-22', 'include_in_report' => true, 'available_for_reports' => true, 'created_by' => $this->teacher->id,
            ]);
            $this->intervention->participants()->attach($this->enrollments[0]->id);
            $this->review = InterventionReview::create([
                'intervention_id' => $this->intervention->id, 'reviewed_on' => '2025-11-30', 'effectiveness' => InterventionEffectiveness::Effective,
                'notes' => 'Maior autonomia.', 'reviewed_by' => $this->teacher->id,
            ]);
        });
    }

    private function note(string $description, string $at): EvidenceRecord
    {
        return EvidenceRecord::create([
            'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[0]->id, 'occurred_at' => $at,
            'kind' => EvidenceKind::Note, 'description' => $description, 'created_by' => $this->teacher->id,
        ]);
    }

    // --- Helpers ----------------------------------------------------------------------------

    private function backupUpload(): UploadedFile
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    private function uploadInto(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => new UploadedFile($file->getPathname(), 'backup.zip', 'application/zip', null, true)])
            ->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)->where('requested_by', $actor->id)->latest('id')->firstOrFail();
    }

    private function upload(UploadedFile $file): DataImport
    {
        return $this->uploadInto($this->organization, $this->teacher, $file);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function confirmPost(DataImport $import, array $payload = [], ?User $actor = null, ?Organization $organization = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->teacher)->withSession(['organization_id' => ($organization ?? $this->organization)->id])
            ->post("/data-imports/{$import->ulid}/confirm", $payload);
    }

    /**
     * @param  array<string, list<string>>  $recover
     */
    private function confirmRecovering(DataImport $import, string $fingerprint, array $recover): DataImport
    {
        $this->confirmPost($import, ['plan_fingerprint' => $fingerprint, 'recover' => $recover])
            ->assertRedirect()->assertSessionHasNoErrors();

        return $import->fresh();
    }

    private function confirmPlain(DataImport $import): DataImport
    {
        $this->confirmPost($import)->assertRedirect()->assertSessionHasNoErrors();

        return $import->fresh();
    }

    /**
     * @return array{rows: array<string, array<int, array<string, mixed>>>, counts: array<string, array<string, int>>, can_confirm: bool, blocking: list<string>, fingerprint: string}
     */
    private function planFor(DataImport $import, ?User $actor = null, ?Organization $organization = null): array
    {
        $organization ??= $this->organization;

        return $this->inTenant(fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor ?? $this->teacher, []), $organization);
    }

    /**
     * @param  array{rows: array<string, array<int, array<string, mixed>>>}  $plan
     * @return array<string, mixed>
     */
    private function row(array $plan, string $domain, string $ulid): array
    {
        $row = collect($plan['rows'][$domain])->firstWhere('ulid', $ulid);
        $this->assertNotNull($row, "Sem linha {$domain} para {$ulid}.");

        return $row;
    }

    private function trashed(string $modelClass, string $ulid): ?bool
    {
        return $this->inTenant(fn (): ?bool => $modelClass::withTrashed()->where('ulid', $ulid)->first()?->trashed());
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function total(string $modelClass): int
    {
        return $this->inTenant(fn (): int => $modelClass::withTrashed()->count());
    }

    /**
     * @return array{0: class-string<Model>, 1: Model, 2: string, 3: string}
     */
    private function subjectOf(string $domain): array
    {
        return match ($domain) {
            'evidence_records' => [EvidenceRecord::class, $this->noteA, 'description', 'Descrição alterada depois da exportação.'],
            'interventions' => [Intervention::class, $this->intervention, 'title', 'Título alterado depois da exportação'],
            'instruments' => [Instrument::class, $this->instrument, 'title', 'Ficha alterada depois da exportação'],
            'assessment_profiles' => [AssessmentProfile::class, $this->draftProfile, 'name', 'Perfil alterado depois da exportação'],
        };
    }

    /**
     * Changes one field the plan compares, then deletes the record (soft).
     */
    private function alterAndDelete(string $domain): string
    {
        [, $record, $field, $value] = $this->subjectOf($domain);

        $this->inTenant(function () use ($record, $field, $value): void {
            $fresh = $record->fresh();
            $fresh->forceFill([$field => $value])->saveQuietly();
            $fresh->delete();
        });

        return $record->ulid;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function domains(): array
    {
        return [
            'registo pedagógico' => ['evidence_records'],
            'estratégia' => ['interventions'],
            'elemento de avaliação' => ['instruments'],
            'perfil de avaliação' => ['assessment_profiles'],
        ];
    }

    // --- Never collide, never come back by omission ---------------------------------------------

    #[Test]
    #[DataProvider('domains')]
    public function a_record_deleted_after_the_export_does_not_fail_the_restore_and_stays_deleted(string $domain): void
    {
        $file = $this->backupUpload();
        [$modelClass] = $this->subjectOf($domain);
        $ulid = $this->alterAndDelete($domain);
        // The rest of the file still has to be restored: a note deleted for good comes back.
        $this->inTenant(fn () => EvidenceRecord::withTrashed()->whereKey($this->noteB->id)->forceDelete());
        $before = $this->total($modelClass);

        $import = $this->upload($file);
        $plan = $this->planFor($import);
        $row = $this->row($plan, $domain, $ulid);

        $this->assertSame('deleted', $row['classification']);
        $this->assertTrue($row['recoverable']);
        $this->assertNull($row['recovery_blocked_reason']);
        $this->assertStringContainsString('Continua eliminado', $row['reason']);
        $this->assertSame(1, $plan['counts'][$domain]['deleted']);
        $this->assertTrue($plan['can_confirm'], 'O resto do ficheiro continua restaurável.');

        $done = $this->confirmPlain($import);

        $this->assertSame(DataImportStatus::Imported, $done->status);
        $this->assertTrue($this->trashed($modelClass, $ulid), 'Continua eliminado.');
        $this->assertSame($domain === 'evidence_records' ? $before + 1 : $before, $this->total($modelClass), 'Nada se duplica.');
        $this->assertTrue($this->inTenant(fn (): bool => EvidenceRecord::where('ulid', $this->noteB->ulid)->exists()), 'O resto do ficheiro foi restaurado.');

        // Importing again changes nothing.
        $again = $this->upload($file);
        $this->assertSame('deleted', $this->row($this->planFor($again), $domain, $ulid)['classification']);
        $totals = $this->total($modelClass);
        $this->confirmPlain($again);
        $this->assertSame($totals, $this->total($modelClass));
        $this->assertTrue($this->trashed($modelClass, $ulid));
    }

    #[Test]
    public function an_existing_record_with_different_data_is_a_conflict_marked_as_changed(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->noteA->fresh()->forceFill(['description' => 'Outra descrição, escrita depois.'])->saveQuietly());

        $plan = $this->planFor($this->upload($file));
        $row = $this->row($plan, 'evidence_records', $this->noteA->ulid);

        $this->assertSame('conflict', $row['classification']);
        $this->assertTrue($row['changed']);
        $this->assertSame(1, $plan['counts']['evidence_records']['changed']);
        $this->assertSame(1, $plan['counts']['evidence_records']['conflict']);
    }

    // --- Express recovery ---------------------------------------------------------------------------

    #[Test]
    #[DataProvider('domains')]
    public function a_selected_deleted_record_comes_back_as_it_was_when_deleted(string $domain): void
    {
        $file = $this->backupUpload();
        [$modelClass, , $field, $value] = $this->subjectOf($domain);
        $ulid = $this->alterAndDelete($domain);
        $id = $this->inTenant(fn (): int => $modelClass::withTrashed()->where('ulid', $ulid)->value('id'));
        $before = $this->total($modelClass);

        $import = $this->upload($file);
        $plan = $this->planFor($import);
        $done = $this->confirmRecovering($import, $plan['fingerprint'], [$domain => [$ulid]]);

        $this->assertSame(DataImportStatus::Imported, $done->status);
        $this->assertSame(1, $done->summary["{$domain}_recovered"]);
        $this->assertFalse($this->trashed($modelClass, $ulid));
        $this->assertSame($before, $this->total($modelClass), 'Nada se duplica.');
        $this->inTenant(function () use ($modelClass, $ulid, $id, $field, $value): void {
            $record = $modelClass::where('ulid', $ulid)->sole();
            $this->assertSame($id, $record->id);
            $this->assertSame($value, $record->{$field}, 'Os dados do ficheiro não se sobrepõem.');
        });

        // Importing the same file again: nothing new, the record is a conflict now (its data differs).
        $again = $this->upload($file);
        $replan = $this->planFor($again);
        $this->assertSame('conflict', $this->row($replan, $domain, $ulid)['classification']);
        $this->assertTrue($this->row($replan, $domain, $ulid)['changed']);
        $this->assertSame(0, $replan['counts'][$domain]['new']);
        $this->confirmPlain($again);
        $this->assertSame($before, $this->total($modelClass));
    }

    #[Test]
    public function a_recovery_leaves_one_aggregated_audit_event_with_counts_only(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(function (): void {
            $this->noteA->fresh()->delete();
            $this->noteB->fresh()->delete();
        });

        $import = $this->upload($file);
        $plan = $this->planFor($import);
        $this->confirmRecovering($import, $plan['fingerprint'], ['evidence_records' => [$this->noteA->ulid]]);

        $events = AuditEvent::withoutGlobalScope('organization')->where('event', 'data_import.completed')->get();
        $this->assertCount(1, $events, 'Um só evento por restauro, por muitos registos que traga.');

        $event = $events->sole();
        $this->assertSame($this->organization->id, $event->organization_id);
        $this->assertSame($this->teacher->id, $event->causer_id);
        $this->assertSame(1, $event->properties['recovered_count']);
        $this->assertSame(['evidence_records' => 1], $event->properties['recovered_by_domain']);

        $blob = (string) json_encode([$event->summary, $event->properties], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($this->noteA->ulid, $blob, 'Quantos, nunca quais.');
        $this->assertStringNotContainsString((string) $this->noteA->description, $blob);
    }

    #[Test]
    public function a_refused_recovery_leaves_no_completed_event_and_a_plain_restore_reports_none_recovered(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->noteA->fresh()->delete());
        $import = $this->upload($file);

        $this->confirmPost($import, ['plan_fingerprint' => str_repeat('a', 64), 'recover' => ['evidence_records' => [$this->noteA->ulid]]])
            ->assertSessionHasErrors('import');

        $completed = fn () => AuditEvent::withoutGlobalScope('organization')->where('event', 'data_import.completed')->get();
        $this->assertCount(0, $completed(), 'Uma recuperação recusada não é um restauro concluído.');
        $this->assertTrue($this->trashed(EvidenceRecord::class, $this->noteA->ulid));

        $this->confirmPlain($import);

        $event = $completed()->sole();
        $this->assertSame(0, $event->properties['recovered_count']);
        $this->assertSame([], $event->properties['recovered_by_domain']);
    }

    #[Test]
    public function only_the_selected_records_come_back(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(function (): void {
            $this->noteA->fresh()->delete();
            $this->noteB->fresh()->delete();
        });

        $import = $this->upload($file);
        $plan = $this->planFor($import);
        $this->assertSame(2, $plan['counts']['evidence_records']['deleted']);

        $this->confirmRecovering($import, $plan['fingerprint'], ['evidence_records' => [$this->noteA->ulid]]);

        $this->assertFalse($this->trashed(EvidenceRecord::class, $this->noteA->ulid));
        $this->assertTrue($this->trashed(EvidenceRecord::class, $this->noteB->ulid));
    }

    #[Test]
    public function a_recovered_record_keeps_its_author(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->noteA->fresh()->delete());
        $import = $this->upload($file);

        $this->confirmRecovering($import, $this->planFor($import)['fingerprint'], ['evidence_records' => [$this->noteA->ulid]]);

        $this->inTenant(fn () => $this->assertSame($this->teacher->id, EvidenceRecord::where('ulid', $this->noteA->ulid)->sole()->created_by));
    }

    // --- Dependencies ----------------------------------------------------------------------------

    #[Test]
    public function the_children_of_a_deleted_element_are_deleted_with_it_and_come_back_with_it(): void
    {
        $file = $this->backupUpload();
        $this->alterAndDelete('instruments');
        $scoresBefore = $this->inTenant(fn (): int => StudentItemScore::count());
        $itemsBefore = $this->inTenant(fn (): int => InstrumentItem::count());

        $import = $this->upload($file);
        $plan = $this->planFor($import);

        foreach (['instrument_groups', 'instrument_items', 'item_domain_allocations', 'student_item_scores'] as $domain) {
            $rows = collect($plan['rows'][$domain]);
            $this->assertGreaterThan(0, $rows->count());
            $this->assertSame([], $rows->reject(fn (array $row): bool => $row['classification'] === 'deleted' && $row['inherited'] === true)->all(), $domain);
            $this->assertStringContainsString('registo eliminado', $rows->first()['reason']);
        }

        // Recovering brings the element back; the children that are still there stay as they are...
        $recovered = $this->planForSelection($import, [$this->instrument->ulid]);
        $this->assertSame(0, collect($recovered['rows']['instrument_items'])->where('classification', 'new')->count());
        $this->assertSame(2, collect($recovered['rows']['instrument_items'])->whereIn('classification', ['existing', 'conflict'])->count());

        // ...and the ones that were removed for good come back under the recovered element.
        $this->inTenant(function (): void {
            $second = $this->items[1];
            StudentItemScore::where('instrument_item_id', $second->id)->delete();
            ItemDomainAllocation::where('instrument_item_id', $second->id)->delete();
            InstrumentItem::whereKey($second->id)->delete();
            StudentItemScore::where('instrument_item_id', $this->items[0]->id)->where('enrollment_id', $this->enrollments[1]->id)->delete();
        });
        $this->assertSame($itemsBefore - 1, $this->inTenant(fn (): int => InstrumentItem::count()));

        $done = $this->confirmRecovering($import, $this->planFor($import)['fingerprint'], ['instruments' => [$this->instrument->ulid]]);

        $this->assertSame(1, $done->summary['instruments_recovered']);
        $this->assertSame($itemsBefore, $this->inTenant(fn (): int => InstrumentItem::count()));
        $this->assertSame($scoresBefore, $this->inTenant(fn (): int => StudentItemScore::count()));
        $this->assertSame(1, $this->inTenant(fn (): int => Instrument::where('ulid', $this->instrument->ulid)->count()));
    }

    /**
     * The plan the executor would build for a selection, read from the same service.
     *
     * @param  list<string>  $ulids
     * @return array{rows: array<string, array<int, array<string, mixed>>>}
     */
    private function planForSelection(DataImport $import, array $ulids): array
    {
        return $this->inTenant(fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $this->organization, $this->teacher, [], ['instruments' => $ulids]));
    }

    #[Test]
    public function a_recovered_strategy_gets_its_missing_review_back(): void
    {
        $file = $this->backupUpload();
        $this->alterAndDelete('interventions');
        $import = $this->upload($file);

        $plan = $this->planFor($import);
        $reviewRow = $this->row($plan, 'intervention_reviews', $this->review->ulid);
        $this->assertSame('deleted', $reviewRow['classification']);
        $this->assertTrue($reviewRow['inherited']);

        $this->inTenant(fn () => DB::table('intervention_reviews')->delete());
        $this->confirmRecovering($import, $plan['fingerprint'], ['interventions' => [$this->intervention->ulid]]);

        $this->inTenant(function (): void {
            $this->assertSame(1, InterventionReview::count());
            $this->assertSame(Intervention::where('ulid', $this->intervention->ulid)->sole()->id, InterventionReview::sole()->intervention_id);
        });
    }

    #[Test]
    public function a_recovered_profile_does_not_duplicate_its_version(): void
    {
        $file = $this->backupUpload();
        $this->alterAndDelete('assessment_profiles');
        $versions = $this->inTenant(fn (): int => AssessmentProfileVersion::count());
        $import = $this->upload($file);
        $plan = $this->planFor($import);

        $inherited = collect($plan['rows']['assessment_profile_versions'])->where('inherited', true);
        $this->assertSame(1, $inherited->count());
        $this->assertSame(2, collect($plan['rows']['profile_version_domains'])->where('inherited', true)->count());
        $this->assertSame(1, collect($plan['rows']['profile_version_periods'])->where('inherited', true)->count());

        $this->confirmRecovering($import, $plan['fingerprint'], ['assessment_profiles' => [$this->draftProfile->ulid]]);

        $this->assertSame($versions, $this->inTenant(fn (): int => AssessmentProfileVersion::count()));
    }

    #[Test]
    public function a_profile_with_another_ulid_but_the_identity_of_a_deleted_one_is_deleted_too(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->draftProfile->fresh()->delete());
        $newUlid = strtolower((string) Str::ulid());

        // The same profile under another ulid, as a backup from another account would bring it.
        $copy = tempnam(sys_get_temp_dir(), 'lapis-deleted-identity-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = str_replace($this->draftProfile->ulid, $newUlid, (string) $zip->getFromName('backup-lapis.json'));
        $zip->addFromString('backup-lapis.json', $json);
        $zip->close();
        $renamed = new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);

        $profiles = $this->total(AssessmentProfile::class);
        $import = $this->upload($renamed);
        $plan = $this->planFor($import);
        $row = $this->row($plan, 'assessment_profiles', $newUlid);

        $this->assertSame('deleted', $row['classification']);
        $this->assertTrue($row['recoverable']);

        // No collision on the unique identity, and nothing is created.
        $this->confirmPlain($import);
        $this->assertSame($profiles, $this->total(AssessmentProfile::class));
        $this->assertTrue($this->trashed(AssessmentProfile::class, $this->draftProfile->ulid));

        // Recovering brings back the deleted profile itself, under its own ulid.
        $again = $this->upload($renamed);
        $this->confirmRecovering($again, $this->planFor($again)['fingerprint'], ['assessment_profiles' => [$newUlid]]);
        $this->assertFalse($this->trashed(AssessmentProfile::class, $this->draftProfile->ulid));
        $this->assertSame($profiles, $this->total(AssessmentProfile::class));
    }

    // --- Blocks ----------------------------------------------------------------------------------------

    #[Test]
    public function a_homework_marking_is_not_recovered_when_a_current_one_exists_for_the_same_student_and_day(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(function (): void {
            $this->homework->fresh()->delete();
            EvidenceRecord::create([
                'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[0]->id, 'occurred_at' => '2025-10-23 00:00:00',
                'kind' => EvidenceKind::Homework, 'homework_status' => HomeworkStatus::Done, 'description' => '', 'created_by' => $this->teacher->id,
            ]);
        });
        $import = $this->upload($file);
        $plan = $this->planFor($import);
        $row = $this->row($plan, 'evidence_records', $this->homework->ulid);

        $this->assertSame('deleted', $row['classification']);
        $this->assertFalse($row['recoverable']);
        $this->assertSame('Já existe uma marcação atual para este aluno nesse dia.', $row['recovery_blocked_reason']);

        $this->confirmPost($import, ['plan_fingerprint' => $plan['fingerprint'], 'recover' => ['evidence_records' => [$this->homework->ulid]]])
            ->assertSessionHasErrors('import');
        $this->assertTrue($this->trashed(EvidenceRecord::class, $this->homework->ulid));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
    }

    #[Test]
    public function whoever_does_not_teach_the_class_or_own_the_organization_cannot_recover_and_sees_a_neutral_label(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(function (): void {
            $this->noteA->fresh()->delete();
            $this->draftProfile->fresh()->delete();
        });
        $import = $this->upload($file);
        $other = User::factory()->create();

        $plan = $this->planFor($import, $other);
        $note = $this->row($plan, 'evidence_records', $this->noteA->ulid);
        $profile = $this->row($plan, 'assessment_profiles', $this->draftProfile->ulid);

        $this->assertFalse($note['recoverable']);
        $this->assertSame('Registo pedagógico', $note['recovery_label']);
        $this->assertFalse($profile['recoverable']);
        $this->assertSame('Perfil de avaliação', $profile['recovery_label']);

        // The teacher sees what the record is.
        $own = $this->row($this->planFor($import), 'evidence_records', $this->noteA->ulid);
        $this->assertTrue($own['recoverable']);
        $this->assertStringContainsString('7.º A Eliminados', $own['recovery_label']);
        $this->assertStringContainsString('Aluno Um', $own['recovery_label']);
        $this->assertStringNotContainsString('autonomia', $own['recovery_label'], 'Nunca a descrição livre.');

        // Even with a valid fingerprint, the executor refuses and writes nothing.
        $this->expectException(RestoreBlockedException::class);

        try {
            $this->inTenant(fn () => app(ExecuteDataImport::class)
                ->execute($import, $other, ['evidence_records' => [$this->noteA->ulid]], $plan['fingerprint']));
        } finally {
            $this->assertTrue($this->trashed(EvidenceRecord::class, $this->noteA->ulid));
        }
    }

    #[Test]
    #[DataProvider('classBoundDomains')]
    public function a_deleted_record_of_an_archived_class_is_neither_offered_nor_written(string $domain): void
    {
        $file = $this->backupUpload();
        [$modelClass] = $this->subjectOf($domain);
        $ulid = $this->alterAndDelete($domain);
        $this->inTenant(fn () => $this->class->fresh()->forceFill(['archived_at' => now()])->save());
        $import = $this->upload($file);
        $plan = $this->planFor($import);

        $row = $this->row($plan, $domain, $ulid);
        $this->assertFalse($row['recoverable']);
        $this->assertSame('Turma arquivada: reative-a antes de restaurar dados para ela.', $row['recovery_blocked_reason']);

        // Uma confirmação forjada, a escolher o registo na mesma, não escreve nada.
        try {
            $this->inTenant(fn () => app(ExecuteDataImport::class)->execute($import, $this->teacher, [$domain => [$ulid]], $plan['fingerprint']));
            $this->fail('A recuperação numa turma arquivada devia ser recusada.');
        } catch (RestoreBlockedException) {
            $this->assertTrue($this->trashed($modelClass, $ulid), 'O registo continua eliminado.');
        }

        // Reativada a turma, o mesmo registo recupera-se.
        $this->inTenant(fn () => $this->class->fresh()->forceFill(['archived_at' => null])->save());
        $again = $this->upload($file);
        $replan = $this->planFor($again);
        $this->assertTrue($this->row($replan, $domain, $ulid)['recoverable']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function classBoundDomains(): array
    {
        return [
            'registo pedagógico' => ['evidence_records'],
            'estratégia' => ['interventions'],
            'elemento de avaliação' => ['instruments'],
        ];
    }

    #[Test]
    public function a_profile_with_a_current_twin_is_not_recoverable(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('O índice único da identidade impede, em MySQL, este estado; a regra é defensiva.');
        }

        $file = $this->backupUpload();
        $this->inTenant(function (): void {
            $this->draftProfile->fresh()->delete();
            Schema::table('assessment_profiles', fn (Blueprint $table) => $table->dropUnique('assessment_profiles_identity_unique'));
            AssessmentProfile::factory()->recycle($this->organization)->create([
                'academic_year_id' => $this->year->id, 'subject_id' => $this->subject->id, 'name' => 'Perfil de rascunho',
            ]);
        });

        $row = $this->row($this->planFor($this->upload($file)), 'assessment_profiles', $this->draftProfile->ulid);

        $this->assertFalse($row['recoverable']);
        $this->assertStringContainsString('Já existe um perfil de avaliação atual', $row['recovery_blocked_reason']);
    }

    #[Test]
    public function another_organizations_deleted_record_is_neither_revealed_nor_recovered(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->noteA->fresh()->delete());

        $stranger = User::factory()->create();
        $strangerOrganization = $stranger->personalOrganization();
        $import = $this->uploadInto($strangerOrganization, $stranger, $file);
        $plan = $this->planFor($import, $stranger, $strangerOrganization);

        $this->assertNotContains('deleted', collect($plan['rows']['evidence_records'])->pluck('classification')->all());
        $this->assertSame('new', $this->row($plan, 'evidence_records', $this->noteA->ulid)['classification']);

        $this->confirmPost($import, ['plan_fingerprint' => $plan['fingerprint'], 'recover' => ['evidence_records' => [$this->noteA->ulid]]], $stranger, $strangerOrganization)
            ->assertSessionHasErrors('import');

        $this->assertTrue($this->trashed(EvidenceRecord::class, $this->noteA->ulid));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
        $this->assertSame(0, $this->inTenant(fn (): int => EvidenceRecord::withTrashed()->count(), $strangerOrganization));
    }

    // --- Preview ↔ execution -------------------------------------------------------------------------

    #[Test]
    public function a_wrong_fingerprint_refuses_everything_and_leaves_the_import_confirmable(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->noteB->fresh()->forceDelete());
        $import = $this->upload($file);

        $this->confirmPost($import, ['plan_fingerprint' => str_repeat('a', 64)])
            ->assertSessionHasErrors('import');

        $this->assertStringContainsString(self::CHANGED_MESSAGE, session('errors')->first('import'));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
        $this->assertFalse($this->inTenant(fn (): bool => EvidenceRecord::where('ulid', $this->noteB->ulid)->exists()), 'Nada foi gravado.');
    }

    #[Test]
    public function a_selection_without_a_fingerprint_is_refused(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->noteA->fresh()->delete());
        $import = $this->upload($file);

        $this->confirmPost($import, ['recover' => ['evidence_records' => [$this->noteA->ulid]]])->assertSessionHasErrors('import');

        $this->assertTrue($this->trashed(EvidenceRecord::class, $this->noteA->ulid));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
    }

    #[Test]
    public function something_deleted_between_the_preview_and_the_confirmation_refuses_it(): void
    {
        $file = $this->backupUpload();
        $import = $this->upload($file);
        $fingerprint = $this->planFor($import)['fingerprint'];

        $this->inTenant(fn () => $this->noteB->fresh()->delete());

        $this->confirmPost($import, ['plan_fingerprint' => $fingerprint])->assertSessionHasErrors('import');
        $this->assertStringContainsString(self::CHANGED_MESSAGE, session('errors')->first('import'));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);

        // Altering a record has the same effect.
        $this->inTenant(fn () => $this->noteB->fresh()->restore());
        $stable = $this->planFor($import)['fingerprint'];
        $this->inTenant(fn () => $this->noteA->fresh()->forceFill(['description' => 'Mudou entretanto.'])->saveQuietly());
        $this->confirmPost($import, ['plan_fingerprint' => $stable])->assertSessionHasErrors('import');
    }

    #[Test]
    public function the_right_fingerprint_passes_and_an_old_confirmation_without_one_still_works(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->noteB->fresh()->forceDelete());
        $import = $this->upload($file);

        $this->assertSame(DataImportStatus::Imported, $this->confirmRecovering($import, $this->planFor($import)['fingerprint'], [])->status);

        $this->inTenant(fn () => $this->noteB->fresh()?->forceDelete());
        $again = $this->upload($file);
        $this->assertSame(DataImportStatus::Imported, $this->confirmPlain($again)->status);
    }

    #[Test]
    public function the_request_is_validated(): void
    {
        $import = $this->upload($this->backupUpload());
        $fingerprint = $this->planFor($import)['fingerprint'];

        $this->confirmPost($import, ['plan_fingerprint' => $fingerprint, 'recover' => ['lessons' => [$this->noteA->ulid]]])
            ->assertSessionHasErrors('recover');
        $this->confirmPost($import, ['plan_fingerprint' => $fingerprint, 'recover' => ['evidence_records' => ['not-a-ulid']]])
            ->assertSessionHasErrors('recover.evidence_records.0');

        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
    }

    #[Test]
    public function only_who_asked_for_the_import_may_confirm_a_recovery(): void
    {
        $import = $this->upload($this->backupUpload());
        $other = User::factory()->create();
        $this->organization->members()->attach($other, ['joined_at' => now()]);

        $this->confirmPost($import, ['plan_fingerprint' => 'x', 'recover' => ['evidence_records' => [$this->noteA->ulid]]], $other)->assertForbidden();
    }

    /**
     * Only SOME of the deleted records are chosen: what hangs from a chosen one
     * comes back with it, what hangs from one left deleted is not written.
     */
    #[Test]
    public function a_partial_selection_only_brings_back_the_dependents_of_what_was_chosen(): void
    {
        $file = $this->backupUpload();
        $firstItem = $this->items[0];
        $scoresPerItem = count($this->enrollments);

        $this->inTenant(function () use ($firstItem): void {
            // The element loses one item (and its scores) for good, then is deleted.
            StudentItemScore::query()->where('instrument_item_id', $firstItem->id)->delete();
            ItemDomainAllocation::query()->where('instrument_item_id', $firstItem->id)->delete();
            $firstItem->delete();
            $this->instrument->fresh()->delete();

            // The strategy loses its review for good, then is deleted too.
            $this->review->delete();
            $this->intervention->fresh()->delete();

            $this->noteA->fresh()->delete();
            $this->noteB->fresh()->delete();
        });

        $import = $this->upload($file);
        $base = $this->planFor($import);
        $selection = ['instruments' => [$this->instrument->ulid], 'evidence_records' => [$this->noteA->ulid]];
        $chosen = $this->inTenant(fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $this->organization, $this->teacher, [], $selection));

        // The plan the teacher confirms: the element's missing item is new again,
        // the review of the strategy left deleted is not.
        $this->assertSame('recover', $this->row($chosen, 'instruments', $this->instrument->ulid)['classification']);
        $this->assertSame('new', $this->row($chosen, 'instrument_items', $firstItem->ulid)['classification']);
        $this->assertSame('deleted', $this->row($chosen, 'interventions', $this->intervention->ulid)['classification']);
        $reviewRow = $this->row($chosen, 'intervention_reviews', $this->review->ulid);
        $this->assertSame('deleted', $reviewRow['classification']);
        $this->assertTrue($reviewRow['inherited']);

        $done = $this->confirmRecovering($import, $base['fingerprint'], $selection);

        $this->assertSame(1, $done->summary['instruments_recovered']);
        $this->assertSame(1, $done->summary['evidence_records_recovered']);
        $this->assertSame(0, $done->summary['interventions_recovered']);
        $this->assertSame(0, $done->summary['interventions_created']);

        $this->assertFalse($this->trashed(Instrument::class, $this->instrument->ulid));
        $this->assertFalse($this->trashed(EvidenceRecord::class, $this->noteA->ulid));
        $this->assertTrue($this->trashed(EvidenceRecord::class, $this->noteB->ulid));
        $this->assertTrue($this->trashed(Intervention::class, $this->intervention->ulid));

        $this->inTenant(function () use ($firstItem, $scoresPerItem): void {
            $item = InstrumentItem::where('ulid', $firstItem->ulid)->sole();
            $this->assertSame($this->instrument->id, $item->instrument_id);
            $this->assertSame($scoresPerItem, StudentItemScore::where('instrument_item_id', $item->id)->count());
            $this->assertSame(2, InstrumentItem::where('instrument_id', $this->instrument->id)->count());
            // Nothing was written under the strategy that stayed deleted.
            $this->assertSame(0, InterventionReview::where('intervention_id', $this->intervention->id)->count());
            $this->assertSame(1, Intervention::withTrashed()->count());
        });
    }

    /**
     * Recovery is one more thing a confirmation does, so everything that already
     * stops a confirmation stops it too: an account winding down, an organization
     * winding down, and a support session impersonating the teacher.
     */
    #[Test]
    public function a_recovery_is_refused_during_a_closure_and_during_impersonation(): void
    {
        $file = $this->backupUpload();
        $this->inTenant(fn () => $this->noteA->fresh()->delete());
        $import = $this->upload($file);
        $payload = ['plan_fingerprint' => $this->planFor($import)['fingerprint'], 'recover' => ['evidence_records' => [$this->noteA->ulid]]];

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id, 'impersonator_id' => 999])
            ->post("/data-imports/{$import->ulid}/confirm", $payload)->assertForbidden();

        $this->teacher->forceFill(['closure_requested_at' => now(), 'scheduled_deletion_at' => now()->addDays(60)])->save();
        $this->confirmPost($import, $payload)->assertForbidden();
        $this->teacher->forceFill(['closure_requested_at' => null, 'scheduled_deletion_at' => null])->save();

        $this->organization->forceFill(['closure_requested_at' => now(), 'scheduled_deletion_at' => now()->addDays(90)])->save();
        $this->confirmPost($import, $payload)->assertForbidden();

        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
        $this->assertTrue($this->trashed(EvidenceRecord::class, $this->noteA->ulid));
    }

    /**
     * A student's identity erased from the account is personal data that left on
     * purpose. Recovering a record about that student puts the RECORD back and
     * nothing else: the name in the file is neither written back nor shown.
     */
    #[Test]
    public function recovering_a_record_never_brings_back_an_erased_student_identity(): void
    {
        $file = $this->backupUpload();
        $studentId = $this->enrollments[0]->student_id;

        $this->inTenant(function () use ($studentId): void {
            $this->noteA->fresh()->delete();
            StudentIdentity::query()->where('student_id', $studentId)->delete();
        });

        $import = $this->upload($file);
        $plan = $this->planFor($import);
        $row = $this->row($plan, 'evidence_records', $this->noteA->ulid);
        $this->assertTrue($row['recoverable']);
        $this->assertStringNotContainsString('Aluno Um', $row['recovery_label']);
        $this->assertStringNotContainsString('Aluno Um', (string) json_encode($plan['rows'], JSON_UNESCAPED_UNICODE));

        $this->confirmRecovering($import, $plan['fingerprint'], ['evidence_records' => [$this->noteA->ulid]]);

        $this->assertFalse($this->trashed(EvidenceRecord::class, $this->noteA->ulid));
        $this->inTenant(fn () => $this->assertSame(0, StudentIdentity::query()->where('student_id', $studentId)->count()));
    }
}

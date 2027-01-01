<?php

namespace Tests\Feature\DataImports;

use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InstrumentStudentComment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\Import\Backup\BuildReplacementPlan;
use App\Services\Import\Backup\ValidateBackupPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * As salvaguardas do restauro com substituição, a partir dos casos da revisão independente:
 * uma edição feita depois da pré-visualização não é pisada, um texto nunca passa para o registo
 * de outro aluno, o que um colega escreveu fica, uma inscrição que mudou de estado não desaparece
 * da pré-visualização, os números aparecem certos e a auditoria diz que linhas mudaram.
 */
final class RestoreWithReplacementSafetyTest extends TestCase
{
    use BuildsCompleteBackupScenario;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    private UploadedFile $backup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = $this->scenarioTeacher();
        $this->organization = $this->teacher->personalOrganization();
        $this->subscribeOrganizationTo($this->organization, 'base');
        $this->class = $this->buildCompleteScenario($this->teacher);
        $this->inOrg(function (): void {
            Instrument::query()->update(['status' => 'in_correction']);
            $instrument = Instrument::query()->firstOrFail();
            $ana = $this->student(1);
            InstrumentStudentComment::create(['instrument_id' => $instrument->id, 'enrollment_id' => $ana->id, 'body' => 'Comentario original.', 'lock_version' => 1, 'created_by' => $this->teacher->id]);
            EvidenceRecord::create(['class_id' => $this->class->id, 'enrollment_id' => $ana->id, 'occurred_at' => '2025-10-21 09:00:00', 'kind' => EvidenceKind::Note, 'description' => 'Texto sobre a Ana.', 'created_by' => $this->teacher->id]);
        });
        $this->backup = $this->exportZip($this->teacher, $this->organization);
    }

    private function inOrg(callable $c): mixed
    {
        return $this->inOrganization($this->organization, $c);
    }

    private function student(int $n): Enrollment
    {
        return Enrollment::query()->where('class_id', $this->class->id)->where('class_number', $n)->firstOrFail();
    }

    private function score(): StudentItemScore
    {
        return StudentItemScore::query()->whereHas('item', fn ($q) => $q->where('code', 'Q1'))->where('enrollment_id', $this->student(1)->id)->firstOrFail();
    }

    private function preview($import): array
    {
        $props = [];
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->get("/data-imports/{$import->ulid}")->assertOk()->assertInertia(function ($p) use (&$props): void {
                $props = $p->toArray()['props'];
            });

        return $props;
    }

    /** Every domain on offer, each with its fingerprint — what ticking all the boxes sends. */
    private function all(array $replacement): array
    {
        return ['replace' => collect($replacement['domains'])->where('count', '>', 0)->pluck('fingerprint', 'domain')->all(), 'replace_confirmed' => '1'];
    }

    private function confirm($import, array $payload)
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])->post("/data-imports/{$import->ulid}/confirm", $payload);
    }

    #[Test]
    public function p1_edit_between_preview_and_confirm_must_not_be_overwritten(): void
    {
        $this->inOrg(function (): void {
            $this->score()->update(['points_earned' => 2]);
            InstrumentStudentComment::query()->firstOrFail()->update(['body' => 'Alterado 1.']);
            EvidenceRecord::query()->firstOrFail()->update(['description' => 'Alterado 1.']);
        });
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $before = $this->preview($import);

        // Outro separador / coprofessor escreve DEPOIS da pre-visualizacao.
        $this->inOrg(function (): void {
            $this->score()->update(['points_earned' => 9, 'lock_version' => 7]);
            InstrumentStudentComment::query()->firstOrFail()->update(['body' => 'Escrito depois da pre-visualizacao.', 'lock_version' => 7]);
            EvidenceRecord::query()->firstOrFail()->update(['description' => 'Escrito depois da pre-visualizacao.']);
        });
        $after = $this->preview($import);

        $this->assertNotSame($before['replacement']['fingerprint'], $after['replacement']['fingerprint'], 'O estado de hoje faz parte da impressão digital.');
        $this->confirm($import, ['plan_fingerprint' => $before['plan']['fingerprint']] + $this->all($before['replacement']))->assertSessionHasErrors('import');

        $now = $this->inOrg(fn () => [(float) $this->score()->points_earned, InstrumentStudentComment::query()->firstOrFail()->body, EvidenceRecord::query()->firstOrFail()->description]);
        $this->assertSame([9.0, 'Escrito depois da pre-visualizacao.', 'Escrito depois da pre-visualizacao.'], $now);
    }

    #[Test]
    public function p2_record_moved_to_another_student_must_not_receive_the_old_text(): void
    {
        $this->inOrg(function (): void {
            EvidenceRecord::query()->firstOrFail()->update(['enrollment_id' => $this->student(2)->id, 'description' => 'Texto sobre o Bruno.']);
        });
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $r = $this->preview($import)['replacement'];
        if ($r['total'] > 0) {
            $this->confirm($import, $this->all($r))->assertSessionHasNoErrors();
        }
        $record = $this->inOrg(fn () => EvidenceRecord::query()->firstOrFail());
        $this->assertSame('Texto sobre o Bruno.', $this->inOrg(fn () => $record->description), 'o registo do Bruno recebeu o texto da Ana');
    }

    #[Test]
    public function p3_comment_written_by_a_colleague_must_not_be_replaced(): void
    {
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);
        $this->inOrg(function () use ($colleague): void {
            $this->class->teachers()->attach($colleague, ['role' => 'co_teacher']);
            $old = InstrumentStudentComment::query()->firstOrFail();
            [$i, $e] = [$old->instrument_id, $old->enrollment_id];
            $old->delete();
            InstrumentStudentComment::create(['instrument_id' => $i, 'enrollment_id' => $e, 'body' => 'Do colega.', 'lock_version' => 1, 'created_by' => $colleague->id, 'updated_by' => $colleague->id]);
        });
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $r = $this->preview($import)['replacement'];
        if ($r['total'] > 0) {
            $this->confirm($import, $this->all($r))->assertSessionHasNoErrors();
        }
        $this->assertSame('Do colega.', $this->inOrg(fn () => InstrumentStudentComment::query()->firstOrFail()->body));
    }

    #[Test]
    public function p4_student_whose_enrolment_changed_state_is_silently_left_out(): void
    {
        $this->inOrg(function (): void {
            $this->score()->update(['points_earned' => 2]);
            InstrumentStudentComment::query()->firstOrFail()->update(['body' => 'Alterado 1.']);
            $this->student(1)->forceFill(['status' => EnrollmentStatus::Left, 'left_on' => '2025-12-01'])->save();
        });
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $props = $this->preview($import);
        $this->assertNotEmpty($props['replacement']['domains'], 'nem substituidos nem listados como recusados');
    }

    #[Test]
    public function p5_preview_of_integer_points_in_the_file_matches_what_is_applied(): void
    {
        $json = $this->backupJson($this->backup);
        foreach ($json['student_item_scores'] as &$row) {
            if ((float) $row['points_earned'] === 8.0) {
                $row['points_earned'] = 10;
            }
        }
        unset($row);
        $path = tempnam(sys_get_temp_dir(), 'rv').'.json';
        file_put_contents($path, json_encode($json));
        $file = new UploadedFile($path, 'backup.json', 'application/json', null, true);
        $import = $this->uploadBackup($file, $this->organization, $this->teacher);
        $r = $this->preview($import)['replacement'];
        $this->assertSame('10 pontos', $r['domains'][0]['examples'][0]['backup']);
    }

    #[Test]
    public function p6_forged_file_without_class_rows_by_a_non_teaching_member_replaces_nothing(): void
    {
        $this->inOrg(function (): void {
            $this->score()->update(['points_earned' => 2]);
        });
        $intruder = User::factory()->create();
        $this->organization->members()->attach($intruder, ['joined_at' => now()]);
        $json = $this->backupJson($this->backup);
        $json['classes'] = [];
        $plan = $this->inOrg(function () use ($json, $intruder): array {
            $v = app(ValidateBackupPayload::class)->validate((string) json_encode($json));
            $rows = app(BuildImportPlan::class)->build($v['canonical'], $this->organization, $intruder, [])['rows'];

            return app(BuildReplacementPlan::class)->build($v['canonical'], $rows, $this->organization, $intruder);
        });
        $this->assertSame(0, $plan['total']);
    }

    #[Test]
    public function p7_replacement_leaves_a_trace_of_which_record_and_comment(): void
    {
        $this->inOrg(function (): void {
            InstrumentStudentComment::query()->firstOrFail()->update(['body' => 'Alterado 1.']);
            EvidenceRecord::query()->firstOrFail()->update(['description' => 'Alterado 1.']);
        });
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $r = $this->preview($import)['replacement'];
        $this->confirm($import, $this->all($r))->assertSessionHasNoErrors();
        $events = AuditEvent::withoutGlobalScope('organization')->whereIn('event', ['data_import.replaced', 'record.updated', 'instrument.student_comment_updated'])->get()
            ->map(fn ($e) => [$e->event, $e->subject_type, $e->properties])->all();
        $replaced = AuditEvent::withoutGlobalScope('organization')->where('event', 'data_import.replaced')->firstOrFail();
        $this->assertCount(1, $replaced->properties['rows']['evidence_records']);
        $this->assertCount(1, $replaced->properties['rows']['instrument_student_comments']);
        $this->assertStringNotContainsString('Texto sobre a Ana', (string) json_encode($replaced->properties));
    }
}

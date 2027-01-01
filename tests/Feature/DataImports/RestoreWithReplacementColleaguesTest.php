<?php

namespace Tests\Feature\DataImports;

use App\Actions\DataImports\ApplyReplacements;
use App\Models\DataImportStatus;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InstrumentStudentComment;
use App\Models\Organization;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\RecordScores;
use App\Services\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * O restauro com substituição e os colegas da turma: o que outro professor marcou, lançou ou
 * acrescentou depois da cópia fica como está; a recusa numa turma arquivada diz o motivo certo; uma
 * edição a meio da transação recusa a confirmação; recuperar e substituir juntos funciona.
 */
final class RestoreWithReplacementColleaguesTest extends TestCase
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

    private function colleague(): User
    {
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);
        $this->inOrg(fn () => $this->class->teachers()->attach($colleague, ['role' => 'co_teacher']));

        return $colleague;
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

    private function all(array $r): array
    {
        return ['replace' => collect($r['domains'])->where('count', '>', 0)->pluck('fingerprint', 'domain')->all(), 'replace_confirmed' => '1'];
    }

    private function confirm($import, array $payload)
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])->post("/data-imports/{$import->ulid}/confirm", $payload);
    }

    #[Test]
    public function n1_colleague_marks_absent_after_the_copy(): void
    {
        $colleague = $this->colleague();
        $this->inOrg(function () use ($colleague): void {
            $score = $this->score();
            app(RecordScores::class)->save(Instrument::query()->firstOrFail(), [[
                'enrollment_id' => $score->enrollment_id, 'instrument_item_id' => $score->instrument_item_id,
                'result_state' => ResultState::Absent->value, 'lock_version' => $score->lock_version,
            ]], $colleague);
        });
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $r = $this->preview($import)['replacement'];
        $this->assertSame(0, $r['total'], 'a marcacao do colega e oferecida para substituicao');
    }

    #[Test]
    public function n2_colleague_edits_my_record_through_the_app(): void
    {
        $colleague = $this->colleague();
        $record = $this->inOrg(fn () => EvidenceRecord::query()->firstOrFail());
        $this->actingAs($colleague)->withSession(['organization_id' => $this->organization->id])
            ->put("/records/{$record->ulid}", ['kind' => 'note', 'enrollment_id' => $record->enrollment_id, 'occurred_at' => '2025-10-21 09:00', 'description' => 'Acrescento do colega.'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Acrescento do colega.', $this->inOrg(fn () => EvidenceRecord::query()->firstOrFail()->description));
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $r = $this->preview($import)['replacement'];
        $this->assertSame(0, $r['total'], 'o texto do colega e oferecido para substituicao');
    }

    #[Test]
    public function n3_archived_class_says_the_right_reason(): void
    {
        $this->inOrg(function (): void {
            $this->score()->update(['points_earned' => 2]);
            InstrumentStudentComment::query()->firstOrFail()->update(['body' => 'Alterado.']);
            EvidenceRecord::query()->firstOrFail()->update(['description' => 'Alterado.']);
            $this->class->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
        });
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $r = $this->preview($import)['replacement'];
        $this->assertStringNotContainsString('mudou de aluno', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function n4_edit_inside_the_transaction_is_refused_and_import_stays_confirmable(): void
    {
        $this->inOrg(function (): void {
            $this->score()->update(['points_earned' => 2]);
            InstrumentStudentComment::query()->firstOrFail()->update(['body' => 'Alterado.']);
        });
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $r = $this->preview($import)['replacement'];
        $this->app->bind(ApplyReplacements::class, fn ($app) => new class($app->make(RecordScores::class), $app->make(AuditLog::class)) extends ApplyReplacements
        {
            protected function comment(int $id, string $body, array $expected, User $actor): void
            {
                InstrumentStudentComment::query()->whereKey($id)->firstOrFail()->update(['body' => 'A meio.', 'lock_version' => 9]);
                parent::comment($id, $body, $expected, $actor);
            }
        });
        $this->confirm($import, $this->all($r))->assertSessionHasErrors('import');
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
        $this->assertSame(2.0, $this->inOrg(fn () => (float) $this->score()->points_earned));
    }

    #[Test]
    public function n5_recover_and_replace_together(): void
    {
        $this->inOrg(function (): void {
            $this->score()->update(['points_earned' => 2]);
            $extra = EvidenceRecord::create(['class_id' => $this->class->id, 'enrollment_id' => $this->student(2)->id, 'occurred_at' => '2025-10-22 09:00:00', 'kind' => EvidenceKind::Note, 'description' => 'Extra.', 'created_by' => $this->teacher->id]);
        });
        $backup = $this->exportZip($this->teacher, $this->organization);
        $ulid = $this->inOrg(function (): string {
            $extra = EvidenceRecord::query()->where('occurred_at', '2025-10-22 09:00:00')->firstOrFail();
            $extra->delete();
            $this->score()->update(['points_earned' => 3]);

            return $extra->ulid;
        });
        $import = $this->uploadBackup($backup, $this->organization, $this->teacher);
        $props = $this->preview($import);
        $this->confirm($import, ['plan_fingerprint' => $props['plan']['fingerprint'], 'recover' => ['evidence_records' => [$ulid]]] + $this->all($props['replacement']))->assertSessionHasNoErrors();
        $this->assertSame(2.0, $this->inOrg(fn () => (float) $this->score()->points_earned));
    }
}

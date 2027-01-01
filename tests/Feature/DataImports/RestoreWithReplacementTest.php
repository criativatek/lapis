<?php

namespace Tests\Feature\DataImports;

use App\Actions\DataImports\ApplyReplacements;
use App\Actions\DataImports\WritePersonalPlanning;
use App\Models\AuditEvent;
use App\Models\DataImport;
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
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\Import\Backup\BuildReplacementPlan;
use App\Services\Import\Backup\ValidateBackupPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * O RESTAURO COM SUBSTITUIÇÃO: uma opção expressa, por cima do restauro que só acrescenta.
 *
 * O cenário: o professor faz a cópia, depois altera por engano uma pontuação, um comentário e o
 * texto de um registo. Restaurar sem a opção deixa tudo como está (`conflict`); com a opção, a
 * pré-visualização diz o que muda e a confirmação repõe os valores da cópia — dentro da mesma
 * transação, que desfaz tudo se alguma coisa falhar a meio.
 */
class RestoreWithReplacementTest extends TestCase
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

        $this->inOrganization($this->organization, function (): void {
            Instrument::query()->where('class_id', $this->class->id)->update(['status' => 'in_correction']);
            $instrument = Instrument::query()->where('class_id', $this->class->id)->firstOrFail();
            $ana = Enrollment::query()->where('class_id', $this->class->id)->where('class_number', 1)->firstOrFail();

            InstrumentStudentComment::create(['instrument_id' => $instrument->id, 'enrollment_id' => $ana->id, 'body' => 'Resolveu a Q2 com um método próprio.', 'lock_version' => 1]);
            EvidenceRecord::create([
                'class_id' => $this->class->id, 'enrollment_id' => $ana->id, 'occurred_at' => '2025-10-21 09:00:00',
                'kind' => EvidenceKind::Note, 'description' => 'Explicou a resolução ao grupo.', 'created_by' => $this->teacher->id,
            ]);
        });

        $this->backup = $this->exportZip($this->teacher, $this->organization);

        // Depois da cópia, por engano.
        $this->inOrganization($this->organization, function (): void {
            $this->anaScoreOn('Q1')->update(['points_earned' => 2]);
            InstrumentStudentComment::query()->firstOrFail()->update(['body' => 'Texto escrito por cima.']);
            EvidenceRecord::query()->where('kind', EvidenceKind::Note)->firstOrFail()->update(['description' => 'Apagado sem querer.']);
        });
    }

    private function anaScoreOn(string $code): StudentItemScore
    {
        return StudentItemScore::query()
            ->whereHas('item', fn ($query) => $query->where('code', $code))
            ->whereHas('enrollment', fn ($query) => $query->where('class_id', $this->class->id)->where('class_number', 1))
            ->firstOrFail();
    }

    /**
     * @return array{points: string, comment: string, record: string}
     */
    private function current(): array
    {
        return $this->inOrganization($this->organization, fn (): array => [
            'points' => (string) (float) $this->anaScoreOn('Q1')->fresh()?->points_earned,
            'comment' => (string) InstrumentStudentComment::query()->firstOrFail()->body,
            'record' => (string) EvidenceRecord::query()->where('kind', EvidenceKind::Note)->firstOrFail()->description,
        ]);
    }

    private function preview(DataImport $import): array
    {
        $props = [];

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->get("/data-imports/{$import->ulid}")->assertOk()
            ->assertInertia(function ($page) use (&$props): void {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function confirm(DataImport $import, array $payload): TestResponse
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->post("/data-imports/{$import->ulid}/confirm", $payload);
    }

    #[Test]
    public function by_default_the_restore_only_inserts_and_keeps_what_is_there(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $this->confirm($import, [])->assertSessionHasNoErrors();

        $this->assertSame(['points' => '2', 'comment' => 'Texto escrito por cima.', 'record' => 'Apagado sem querer.'], $this->current());
    }

    #[Test]
    public function the_preview_counts_and_names_what_would_be_replaced_with_neutral_labels(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $replacement = $this->preview($import)['replacement'];

        $this->assertSame(3, $replacement['total']);
        $byDomain = collect($replacement['domains'])->keyBy('domain');
        $this->assertSame(1, $byDomain['student_item_scores']['count']);
        $this->assertSame(1, $byDomain['instrument_student_comments']['count']);
        $this->assertSame(1, $byDomain['evidence_records']['count']);

        $score = $byDomain['student_item_scores']['examples'][0];
        $this->assertSame('«Ficha de avaliação», questão Q1, 7.º A, aluno n.º 1', $score['label']);
        $this->assertSame('2 pontos', $score['current']);
        $this->assertSame('8 pontos', $score['backup']);

        // Nenhum nome de aluno nem texto livre na pré-visualização da substituição.
        $json = json_encode($replacement, JSON_UNESCAPED_UNICODE);
        foreach (['Ana Fictícia', 'método próprio', 'Texto escrito por cima', 'Explicou a resolução', 'Apagado sem querer'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $json);
        }
        $this->assertArrayNotHasKey('changes', $replacement);
    }

    #[Test]
    public function with_the_option_and_the_confirmation_the_backup_values_come_back_and_are_audited(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $fingerprint = collect($this->preview($import)['replacement']['domains'])->pluck('fingerprint', 'domain')->all();

        $this->confirm($import, ['replace' => $fingerprint, 'replace_confirmed' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(['points' => '8', 'comment' => 'Resolveu a Q2 com um método próprio.', 'record' => 'Explicou a resolução ao grupo.'], $this->current());
        $this->assertSame(DataImportStatus::Imported, $import->fresh()->status);
        $this->assertEquals(['student_item_scores' => 1, 'instrument_student_comments' => 1, 'evidence_records' => 1], $import->fresh()->summary['replaced'], 'O MySQL reordena as chaves JSON.');

        $event = AuditEvent::withoutGlobalScope('organization')->where('event', 'data_import.replaced')->firstOrFail();
        $this->assertEquals(['student_item_scores' => 1, 'instrument_student_comments' => 1, 'evidence_records' => 1], $event->properties['replaced']);
    }

    /** One box per domain: choosing the scores leaves the comment and the record as they are. */
    #[Test]
    public function only_the_chosen_domains_are_replaced(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $fingerprints = collect($this->preview($import)['replacement']['domains'])->pluck('fingerprint', 'domain')->all();

        $this->confirm($import, ['replace' => ['student_item_scores' => $fingerprints['student_item_scores']], 'replace_confirmed' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(['points' => '8', 'comment' => 'Texto escrito por cima.', 'record' => 'Apagado sem querer.'], $this->current());
        $this->assertEquals(['student_item_scores' => 1, 'instrument_student_comments' => 0, 'evidence_records' => 0], $import->fresh()->summary['replaced'], 'O MySQL reordena as chaves JSON.');
    }

    /** A fingerprint of another domain, or a domain the preview did not offer, is refused. */
    #[Test]
    public function a_fingerprint_that_does_not_belong_to_the_domain_is_refused(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $fingerprints = collect($this->preview($import)['replacement']['domains'])->pluck('fingerprint', 'domain')->all();

        $this->confirm($import, ['replace' => ['student_item_scores' => $fingerprints['evidence_records']], 'replace_confirmed' => '1'])->assertSessionHasErrors('import');
        $this->confirm($import, ['replace' => ['classifications' => 'x'], 'replace_confirmed' => '1'])->assertSessionHasErrors('replace');

        $this->assertSame('2', $this->current()['points']);
    }

    #[Test]
    public function the_option_without_the_explicit_confirmation_is_refused_and_nothing_changes(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $fingerprint = collect($this->preview($import)['replacement']['domains'])->pluck('fingerprint', 'domain')->all();

        $this->confirm($import, ['replace' => $fingerprint])->assertSessionHasErrors('replace_confirmed');

        $this->assertSame(['points' => '2', 'comment' => 'Texto escrito por cima.', 'record' => 'Apagado sem querer.'], $this->current());
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
    }

    #[Test]
    public function a_preview_that_no_longer_describes_the_account_is_refused(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $fingerprint = collect($this->preview($import)['replacement']['domains'])->pluck('fingerprint', 'domain')->all();

        // Entre a pré-visualização e a confirmação, o professor corrige o comentário à mão.
        $this->inOrganization($this->organization, fn () => InstrumentStudentComment::query()->firstOrFail()->update(['body' => 'Resolveu a Q2 com um método próprio.']));

        $this->confirm($import, ['replace' => $fingerprint, 'replace_confirmed' => '1'])->assertSessionHasErrors('import');

        $this->assertSame('2', $this->current()['points']);
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
    }

    /** Falha a meio da substituição: a transação desfaz tudo e a conta fica como estava. */
    #[Test]
    public function a_failure_halfway_through_the_replacement_puts_everything_back(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $fingerprint = collect($this->preview($import)['replacement']['domains'])->pluck('fingerprint', 'domain')->all();
        $before = $this->tenantState($this->organization);

        // As pontuações já foram substituídas quando o registo falha.
        $this->app->bind(ApplyReplacements::class, fn ($app) => new class($app->make(RecordScores::class), $app->make(AuditLog::class)) extends ApplyReplacements
        {
            protected function record(int $id, string $description, array $expected): void
            {
                throw new RuntimeException('Falha simulada a meio da substituição.');
            }
        });

        $this->confirm($import, ['replace' => $fingerprint, 'replace_confirmed' => '1'])->assertSessionHasErrors('import');

        $this->assertSame(['points' => '2', 'comment' => 'Texto escrito por cima.', 'record' => 'Apagado sem querer.'], $this->current());
        $this->assertSame($before, $this->tenantState($this->organization));
        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'data_import.replaced')->count());
    }

    /** Falha num escritor que corre DEPOIS da substituição: também volta tudo atrás. */
    #[Test]
    public function a_failure_after_the_replacement_puts_everything_back(): void
    {
        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $fingerprint = collect($this->preview($import)['replacement']['domains'])->pluck('fingerprint', 'domain')->all();

        $this->mock(WritePersonalPlanning::class, fn ($mock) => $mock->shouldReceive('write')->andThrow(new RuntimeException('Falha simulada depois da substituição.')));

        $this->confirm($import, ['replace' => $fingerprint, 'replace_confirmed' => '1'])->assertSessionHasErrors('import');

        $this->assertSame(['points' => '2', 'comment' => 'Texto escrito por cima.', 'record' => 'Apagado sem querer.'], $this->current());
    }

    /** A máscara de turmas que o utilizador pode escrever: numa turma arquivada nada é substituído. */
    #[Test]
    public function nothing_is_replaced_in_a_class_the_user_cannot_write(): void
    {
        $this->inOrganization($this->organization, fn () => $this->class->forceFill(['status' => 'archived', 'archived_at' => now()])->save());

        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $replacement = $this->preview($import)['replacement'];

        $this->assertSame(0, $replacement['total']);
        $this->assertNotEmpty(collect($replacement['domains'])->flatMap(fn (array $domain): array => $domain['refused'])->all());
    }

    #[Test]
    public function an_observer_of_the_class_gets_nothing_to_replace(): void
    {
        $observer = User::factory()->create();
        $this->organization->members()->attach($observer, ['joined_at' => now()]);
        $this->inOrganization($this->organization, fn () => $this->class->teachers()->attach($observer, ['role' => 'observer']));

        $plan = $this->inOrganization($this->organization, function () use ($observer): array {
            $canonical = $this->backupJson($this->backup);
            $validated = app(ValidateBackupPayload::class)->validate((string) json_encode($canonical));
            $rows = app(BuildImportPlan::class)->build($validated['canonical'], $this->organization, $observer, [])['rows'];

            return app(BuildReplacementPlan::class)->build($validated['canonical'], $rows, $this->organization, $observer);
        });

        $this->assertSame(0, $plan['total']);
        $this->assertSame([], $plan['changes']);
    }

    /** Nunca substitui dados de outra organização: o mesmo ficheiro noutra conta só acrescenta. */
    #[Test]
    public function another_organization_restoring_the_same_file_replaces_nothing_of_this_one(): void
    {
        $other = User::factory()->create();
        $otherOrganization = $other->personalOrganization();
        $this->subscribeOrganizationTo($otherOrganization, 'base');
        $before = $this->current();

        $import = $this->uploadBackup($this->backup, $otherOrganization, $other);
        $props = [];
        $this->actingAs($other)->withSession(['organization_id' => $otherOrganization->id])
            ->get("/data-imports/{$import->ulid}")->assertInertia(function ($page) use (&$props): void {
                $props = $page->toArray()['props'];
            });

        $this->assertSame(0, $props['replacement']['total']);
        $this->assertSame($before, $this->current());
    }

    #[Test]
    public function a_completed_correction_is_not_replaced_and_says_why(): void
    {
        $this->inOrganization($this->organization, fn () => Instrument::query()->where('class_id', $this->class->id)->update(['status' => 'completed']));

        $import = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $scores = collect($this->preview($import)['replacement']['domains'])->firstWhere('domain', 'student_item_scores');

        $this->assertSame(0, $scores['count']);
        $this->assertStringContainsString('reabra-a', $scores['refused'][0]['reason']);
    }

    #[Test]
    public function a_replace_only_restore_can_be_confirmed_when_nothing_is_new(): void
    {
        $first = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $this->confirm($first, [])->assertSessionHasNoErrors();

        $second = $this->uploadBackup($this->backup, $this->organization, $this->teacher);
        $props = $this->preview($second);
        $this->assertFalse($props['plan']['can_confirm']);
        $this->assertSame(3, $props['replacement']['total']);

        $this->confirm($second, ['replace' => collect($props['replacement']['domains'])->pluck('fingerprint', 'domain')->all(), 'replace_confirmed' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('8', $this->current()['points']);
        $this->assertSame(ResultState::Assessed, $this->inOrganization($this->organization, fn () => $this->anaScoreOn('Q1')->result_state));
    }
}

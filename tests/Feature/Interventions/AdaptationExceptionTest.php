<?php

namespace Tests\Feature\Interventions;

use App\Models\AssessmentAdaptationException;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\User;
use App\Services\EnrollmentHistory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Classes\ClassAccessTestCase;

/**
 * EE06 — a exceção à aplicação de uma adaptação num elemento de avaliação: só o que não correu
 * como previsto, quando o professor o escreve. A falta de registo não diz nada, não se conta e
 * não é uma pendência; e a nota não sai de onde foi escrita.
 */
class AdaptationExceptionTest extends ClassAccessTestCase
{
    private const NOTE = 'NOTA-DA-EXCECAO-RESERVADA';

    private Instrument $instrument;

    private Enrollment $student;

    private Enrollment $other;

    private Intervention $measure;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->asTenant(function (): void {
            $this->instrument = $this->class->instruments()->orderBy('id')->firstOrFail();
            $this->instrument->forceFill(['applied_on' => '2026-12-10'])->save();
            [$this->student, $this->other] = $this->class->enrollments()->orderBy('class_number')->take(2)->get()->all();
        });
        $this->measure = $this->measureOf($this->student);
    }

    private function measureOf(Enrollment $enrollment, EvaluationAdaptationCode $code = EvaluationAdaptationCode::ExtraTime): Intervention
    {
        return $this->asTenant(function () use ($enrollment, $code): Intervention {
            $measure = new Intervention;
            $measure->forceFill([
                'class_id' => $this->class->id, 'enrollment_id' => $enrollment->id, 'target_type' => InterventionTargetType::Student,
                'intervention_type' => InterventionType::ExtraTime, 'domain_relation' => InterventionDomainRelation::None, 'title' => 'Medida',
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2026-11-01', 'evaluation_adaptation_code' => $code, 'created_by' => $this->teacher->id,
            ])->save();
            $measure->participants()->sync([$enrollment->id]);

            return $measure;
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function register(array $overrides = [], ?User $as = null, ?Enrollment $enrollment = null): TestResponse
    {
        return $this->as($as ?? $this->teacher)->putJson(
            route('instruments.students.adaptation-exception', [$this->instrument->ulid, ($enrollment ?? $this->student)->ulid], false),
            $overrides + ['measure' => $this->measure->ulid, 'code' => 'extra_time', 'outcome' => 'not_applied', 'note' => self::NOTE, 'lock_version' => 0],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function exceptions(?User $as = null, string $route = 'instruments.show'): ?array
    {
        $response = $this->as($as ?? $this->teacher)->get(route($route, $this->instrument->ulid, false))->assertOk();

        return AssertableInertia::fromTestResponse($response)->toArray()['props']['assessmentAdaptations']['exceptions'] ?? null;
    }

    private function stored(): int
    {
        return AssessmentAdaptationException::withoutGlobalScope('organization')->count();
    }

    #[Test]
    public function an_exception_is_registered_corrected_and_withdrawn_and_nothing_else_is_written(): void
    {
        $this->assertNull($this->exceptions()['records'][0]['exception'], 'Sem registo não se diz nada.');
        $before = $this->snapshot();

        $this->register()->assertRedirect();
        $record = $this->exceptions()['records'][0];
        $this->assertSame(['outcome' => 'not_applied', 'outcome_label' => 'Não foi aplicada', 'note' => self::NOTE, 'lock_version' => 1], $record['exception']);

        $this->register(['outcome' => 'applied_differently', 'note' => '  ', 'lock_version' => 1], $this->coTeacher)->assertRedirect();
        $this->assertSame(['outcome' => 'applied_differently', 'outcome_label' => 'Aplicada de outra forma', 'note' => null, 'lock_version' => 2], $this->exceptions()['records'][0]['exception']);

        $this->register(['outcome' => null, 'lock_version' => 2])->assertRedirect();
        $this->assertNull($this->exceptions()['records'][0]['exception']);
        $this->assertSame(0, $this->stored());

        $after = $this->snapshot();
        unset($before['assessment_adaptation_exceptions'], $after['assessment_adaptation_exceptions']);
        $this->assertSame($before, $after);
    }

    /**
     * Sessão de suporte técnico: quem dá suporte não regista nem retira, pelo professor, como
     * correu uma adaptação — nem numa exceção nova nem numa que já exista.
     */
    #[Test]
    public function during_a_support_session_an_exception_is_neither_registered_nor_withdrawn(): void
    {
        // Uma exceção que o professor já registou, fora da sessão de suporte.
        $this->register()->assertRedirect();
        $before = $this->snapshot();

        $url = route('instruments.students.adaptation-exception', [$this->instrument->ulid, $this->student->ulid], false);
        $attempts = [
            'registar outra' => ['measure' => $this->measure->ulid, 'code' => 'extra_time', 'outcome' => 'applied_differently', 'note' => self::NOTE.'-suporte', 'lock_version' => 1],
            'retirar' => ['measure' => $this->measure->ulid, 'code' => 'extra_time', 'outcome' => null, 'lock_version' => 1],
        ];

        foreach ($attempts as $payload) {
            $this->as($this->teacher)->withSession(['impersonator_id' => $this->teacher->id + 1000])
                ->putJson($url, $payload)
                ->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, $this->stored());
    }

    #[Test]
    public function the_note_is_encrypted_and_the_audit_carries_no_text(): void
    {
        $this->register()->assertRedirect();
        $raw = (string) DB::table('assessment_adaptation_exceptions')->value('note');
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString(self::NOTE, $raw);

        $this->register(['note' => self::NOTE.'-2', 'lock_version' => 1])->assertRedirect();
        $this->assertStringNotContainsString(self::NOTE, (string) DB::table('assessment_adaptation_exceptions')->value('note'));
        $this->assertSame(self::NOTE.'-2', $this->exceptions()['records'][0]['exception']['note']);

        $events = AuditEvent::withoutGlobalScopes()->where('event', 'like', 'instrument.adaptation_exception_%')->get();
        $this->assertSame(['instrument.adaptation_exception_created', 'instrument.adaptation_exception_updated'], $events->pluck('event')->all());
        $name = $this->asTenant(fn (): string => (string) $this->student->student->identity->display_name);
        $this->assertStringNotContainsString(self::NOTE, (string) json_encode($events->toArray()));
        $this->assertStringNotContainsString($name, (string) json_encode($events->toArray(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function two_windows_never_overwrite_each_other(): void
    {
        $this->register()->assertRedirect();
        $this->register(['note' => 'outra'])->assertUnprocessable()->assertJsonValidationErrors('outcome');
        $this->register(['outcome' => null, 'lock_version' => 7])->assertUnprocessable();
        $this->assertSame(self::NOTE, $this->exceptions()['records'][0]['exception']['note']);
    }

    #[Test]
    public function only_who_assesses_the_class_writes_and_the_observer_reads_only_what_is_registered(): void
    {
        $this->assertNull($this->exceptions($this->observer), 'Sem registo, quem só lê não vê nada sobre a aplicação.');
        $this->register(as: $this->observer)->assertForbidden();
        $this->register()->assertRedirect();

        $read = $this->exceptions($this->observer);
        $this->assertFalse($read['can_write']);
        $this->assertFalse($read['can_add']);
        $this->assertCount(1, $read['records']);

        $this->archive();
        $this->register(['lock_version' => 1])->assertForbidden();
    }

    #[Test]
    public function it_must_be_an_adaptation_of_that_student_in_force_on_a_day_that_has_come(): void
    {
        $this->register(enrollment: $this->other)->assertUnprocessable();
        $this->register(['code' => 'separate_room'])->assertUnprocessable();
        $this->register(['code' => 'inventado'])->assertUnprocessable();
        $this->register(['outcome' => 'applied_as_planned'])->assertUnprocessable();
        $this->register(['note' => str_repeat('a', 301)])->assertUnprocessable();

        $elsewhere = $this->asTenant(fn (): Enrollment => Enrollment::factory()->recycle($this->teacher->personalOrganization())->create());
        $this->register(enrollment: $elsewhere)->assertNotFound();

        // Antes do dia do elemento (hoje é 2026-12-15) não há nada que tenha corrido de outra maneira.
        $this->asTenant(fn () => $this->instrument->forceFill(['applied_on' => '2026-12-16'])->save());
        $this->register()->assertUnprocessable();
        $this->assertFalse($this->exceptions()['can_add']);

        $this->asTenant(fn () => $this->instrument->forceFill(['applied_on' => '2026-12-10', 'status' => InstrumentStatus::Cancelled])->save());
        $this->register()->assertForbidden();
        $this->assertSame(0, $this->stored());
    }

    /** A medida pode mudar: o que se registou continua a ler-se e a poder retirar-se. */
    #[Test]
    public function an_exception_outlives_the_end_of_the_measure_and_can_still_be_withdrawn(): void
    {
        $this->register()->assertRedirect();
        $this->asTenant(fn () => $this->measure->forceFill(['status' => InterventionStatus::Concluded, 'concluded_on' => '2026-12-14'])->save());

        $read = $this->exceptions();
        $this->assertCount(1, $read['records']);
        $this->assertFalse($read['records'][0]['in_force']);
        $this->assertSame('Tempo suplementar para realização da prova', $read['records'][0]['label']);

        $this->register(['outcome' => null, 'lock_version' => 1])->assertRedirect();
        $this->assertNull($this->exceptions());
        // E já não se regista uma nova numa medida que não está em vigor.
        $this->register()->assertUnprocessable();
    }

    #[Test]
    public function with_the_measure_or_the_element_deleted_it_is_not_read_and_comes_back_with_them(): void
    {
        $this->register()->assertRedirect();
        $this->as($this->teacher)->delete(route('interventions.destroy', $this->measure->ulid, false))->assertRedirect();
        $this->assertNull($this->exceptions());
        $this->assertSame(1, $this->stored());

        $this->asTenant(fn () => Intervention::withTrashed()->findOrFail($this->measure->id)->restore());
        $this->assertNotNull($this->exceptions()['records'][0]['exception']);

        $this->asTenant(fn () => $this->instrument->delete());
        $this->assertSame(1, $this->stored());
    }

    #[Test]
    public function since_the_start_shows_it_beside_the_element_and_says_nothing_when_there_is_none(): void
    {
        $read = fn (): array => $this->as($this->teacher)->getJson(route('interventions.since-start', $this->measure->ulid, false))->assertOk()->json('elements.0.results.0');
        $before = $read();
        $this->assertSame([], $before['exceptions']);

        $this->register()->assertRedirect();
        $after = $read();
        $this->assertSame([['outcome_label' => 'Não foi aplicada', 'note' => self::NOTE]], $after['exceptions']);
        unset($before['exceptions'], $after['exceptions']);
        $this->assertSame($before, $after, 'O resultado não muda.');
    }

    #[Test]
    public function it_changes_no_calculation_and_never_reaches_a_document_of_the_class(): void
    {
        $official = fn (): mixed => AssertableInertia::fromTestResponse($this->as($this->teacher)->get(route('instruments.show', $this->instrument->ulid, false)))->toArray()['props']['official'];
        $before = $official();
        $this->register()->assertRedirect();
        $this->assertSame($before, $official());

        $period = $this->asTenant(fn () => $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $element = $this->instrument->ulid;

        foreach ([
            route('instruments.preparation-sheet', [$element, 'como' => '1'], false), route('instruments.grid-document', $element, false),
            route('instruments.results', $element, false), route('instruments.results.report', $element, false), route('instruments.comments', $element, false),
            route('assessments.show', $element, false), '/classes/'.$this->class->ulid.'/pauta-avaliacao', route('dashboard', [], false),
            route('reports.measures-map.show', [$this->class->ulid, 'adaptacoes' => '1'], false), route('interventions.show', $this->class->ulid, false),
            '/classes/'.$this->class->ulid.'/evolucao/'.$this->student->ulid,
        ] as $page) {
            $content = (string) $this->as($this->teacher)->get($page)->assertOk()->getContent();
            $this->assertStringNotContainsString(self::NOTE, $content, $page);
            $this->assertStringNotContainsString('not_applied', $content, $page);
        }

        $package = $this->as($this->teacher)->get(route('evaluation-sheets.meeting-package', [$this->class->ulid, $period->ulid], false))->assertOk();
        $this->assertStringNotContainsString(self::NOTE, (string) ($package->getContent() ?: ''));
    }

    /** Quem toca nas exceções é uma lista fechada; nem IA, nem documentos, nem email, nem pesquisa. */
    #[Test]
    public function the_readers_of_the_exceptions_are_a_closed_list(): void
    {
        $readers = [];

        foreach (File::allFiles(app_path()) as $file) {
            if (preg_match('/AssessmentAdaptationException|AdaptationExceptions\b|assessment_adaptation_exceptions/', (string) file_get_contents($file->getPathname())) === 1) {
                $readers[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }

        $this->assertEqualsCanonicalizing([
            'Actions/Accounts/AnonymiseClosedAccount.php',
            'Actions/DataExports/GenerateDataExport.php',
            'Actions/DataImports/ExecuteDataImport.php',
            'Actions/DataImports/WriteAdaptationExceptions.php',
            'Http/Controllers/AdaptationExceptionController.php',
            'Models/AssessmentAdaptationException.php',
            'Services/EnrollmentHistory.php',
            'Services/Import/Backup/BuildAdaptationExceptionsPlan.php',
            'Services/Import/Backup/BuildImportPlan.php',
            'Services/Import/Backup/ValidateAdaptationExceptionRows.php',
            'Services/Import/Backup/ValidateBackupPayload.php',
            // O restauro não escreve uma exceção numa turma que quem restaura não pode escrever (só o nome do domínio).
            'Services/Import/Backup/WritableClasses.php',
            'Services/Interventions/AdaptationExceptions.php',
            'Services/Interventions/ElementAdaptations.php',
            // E17, P5: ao lado da revisão da medida, só a quem lê os resultados da turma.
            'Services/Interventions/MeasureReviewContext.php',
            'Services/Interventions/SinceMeasureStarted.php',
            // EE21: os dois documentos que levam o facto, do autor que leciona a turma.
            'Services/Reporting/Source/AccompanimentSynthesisSource.php',
            'Services/Reporting/Source/StudentReportSource.php',
            'Support/Import/Backup/BackupSchemaCompatibility.php',
        ], $readers);
    }

    /** Nenhum texto da interface sugere que, sem registo, a adaptação foi aplicada. */
    #[Test]
    public function no_text_suggests_that_without_a_record_the_adaptation_was_applied(): void
    {
        foreach (['components/interventions/AdaptationExceptionDialog.vue', 'components/interventions/AdaptationExceptionsPanel.vue', 'components/instruments/AdaptationMarker.vue', 'components/interventions/SinceMeasureStarted.vue'] as $file) {
            $template = strstr((string) file_get_contents(resource_path('js/'.$file)), '<template>');
            $this->assertDoesNotMatchRegularExpression('/aplicadas? como previsto|por registar|em falta|por confirmar/iu', (string) $template, $file);
        }
    }

    #[Test]
    public function removing_a_student_asks_before_the_exceptions_go(): void
    {
        $this->register()->assertRedirect();
        $this->asTenant(function (): void {
            $history = app(EnrollmentHistory::class);
            $this->assertContains('exceções à aplicação de adaptações', $history->needsConfirmation($this->student));
            $this->assertSame([$this->student->id], array_keys($history->labelsNeedingConfirmationIn($this->class)));
        });
    }

    #[Test]
    public function the_migration_is_idempotent_and_refuses_to_go_back_with_data(): void
    {
        $migration = require base_path('database/migrations/2027_02_08_000100_create_assessment_adaptation_exceptions_table.php');
        $migration->up();
        $this->register()->assertRedirect();

        try {
            $migration->down();
            $this->fail('A reversão devia recusar-se com dados.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        if (DB::getDriverName() === 'mysql') {
            $this->assertThrows(fn () => DB::table('assessment_adaptation_exceptions')->update(['outcome' => 'applied_as_planned']), QueryException::class);
        }

        DB::table('assessment_adaptation_exceptions')->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('assessment_adaptation_exceptions'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('assessment_adaptation_exceptions'));
    }
}

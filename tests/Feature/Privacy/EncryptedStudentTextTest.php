<?php

namespace Tests\Feature\Privacy;

use App\Models\CharacterisationRevision;
use App\Models\CharacterisationSource;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\ExternalSubjectResult;
use App\Models\Instrument;
use App\Models\InstrumentStudentComment;
use App\Models\Intervention;
use App\Models\InterventionReview;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentResponse;
use App\Models\SubjectParticipation;
use App\Models\User;
use App\Services\Characterisation\RecordCharacterisation;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * O texto livre sobre um aluno (0.294.0) guarda-se cifrado em repouso, lê-se igual pelo
 * modelo, e a migração converte o que já existia — uma vez, sem perder nada, e de volta.
 */
class EncryptedStudentTextTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'SEGREDO-DE-TESTE-ANA';

    private Organization $organization;

    private SchoolClass $class;

    private Enrollment $enrollment;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->teacher = User::factory()->create();
        $this->class = SchoolClass::factory()->create(['organization_id' => $this->organization->getKey()]);
        $this->enrollment = Enrollment::factory()->create([
            'organization_id' => $this->organization->getKey(),
            'class_id' => $this->class->getKey(),
        ]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2027_03_10_000100_encrypt_free_text_about_students.php');
    }

    private function raw(string $table, int $id, string $column): ?string
    {
        $value = DB::table($table)->where('id', $id)->value($column);

        return $value === null ? null : (string) $value;
    }

    private function assertSealed(string $table, int $id, string $column, string $plain): void
    {
        $raw = $this->raw($table, $id, $column);

        $this->assertNotNull($raw, "{$table}.{$column} ficou nulo");
        $this->assertStringNotContainsString(self::SECRET, $raw, "{$table}.{$column} está em claro");
        $this->assertNotSame($plain, $raw);
        $this->assertSame($plain, Crypt::decryptString($raw), "{$table}.{$column} não abre para o texto original");
    }

    /**
     * Cria uma linha de cada tabela com texto «Ana SEGREDO» e devolve onde está.
     *
     * @return array<string, array{0: string, 1: int, 2: string, 3: string}> chave => [tabela, id, coluna, texto]
     */
    private function seedRows(): array
    {
        return $this->asTenant(function (): array {
            $rows = [];
            $note = fn (string $what): string => self::SECRET.' — '.$what.' com acentuação e «aspas».';

            $intervention = Intervention::create([
                'class_id' => $this->class->getKey(),
                'enrollment_id' => $this->enrollment->getKey(),
                'target_type' => 'student',
                'intervention_type' => 'learning_reinforcement',
                'purpose' => 'recovery',
                'domain_relation' => 'none',
                'title' => $note('título'),
                'motive_label' => $note('motivo'),
                'strategy_label' => $note('estratégia'),
                'objective' => $note('objetivo'),
                'description' => $note('descrição'),
                'frequency' => $note('frequência'),
                'tracking_indicator' => $note('indicador'),
                'status' => 'in_progress',
                'started_on' => '2026-09-20',
                'created_by' => $this->teacher->getKey(),
            ]);

            foreach (['title', 'motive_label', 'strategy_label', 'objective', 'description', 'frequency', 'tracking_indicator'] as $column) {
                $rows["interventions.{$column}"] = ['interventions', (int) $intervention->getKey(), $column, $intervention->{$column}];
            }

            $review = InterventionReview::create([
                'intervention_id' => $intervention->getKey(),
                'reviewed_on' => '2026-10-01',
                'notes' => $note('revisão'),
                'reviewed_by' => $this->teacher->getKey(),
            ]);
            $rows['intervention_reviews.notes'] = ['intervention_reviews', (int) $review->getKey(), 'notes', $review->notes];

            $record = EvidenceRecord::create([
                'class_id' => $this->class->getKey(),
                'enrollment_id' => $this->enrollment->getKey(),
                'kind' => EvidenceKind::Difficulty,
                'occurred_at' => '2026-10-02',
                'description' => $note('ocorrência'),
                'created_by' => $this->teacher->getKey(),
            ]);
            $rows['evidence_records.description'] = ['evidence_records', (int) $record->getKey(), 'description', $record->description];

            $instrument = Instrument::factory()->create([
                'organization_id' => $this->organization->getKey(),
                'class_id' => $this->class->getKey(),
            ]);
            $comment = InstrumentStudentComment::create([
                'instrument_id' => $instrument->getKey(),
                'enrollment_id' => $this->enrollment->getKey(),
                'body' => $note('comentário'),
                'lock_version' => 1,
                'created_by' => $this->teacher->getKey(),
            ]);
            $rows['instrument_student_comments.body'] = ['instrument_student_comments', (int) $comment->getKey(), 'body', $comment->body];

            $participation = SubjectParticipation::factory()->create([
                'organization_id' => $this->organization->getKey(),
                'enrollment_id' => $this->enrollment->getKey(),
                'note' => $note('não frequência'),
            ]);
            $rows['subject_participations.note'] = ['subject_participations', (int) $participation->getKey(), 'note', $participation->note];

            $external = ExternalSubjectResult::factory()->create([
                'organization_id' => $this->organization->getKey(),
                'enrollment_id' => $this->enrollment->getKey(),
                'note' => $note('resultado externo'),
            ]);
            $rows['external_subject_results.note'] = ['external_subject_results', (int) $external->getKey(), 'note', $external->note];

            $characterisation = new EnrollmentCharacterisation(['enrollment_id' => $this->enrollment->getKey()]);
            $sections = [];
            foreach (['summary', 'strengths', 'interests', 'needs', 'barriers', 'participation'] as $section) {
                $sections[$section] = $note($section);
            }
            app(RecordCharacterisation::class)->apply($characterisation, $sections, $this->teacher);
            foreach ($sections as $section => $text) {
                $rows["enrollment_characterisations.{$section}"] = ['enrollment_characterisations', (int) $characterisation->getKey(), $section, $text];
            }

            // Uma segunda gravação deixa uma revisão com o texto anterior.
            app(RecordCharacterisation::class)->apply($characterisation, ['needs' => 'Nova versão'], $this->teacher, CharacterisationSource::Manual);
            $rows['enrollment_characterisations.needs'][3] = 'Nova versão';
            $revision = CharacterisationRevision::query()->orderByDesc('id')->firstOrFail();
            $rows['characterisation_revisions.previous_values'] = [
                'characterisation_revisions', (int) $revision->getKey(), 'previous_values',
                (string) json_encode(['needs' => $note('needs')], JSON_UNESCAPED_UNICODE),
            ];

            return $rows;
        });
    }

    #[Test]
    public function every_field_is_ciphertext_in_the_database_and_reads_back_equal_through_the_model(): void
    {
        $rows = $this->seedRows();

        foreach ($rows as [$table, $id, $column, $plain]) {
            if ($table === 'characterisation_revisions') {
                $raw = (string) $this->raw($table, $id, $column);
                $this->assertStringNotContainsString(self::SECRET, $raw);
                $this->assertSame(['needs' => $this->readNeedsOf($id)], json_decode(Crypt::decryptString($raw), true));

                continue;
            }

            $this->assertSealed($table, $id, $column, $plain);
        }

        $this->asTenant(function (): void {
            $intervention = Intervention::query()->sole();
            $this->assertStringStartsWith(self::SECRET, $intervention->title);
            $this->assertStringStartsWith(self::SECRET, $intervention->objective);
            $this->assertStringStartsWith(self::SECRET, EvidenceRecord::query()->sole()->description);
            $this->assertStringStartsWith(self::SECRET, InstrumentStudentComment::query()->sole()->body);
            $this->assertStringStartsWith(self::SECRET, EnrollmentCharacterisation::query()->sole()->barriers);
            $this->assertStringStartsWith(self::SECRET, CharacterisationRevision::query()->orderByDesc('id')->firstOrFail()->previous_values['needs']);
        });
    }

    private function readNeedsOf(int $revisionId): string
    {
        return $this->asTenant(fn (): string => CharacterisationRevision::query()->findOrFail($revisionId)->previous_values['needs']);
    }

    #[Test]
    public function an_empty_description_is_sealed_too_and_reads_back_empty(): void
    {
        $record = $this->asTenant(fn (): EvidenceRecord => EvidenceRecord::create([
            'class_id' => $this->class->getKey(),
            'enrollment_id' => $this->enrollment->getKey(),
            'kind' => EvidenceKind::Homework,
            'occurred_at' => '2026-10-02',
            'description' => '',
            'created_by' => $this->teacher->getKey(),
        ]));

        $this->assertNotSame('', $this->raw('evidence_records', (int) $record->getKey(), 'description'));
        $this->assertSame('', $this->asTenant(fn (): string => EvidenceRecord::query()->findOrFail($record->getKey())->description));
    }

    #[Test]
    public function the_self_assessment_texts_are_ciphertext_too(): void
    {
        $this->assertSame('encrypted', (new SelfAssessment)->getCasts()['reflection']);
        $this->assertSame('encrypted', (new SelfAssessmentResponse)->getCasts()['text_value']);
    }

    /**
     * Põe o texto em claro, como estava antes da 0.294.0, sem passar pelo cast.
     *
     * @param  array<string, array{0: string, 1: int, 2: string, 3: string}>  $rows
     * @return array<string, string> o valor em claro gravado, por chave
     */
    private function revertToPlain(array $rows): array
    {
        $plain = [];

        foreach ($rows as $key => [$table, $id, $column, $text]) {
            // A revisão guarda JSON: o que estava em claro é o JSON que o cast abre.
            $value = $table === 'characterisation_revisions'
                ? Crypt::decryptString((string) $this->raw($table, $id, $column))
                : $text;

            DB::table($table)->where('id', $id)->update([$column => $value]);
            $plain[$key] = $value;
        }

        return $plain;
    }

    #[Test]
    public function the_migration_seals_existing_plain_text_once_and_is_idempotent(): void
    {
        $rows = $this->seedRows();
        $plain = $this->revertToPlain($rows);

        // Uma linha a null e uma a '' (a coluna é NOT NULL) ficam como devem ficar.
        $emptyId = DB::table('evidence_records')->insertGetId([
            'ulid' => (string) Str::ulid(),
            'organization_id' => $this->organization->getKey(),
            'class_id' => $this->class->getKey(),
            'kind' => EvidenceKind::Homework->value,
            'occurred_at' => '2026-10-03 00:00:00',
            'description' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = $this->migration();
        $this->assertGreaterThan(0, array_sum($migration->unsealedCounts()));

        $migration->up();

        $this->assertSame(0, array_sum($migration->unsealedCounts()));

        $afterFirst = [];
        foreach ($rows as $key => [$table, $id, $column]) {
            $raw = (string) $this->raw($table, $id, $column);
            $this->assertStringNotContainsString(self::SECRET, $raw, $key);
            $this->assertSame($plain[$key], Crypt::decryptString($raw), $key);
            $afterFirst[$key] = $raw;
        }

        $this->assertSame('', Crypt::decryptString((string) $this->raw('evidence_records', $emptyId, 'description')));

        // Segunda execução: nada é cifrado outra vez (os bytes não mudam).
        $migration->up();

        foreach ($rows as $key => [$table, $id, $column]) {
            $this->assertSame($afterFirst[$key], $this->raw($table, $id, $column), "{$key} foi recifrado");
        }

        // E o modelo lê o texto original.
        $this->asTenant(function (): void {
            $this->assertStringStartsWith(self::SECRET, Intervention::query()->sole()->title);
            $this->assertStringStartsWith(self::SECRET, InterventionReview::query()->sole()->notes);
            $this->assertSame('Nova versão', EnrollmentCharacterisation::query()->sole()->needs);
            $this->assertStringStartsWith(self::SECRET, CharacterisationRevision::query()->orderByDesc('id')->firstOrFail()->previous_values['needs']);
        });
    }

    #[Test]
    public function a_null_stays_null_and_a_row_that_cannot_be_read_is_never_erased(): void
    {
        $this->seedRows();

        // Descrição e objetivo ficam nulos de propósito.
        $interventionId = (int) DB::table('interventions')->value('id');
        DB::table('interventions')->where('id', $interventionId)->update(['description' => null, 'objective' => null, 'title' => 'Em claro']);

        $migration = $this->migration();
        $migration->up();

        $this->assertNull($this->raw('interventions', $interventionId, 'description'));
        $this->assertNull($this->raw('interventions', $interventionId, 'objective'));
        $this->assertSame('Em claro', Crypt::decryptString((string) $this->raw('interventions', $interventionId, 'title')));
    }

    #[Test]
    public function an_unreadable_envelope_blocks_conversion_reversal_and_verification(): void
    {
        $this->seedRows();
        $id = (int) DB::table('interventions')->value('id');
        $migration = $this->migration();
        $unreadable = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('Texto de teste independente');
        DB::table('interventions')->where('id', $id)->update(['title' => $unreadable]);

        foreach (['up', 'down', 'unsealedCounts'] as $operation) {
            try {
                $migration->{$operation}();
                $this->fail("An unreadable envelope must prevent {$operation} from reporting success.");
            } catch (RuntimeException) {
                $this->assertSame($unreadable, $this->raw('interventions', $id, 'title'));
            }
        }
    }

    #[Test]
    public function an_unwritten_value_blocks_completion_of_conversion_in_either_direction(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite trigger simulating a guarded update that affected zero rows.');
        }

        $rows = $this->seedRows();
        [$recordTable, $recordId, $recordColumn, $recordPlain] = $rows['evidence_records.description'];
        $id = (int) DB::table('interventions')->value('id');
        $migration = $this->migration();

        DB::unprepared('CREATE TEMP TRIGGER skip_intervention_update BEFORE UPDATE ON interventions BEGIN SELECT RAISE(IGNORE); END');

        try {
            $sealed = (string) $this->raw('interventions', $id, 'title');

            try {
                $migration->down();
                $this->fail('A failed reversal must not be reported as completed.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Reversão da cifra', $exception->getMessage());
            }

            $this->assertSame($sealed, $this->raw('interventions', $id, 'title'));
            $this->assertSame($recordPlain, $this->raw($recordTable, $recordId, $recordColumn));
        } finally {
            DB::unprepared('DROP TRIGGER skip_intervention_update');
        }

        $plain = 'Texto fictício anterior à cifra';
        DB::table('interventions')->where('id', $id)->update(['title' => $plain]);
        DB::unprepared('CREATE TEMP TRIGGER skip_intervention_update BEFORE UPDATE ON interventions BEGIN SELECT RAISE(IGNORE); END');

        try {
            try {
                $migration->up();
                $this->fail('A failed conversion must not be reported as completed.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Cifra de texto sobre alunos incompleta', $exception->getMessage());
            }

            $this->assertSame($plain, $this->raw('interventions', $id, 'title'));
            $alreadySealed = (string) $this->raw($recordTable, $recordId, $recordColumn);
            $this->assertSame($recordPlain, Crypt::decryptString($alreadySealed));
        } finally {
            DB::unprepared('DROP TRIGGER skip_intervention_update');
        }

        $migration->up();
        $this->assertSame($plain, Crypt::decryptString((string) $this->raw('interventions', $id, 'title')));
        $this->assertSame($alreadySealed, $this->raw($recordTable, $recordId, $recordColumn));
        $this->assertSame(0, array_sum($migration->unsealedCounts()));
    }

    #[Test]
    public function the_reversal_returns_the_plain_text_and_is_idempotent(): void
    {
        $rows = $this->seedRows();
        $migration = $this->migration();

        $migration->down();

        foreach ($rows as $key => [$table, $id, $column]) {
            $raw = (string) $this->raw($table, $id, $column);
            // A secção `needs` foi reescrita («Nova versão») depois de criada; o resto leva o segredo.
            $key === 'enrollment_characterisations.needs'
                ? $this->assertSame('Nova versão', $raw)
                : $this->assertStringContainsString(self::SECRET, $raw, "{$key} não voltou a claro");
        }

        $before = DB::table('interventions')->value('title');
        $migration->down();
        $this->assertSame($before, DB::table('interventions')->value('title'));

        // E sobe outra vez, sem perder nada.
        $migration->up();
        $this->assertSame(0, array_sum($migration->unsealedCounts()));
        $this->asTenant(fn () => $this->assertStringStartsWith(self::SECRET, Intervention::query()->sole()->title));
    }
}

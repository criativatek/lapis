<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicYear;
use App\Models\CalendarEvent;
use App\Models\DataImport;
use App\Models\EnrollmentCharacterisation;
use App\Models\LessonSequence;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\Import\Backup\ReadBackupUpload;
use App\Services\StudentEnrollmentService;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Esquema 62 — a cópia pessoal leva o que deixava de fora sem motivo escrito, e restaura-o sem mudar os
 * resultados: a caracterização (aluno e turma), as decisões por domínio, os períodos sem frequência, os
 * resultados externos, o calendário e as suas exceções, as sequências de aulas, as marcas «são alunos
 * diferentes» e a data de nascimento. Uma cópia 60, 61 ou 62 continua a restaurar exatamente como o código
 * dessas versões a restaurava (referências geradas com esse código em `tests/Fixtures/Backup/`).
 *
 * Só dados fictícios.
 */
class CompleteBackupTest extends TestCase
{
    use BuildsCompleteBackupScenario;
    use RefreshDatabase;
    use SubscribesOrganizations;

    /** The collections schema 62 adds, and the table each one comes from. */
    private const array V62_COLLECTIONS = [
        'enrollment_characterisations' => 'enrollment_characterisations',
        'class_characterisations' => 'class_characterisations',
        'domain_appreciation_decisions' => 'domain_appreciation_decisions',
        'subject_participations' => 'subject_participations',
        'external_subject_results' => 'external_subject_results',
        'calendar_events' => 'calendar_events',
        'academic_calendar_exceptions' => 'academic_calendar_exceptions',
        'lesson_sequences' => 'lesson_sequences',
        'student_distinctions' => 'student_distinctions',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    #[Test]
    public function the_export_carries_every_domain_of_the_scenario_with_the_text_in_clear(): void
    {
        $teacher = $this->scenarioTeacher();
        $source = $teacher->personalOrganization();
        $this->buildCompleteScenario($teacher);

        $zip = $this->exportZip($teacher, $source);
        $json = $this->backupJson($zip);

        $this->assertSame(63, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(63, $json['schema_version']);

        foreach (self::V62_COLLECTIONS as $collection => $table) {
            $this->assertContains($collection, $json['capabilities']);
            $this->assertCount(DB::table($table)->where('organization_id', $source->id)->count(), $json[$collection], $collection);
            $this->assertNotEmpty($json[$collection], "O cenário tem {$collection}.");
        }

        // Read in clear (cifrado em repouso na base de dados, como as outras colunas cifradas).
        $characterisation = $json['enrollment_characterisations'][0];
        $this->assertSame('Aluna atenta, gosta de desafios.', $characterisation['summary']);
        $this->assertSame('Ansiedade em testes.', $characterisation['barriers']);
        $this->assertSame(self::SCENARIO_TEACHER_EMAIL, $characterisation['updated_by_email']);
        $this->assertSame([['ulid' => $characterisation['source_measures'][0]['ulid'], 'support_measure_level' => 'universal', 'support_measure_code' => 'pedagogical_differentiation', 'original_code' => 'DP', 'legal_framework_code' => null, 'unresolved_annotations' => null, 'confirmed_by_email' => self::SCENARIO_TEACHER_EMAIL, 'confirmed_at' => $characterisation['source_measures'][0]['confirmed_at']]], $characterisation['source_measures']);
        $this->assertStringNotContainsString('Aluna atenta', (string) DB::table('enrollment_characterisations')->value('summary'), 'Cifrado em repouso.');
        $this->assertSame('Frequenta PLNM no mesmo horário.', $json['subject_participations'][0]['note']);
        $this->assertSame(['5'], array_column(array_column($json['domain_appreciation_decisions'], 'scale_level'), 'code'));
        $this->assertSame('3.500', $json['external_subject_results'][0]['numeric_value']);
        $this->assertNotNull($json['external_subject_results'][0]['period']);
        $this->assertCount(2, $json['lesson_sequences'][0]['items']);
        $this->assertSame([$json['classes'][0]['ulid']], $json['calendar_events'][0]['class_ulids']);
        $this->assertSame(['2013-03-14', null, null], collect($json['students'])->sortBy('display_name')->pluck('birth_date')->values()->all());

        // Every id inside travels as a ulid or an email, never as a database id.
        foreach (self::V62_COLLECTIONS as $collection => $table) {
            $this->assertStringNotContainsString('"organization_id"', (string) json_encode($json[$collection]));
            $this->assertStringNotContainsString('"enrollment_id"', (string) json_encode($json[$collection]));
        }

        // The README says what the file does NOT carry.
        $archive = new ZipArchive;
        $archive->open($zip->getPathname());
        $readme = (string) $archive->getFromName('README.txt');
        $archive->close();
        $this->assertStringContainsString('O que esta cópia NÃO leva', $readme);
        $this->assertStringContainsString('fotografias dos alunos e o logótipo da escola', $readme);
        $this->assertStringContainsString('vai em claro', $readme);
    }

    #[Test]
    public function a_round_trip_into_a_new_organization_restores_the_same_data_and_the_same_engine_results(): void
    {
        $teacher = $this->scenarioTeacher();
        $source = $teacher->personalOrganization();
        $this->buildCompleteScenario($teacher);
        $sourceState = $this->tenantState($source);
        $sourceEngine = $this->engineReading($source, '7.º A');

        $zip = $this->exportZip($teacher, $source);
        $destination = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Conta nova']);
        $import = $this->uploadBackup($zip, $destination, $teacher);
        $this->confirmRestore($import, $destination, $teacher);

        $summary = $import->fresh()->summary ?? [];
        $this->assertSame(1, $summary['enrollment_characterisations_created']);
        $this->assertSame(1, $summary['class_characterisations_created']);
        $this->assertSame(1, $summary['domain_appreciation_decisions_created']);
        $this->assertSame(1, $summary['subject_participations_created']);
        $this->assertSame(1, $summary['external_subject_results_created']);
        $this->assertSame(1, $summary['calendar_events_created']);
        $this->assertSame(2, $summary['academic_calendar_exceptions_created']);
        $this->assertSame(1, $summary['lesson_sequences_created']);
        $this->assertSame(1, $summary['student_distinctions_created']);
        $this->assertSame(0, $summary['student_context_not_restored']);

        $this->assertSame($sourceState, $this->tenantState($destination));
        $this->assertSame($sourceEngine, $this->engineReading($destination, '7.º A'));

        // The same file a second time adds nothing.
        $again = $this->uploadBackup($zip, $destination, $teacher);
        $plan = $this->inOrganization($destination, fn (): array => app(BuildImportPlan::class)->build($again->canonical_snapshot ?? [], $destination, $teacher, []));
        $this->assertFalse($plan['can_confirm'], 'Uma segunda restauração não tem nada de novo.');

        foreach (array_keys(self::V62_COLLECTIONS) as $collection) {
            $this->assertSame(0, $plan['counts'][$collection]['new'] ?? 0, $collection);
        }
    }

    #[Test]
    public function without_the_windows_of_non_attendance_and_the_decisions_a_restore_would_read_other_results(): void
    {
        $teacher = $this->scenarioTeacher();
        $source = $teacher->personalOrganization();
        $this->buildCompleteScenario($teacher);
        $sourceEngine = $this->engineReading($source, '7.º A');

        // The file as schema 61 wrote it: none of what 62 adds.
        $json = $this->backupJson($this->exportZip($teacher, $source));
        $json['schema_version'] = 61;

        foreach (array_keys(self::V62_COLLECTIONS) as $collection) {
            unset($json[$collection]);
        }

        $destination = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Conta nova']);
        $import = $this->uploadBackup($this->jsonUpload($json), $destination, $teacher);
        $this->assertSame(61, $import->source_schema_version);
        $this->confirmRestore($import, $destination, $teacher);

        $this->assertNotSame($sourceEngine, $this->engineReading($destination, '7.º A'), 'O defeito corrigido: sem estas coleções o restauro lia outros resultados.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function legacyFixtures(): array
    {
        return ['cópia 60' => ['backup-v60'], 'cópia 61' => ['backup-v61'], 'cópia 62' => ['backup-v62']];
    }

    #[Test]
    #[DataProvider('legacyFixtures')]
    public function a_legacy_backup_restores_exactly_as_the_code_of_its_version_restored_it(string $fixture): void
    {
        $teacher = $this->scenarioTeacher();
        $path = base_path("tests/Fixtures/Backup/{$fixture}.json");
        $expected = json_decode((string) file_get_contents(base_path("tests/Fixtures/Backup/{$fixture}.restored.json")), true);
        $json = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($json);
        $this->assertLessThan(BackupSchemaCompatibility::CURRENT, $json['schema_version']);

        $destination = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Destino']);
        $import = $this->uploadBackup($this->jsonUpload($json), $destination, $teacher);
        $this->assertSame($json['schema_version'], $import->source_schema_version);

        // None of what a later schema adds is in the plan of an older file.
        $plan = $this->inOrganization($destination, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $destination, $teacher, []));
        $later = [...($json['schema_version'] < 62 ? array_keys(self::V62_COLLECTIONS) : []), 'learning_entries', 'learning_links'];

        foreach ($later as $collection) {
            $this->assertSame([], $plan['rows'][$collection], $collection);
        }

        $this->confirmRestore($import, $destination, $teacher);

        $this->assertSame($expected['state'], json_decode((string) json_encode($this->tenantState($destination)), true));
        $this->assertSame($expected['engine'], json_decode((string) json_encode($this->engineReading($destination, '7.º A')), true));
    }

    #[Test]
    public function no_copy_carries_another_organizations_or_a_colleagues_data(): void
    {
        $teacher = $this->scenarioTeacher();
        $source = $teacher->personalOrganization();
        $this->buildCompleteScenario($teacher);

        // Another teacher, another organization, the same kind of data.
        $other = User::factory()->create(['email' => 'outra.professora@exemplo.test']);
        $this->buildCompleteScenario($other);
        $otherUlids = $this->inOrganization($other->personalOrganization(), fn (): array => collect(self::V62_COLLECTIONS)
            ->except('student_distinctions')
            ->flatMap(fn (string $table): array => DB::table($table)->where('organization_id', $other->personalOrganization()->id)->pluck('ulid')->all())
            ->all());
        $this->assertNotEmpty($otherUlids);

        // A colleague in the teacher's own organization, with an event and a sequence of their own.
        $colleague = User::factory()->create();
        $this->inOrganization($source, function () use ($source, $colleague): void {
            (new CalendarEvent)->forceFill(['organization_id' => $source->id, 'user_id' => $colleague->id, 'type' => 'meeting', 'title' => 'Reunião do colega', 'starts_on' => '2025-11-03', 'ends_on' => '2025-11-03'])->save();
            $sequence = LessonSequence::query()->firstOrFail()->replicate(['ulid']);
            $sequence->forceFill(['user_id' => $colleague->id, 'name' => 'Sequência do colega'])->save();
        });

        $raw = (string) json_encode($this->backupJson($this->exportZip($teacher, $source)), JSON_UNESCAPED_UNICODE);

        foreach ($otherUlids as $ulid) {
            $this->assertStringNotContainsString((string) $ulid, $raw);
        }

        $this->assertStringNotContainsString('Reunião do colega', $raw);
        $this->assertStringNotContainsString('Sequência do colega', $raw);
        $this->assertStringNotContainsString('outra.professora@exemplo.test', $raw);
    }

    #[Test]
    public function a_row_that_points_at_nothing_or_at_another_organizations_identity_is_handled_without_failing_the_restore(): void
    {
        $teacher = $this->scenarioTeacher();
        $source = $teacher->personalOrganization();
        $this->buildCompleteScenario($teacher);
        $json = $this->backupJson($this->exportZip($teacher, $source));

        // One characterisation points at an enrolment that is not in the file; another has a ulid that a row of
        // another organization already holds.
        $foreignUlid = (string) $this->inOrganization($source, fn () => EnrollmentCharacterisation::query()->value('ulid'));
        $orphan = $json['enrollment_characterisations'][0];
        $orphan['ulid'] = (string) Str::ulid();
        $orphan['enrollment_ulid'] = (string) Str::ulid();
        $json['enrollment_characterisations'][] = $orphan;
        $json['subject_participations'][0]['state'] = 'algo_inventado';

        $destination = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Conta nova']);
        $import = $this->uploadBackup($this->jsonUpload($json), $destination, $teacher);
        $plan = $this->inOrganization($destination, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $destination, $teacher, []));
        $characterisations = collect($plan['rows']['enrollment_characterisations'])->keyBy('ulid');
        $this->assertSame('invalid', $characterisations[$orphan['ulid']]['classification']);
        $this->assertSame('new', $characterisations[$foreignUlid]['classification']);
        $this->assertFalse($characterisations[$foreignUlid]['preserve_ulid'], 'O ulid é de outra organização: o restauro dá-lhe outro.');
        // The window with an unknown state never reaches the plan: the validator refuses it, with its reason.
        $this->assertSame([], $plan['rows']['subject_participations']);
        $this->assertContains('subject_participations', array_column($import->canonical_snapshot['validation_issues'] ?? [], 'domain'));

        $this->confirmRestore($import, $destination, $teacher);
        $this->assertSame(1, $this->inOrganization($destination, fn (): int => EnrollmentCharacterisation::query()->count()));
        $this->assertSame(1, DB::table('enrollment_characterisations')->where('ulid', $foreignUlid)->count(), 'A linha da outra organização fica intacta e única.');
        $this->assertSame(0, $this->inOrganization($destination, fn (): int => DB::table('subject_participations')->where('organization_id', $destination->id)->count()));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rolesThatCannotWrite(): array
    {
        return [
            'não leciona a turma' => ['stranger', 'Não leciona esta turma: não pode restaurar dados para ela.'],
            'só observa a turma' => ['observer', 'Só observa esta turma: não pode restaurar dados para ela.'],
            'turma arquivada' => ['archived', 'Turma arquivada: reative-a antes de restaurar dados para ela.'],
        ];
    }

    #[Test]
    #[DataProvider('rolesThatCannotWrite')]
    public function nothing_is_written_into_an_existing_class_the_actor_may_not_write(string $role, string $reason): void
    {
        // A file whose class, student and enrolment are those of a colleague's class in an institution.
        $teacher = $this->scenarioTeacher();
        $this->buildCompleteScenario($teacher);
        $json = $this->backupJson($this->exportZip($teacher, $teacher->personalOrganization()));

        $head = User::factory()->withoutOrganization()->create();
        $institution = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $institution->members()->attach($head, ['joined_at' => now()]);
        $colleague = User::factory()->create();
        $actor = User::factory()->create();
        $institution->members()->attach([$colleague->id => ['joined_at' => now()], $actor->id => ['joined_at' => now()]]);
        $this->subscribeOrganizationTo($institution, 'pro');

        [$class, $enrollment] = $this->inOrganization($institution, function () use ($institution, $colleague, $actor, $role): array {
            $class = SchoolClass::factory()->recycle($institution)->create([
                'academic_year_id' => AcademicYear::factory()->recycle($institution)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31'])->id,
                'subject_id' => Subject::factory()->recycle($institution)->create(['name' => 'Matemática'])->id,
                'label' => '7.º A',
            ]);
            $class->teachers()->attach($colleague, ['role' => 'owner']);

            if ($role === 'observer') {
                $class->teachers()->attach($actor, ['role' => 'observer']);
            }

            if ($role === 'archived') {
                $class->teachers()->attach($actor, ['role' => 'owner']);
                $class->forceFill(['archived_at' => now()])->save();
            }

            $enrollment = app(StudentEnrollmentService::class)->enrollNew($class, ['name' => 'Aluna da colega']);

            return [$class, $enrollment->load('student')];
        });

        $ana = collect($json['enrollments'])->firstWhere('ulid', $json['enrollment_characterisations'][0]['enrollment_ulid']);
        $raw = strtr((string) json_encode($json, JSON_UNESCAPED_UNICODE), [
            (string) $json['classes'][0]['ulid'] => (string) $class->ulid,
            (string) $ana['ulid'] => (string) $enrollment->ulid,
            (string) $ana['student_ulid'] => (string) $enrollment->student->ulid,
        ]);
        $crafted = json_decode($raw, true);
        $this->assertIsArray($crafted);

        $import = $this->uploadBackup($this->jsonUpload($crafted), $institution, $actor);
        $plan = $this->inOrganization($institution, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $institution, $actor, []));

        foreach (['enrollment_characterisations', 'class_characterisations', 'domain_appreciation_decisions', 'subject_participations', 'external_subject_results'] as $collection) {
            $this->assertSame(['invalid'], collect($plan['rows'][$collection])->pluck('classification')->unique()->values()->all(), $collection);
        }

        // The enrolment exists here by its ulid: it is refused for the role in its real class, not as missing.
        $this->assertSame($reason, collect($plan['rows']['enrollment_characterisations'])->firstWhere('ulid', $json['enrollment_characterisations'][0]['ulid'])['reason']);

        $this->confirmRestore($import, $institution, $actor);
        $this->inOrganization($institution, function () use ($class, $enrollment): void {
            $this->assertSame(0, EnrollmentCharacterisation::query()->where('enrollment_id', $enrollment->id)->count());
            $this->assertSame(0, DB::table('class_characterisations')->where('class_id', $class->id)->count());
        });
    }

    #[Test]
    public function only_the_head_of_the_destination_restores_the_marks_of_different_students(): void
    {
        $teacher = $this->scenarioTeacher();
        $this->buildCompleteScenario($teacher);
        $json = $this->backupJson($this->exportZip($teacher, $teacher->personalOrganization()));

        $head = User::factory()->withoutOrganization()->create();
        $institution = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $institution->members()->attach([$head->id => ['joined_at' => now()], $teacher->id => ['joined_at' => now()]]);
        $this->subscribeOrganizationTo($institution, 'pro');

        $import = $this->uploadBackup($this->jsonUpload($json), $institution, $teacher);
        $plan = $this->inOrganization($institution, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $institution, $teacher, []));

        $this->assertSame(['invalid'], collect($plan['rows']['student_distinctions'])->pluck('classification')->unique()->values()->all());
        $this->assertSame(['invalid'], collect($plan['rows']['academic_calendar_exceptions'])->pluck('classification')->unique()->values()->all(), 'O calendário escolar é do responsável.');
    }

    #[Test]
    public function an_event_whose_end_comes_without_a_start_or_before_it_is_refused_alone(): void
    {
        $teacher = $this->scenarioTeacher();
        $this->buildCompleteScenario($teacher);
        $json = $this->backupJson($this->exportZip($teacher, $teacher->personalOrganization()));
        $good = $json['calendar_events'][0];
        $json['calendar_events'] = [
            ['ulid' => (string) Str::ulid(), 'starts_at' => null, 'ends_at' => '10:00'] + $good,
            ['ulid' => (string) Str::ulid(), 'starts_at' => '11:00', 'ends_at' => '10:00'] + $good,
            ['ulid' => (string) Str::ulid(), 'type' => ['field_trip']] + $good,
            $good,
        ];

        $destination = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Conta nova']);
        $import = $this->uploadBackup($this->jsonUpload($json), $destination, $teacher);
        $this->assertSame([$good['ulid']], array_column($import->canonical_snapshot['calendar_events'] ?? [], 'ulid'));
        $this->confirmRestore($import, $destination, $teacher);
        $this->assertSame(1, $this->inOrganization($destination, fn (): int => CalendarEvent::query()->count()));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function damagedFiles(): array
    {
        return [
            'ZIP cortado a meio' => ['truncated_zip', 'O backup está danificado.'],
            'ZIP com bytes trocados' => ['flipped_zip', 'O backup está danificado.'],
            'JSON cortado a meio' => ['truncated_json', 'O backup está danificado.'],
            'versão futura' => ['newer_schema', 'Este backup foi criado por uma versão do Lapispro que ainda não é suportada para restauro.'],
            'sem a versão do esquema' => ['without_schema', 'O backup está danificado — falta um campo obrigatório (schema_version).'],
            'entrada acima do limite' => ['oversized_entry', 'Este backup é demasiado grande para importação direta nesta versão.'],
        ];
    }

    #[Test]
    #[DataProvider('damagedFiles')]
    public function a_damaged_or_altered_file_is_refused_with_a_clear_message_and_nothing_is_stored(string $damage, string $message): void
    {
        $teacher = $this->scenarioTeacher();
        $source = $teacher->personalOrganization();
        $this->buildCompleteScenario($teacher);
        $zip = $this->exportZip($teacher, $source);
        $bytes = (string) file_get_contents($zip->getPathname());
        $json = $this->backupJson($zip);

        $file = match ($damage) {
            'truncated_zip' => $this->rawUpload(substr($bytes, 0, intdiv(strlen($bytes), 2)), 'backup.zip', 'application/zip'),
            'flipped_zip' => $this->rawUpload($this->flipBackupEntry($zip), 'backup.zip', 'application/zip'),
            'truncated_json' => $this->rawUpload(substr((string) json_encode($json), 0, 2000), 'backup.json', 'application/json'),
            'newer_schema' => $this->jsonUpload(['schema_version' => BackupSchemaCompatibility::CURRENT + 1] + $json),
            'without_schema' => $this->jsonUpload(array_diff_key($json, ['schema_version' => true])),
            'oversized_entry' => $this->zipWith(['backup-lapis.json' => (string) json_encode($json), 'extra.txt' => str_repeat('a', ReadBackupUpload::MAX_ENTRY_UNCOMPRESSED_BYTES + 1)]),
            default => throw new \LogicException($damage),
        };

        $destination = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Conta nova']);
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => $file])
            ->assertSessionHasErrors(['file' => $message]);

        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->count());
        $this->assertSame(0, $this->inOrganization($destination, fn (): int => SchoolClass::query()->count()));
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function jsonUpload(array $json): UploadedFile
    {
        return $this->rawUpload((string) json_encode($json, JSON_UNESCAPED_UNICODE), 'backup.json', 'application/json');
    }

    private function rawUpload(string $bytes, string $name, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'lapis-backup-');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function zipWith(array $entries): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'lapis-zip-').'.zip';
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $name => $contents) {
            $archive->addFromString($name, $contents);
        }

        $archive->close();

        return new UploadedFile($path, 'backup.zip', 'application/zip', null, true);
    }

    /**
     * The export with the compressed bytes of backup-lapis.json changed in the middle: the archive opens, but the
     * entry no longer matches its checksum.
     */
    private function flipBackupEntry(UploadedFile $zip): string
    {
        $bytes = (string) file_get_contents($zip->getPathname());
        $archive = new ZipArchive;
        $archive->open($zip->getPathname());
        $stat = $archive->statName('backup-lapis.json');
        $archive->close();
        $this->assertIsArray($stat);

        // The local header of the entry ends with its name and the extra field: the data starts right after.
        $nameAt = strpos($bytes, 'backup-lapis.json');
        $this->assertNotFalse($nameAt);
        $extraLength = (int) (unpack('v', substr($bytes, $nameAt - 2, 2)) ?: [1 => 0])[1];
        $dataAt = $nameAt + strlen('backup-lapis.json') + $extraLength;
        $middle = $dataAt + intdiv((int) $stat['comp_size'], 2);

        for ($offset = 0; $offset < 64; $offset++) {
            $bytes[$middle + $offset] = chr(ord($bytes[$middle + $offset]) ^ 0xFF);
        }

        return $bytes;
    }
}

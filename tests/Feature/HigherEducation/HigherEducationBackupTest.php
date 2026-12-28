<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridItem;
use App\Models\HigherEducationGridStudent;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\HigherEducation\HigherEducationUnitView;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;
use ZipArchive;

/**
 * Schema v55 — the higher education data in the backup of the organization, through a REAL export
 * and a REAL restore (GenerateDataExport, ValidateBackupPayload, BuildHigherEducationPlan and
 * WriteHigherEducation exactly as production runs them). The organizations never have the
 * `higher_education` capability here: it closes the area, not the data. Only fictitious data.
 */
class HigherEducationBackupTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    private const TABLES = [
        'higher_education_regimes', 'higher_education_components', 'higher_education_component_scores',
        'higher_education_improvements', 'higher_education_exam_attempts',
    ];

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->freezeToday('2027-01-10');
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictício Superior');
    }

    /**
     * A higher education year with a unit: a regime of two tests (50 % + 50 %), four students, scores
     * (a miss, an alternative with portfolio points, decimals 9.49 / 9.50), improvements (0, 0.30 and 0)
     * and several exam attempts (several of them approved) — plus a school class in a school year.
     *
     * @return array{class: SchoolClass, other: SchoolClass}
     */
    private function scenario(User $teacher, Organization $organization, string $suffix = ''): array
    {
        $year = $this->inTenant($organization, fn (): AcademicYear => AcademicYear::factory()->recycle($organization)->create([
            'label' => "2026/2027 Superior{$suffix}", 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31',
            'education_level' => EducationLevel::Higher, 'institution_name' => "Instituição Fictícia{$suffix}",
        ]));
        $class = $this->higherUnit($teacher, $organization, $year, "Unidade Fictícia{$suffix}", ['A', 'B', 'C', 'D']);
        $other = $this->higherUnit($teacher, $organization, $year, "Outra Unidade Fictícia{$suffix}", ['X']);

        $this->inTenant($organization, function () use ($class, $teacher): void {
            $regime = HigherEducationRegime::create([
                'class_id' => $class->id, 'global_minimum' => '9.50', 'improvement_max' => '1.50', 'exam_minimum' => '9.50',
                'exam_max_score' => '20.00', 'portfolio_cap' => '5.00', 'criteria' => ['Critério fictício A', 'Critério fictício B'],
            ]);
            $first = $regime->components()->create(['label' => 'PE1', 'position' => 1, 'weight' => '50.00', 'minimum_value' => '8.00', 'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => true]);
            $second = $regime->components()->create(['label' => 'PE2', 'position' => 2, 'weight' => '50.00', 'minimum_value' => null, 'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => false]);
            [$a, $b, $c, $d] = Enrollment::query()->where('class_id', $class->id)->orderBy('id')->get()->all();
            $record = fn (HigherEducationComponent $component, Enrollment $enrollment, ?string $score, string $status, ?string $points = null) => HigherEducationComponentScore::create([
                'component_id' => $component->id, 'enrollment_id' => $enrollment->id, 'score' => $score, 'status' => $status,
                'portfolio_points' => $points, 'recorded_by' => $teacher->id,
            ]);
            $record($first, $a, '9.49', 'recorded');
            $record($second, $a, '9.50', 'recorded');
            $record($first, $b, null, 'absent');
            $record($second, $b, '12.00', 'recorded');
            $record($first, $c, '15.50', 'alternative', '1.50');
            $record($second, $c, '10.00', 'recorded');
            $record($first, $d, '11.00', 'recorded');
            $record($second, $d, '7.99', 'recorded');
            HigherEducationImprovement::create(['class_id' => $class->id, 'enrollment_id' => $a->id, 'value' => '0.00', 'justification' => 'Justificação fictícia de zero.', 'recorded_by' => $teacher->id]);
            HigherEducationImprovement::create(['class_id' => $class->id, 'enrollment_id' => $c->id, 'value' => '0.30', 'justification' => 'Justificação fictícia.', 'recorded_by' => $teacher->id]);
            // D: 9.495 with no improvement would stay open; registering 0 sends D to the exam, where
            // two approved attempts with different grades leave the outcome to the teacher.
            HigherEducationImprovement::create(['class_id' => $class->id, 'enrollment_id' => $d->id, 'value' => '0.00', 'justification' => 'Justificação fictícia de zero para D.', 'recorded_by' => $teacher->id]);

            $attempt = function (Enrollment $enrollment, string $season, ?string $takenOn, ?string $score, string $status) use ($class, $teacher): void {
                $this->travel(1)->minutes();
                HigherEducationExamAttempt::create([
                    'class_id' => $class->id, 'enrollment_id' => $enrollment->id, 'season' => $season, 'taken_on' => $takenOn,
                    'score' => $score, 'status' => $status, 'recorded_by' => $teacher->id,
                ]);
            };
            $attempt($b, 'normal', '2027-01-20', null, 'absent');
            $attempt($b, 'appeal', '2027-02-05', '12.00', 'recorded');
            $attempt($d, 'normal', '2027-01-20', '11.00', 'recorded');
            $attempt($d, 'appeal', '2027-02-05', '14.00', 'recorded');
            $attempt($a, 'special', null, '10.00', 'recorded');
        });

        // The other unit has a regime of its own, so a score may be aimed at the wrong class.
        $this->inTenant($organization, function () use ($other, $teacher): void {
            $regime = HigherEducationRegime::create(['class_id' => $other->id, 'criteria' => []]);
            $component = $regime->components()->create(['label' => 'T1', 'position' => 1, 'weight' => '100.00', 'minimum_value' => null, 'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => false]);
            $enrollment = Enrollment::query()->where('class_id', $other->id)->firstOrFail();
            HigherEducationComponentScore::create(['component_id' => $component->id, 'enrollment_id' => $enrollment->id, 'score' => '13.00', 'status' => 'recorded', 'recorded_by' => $teacher->id]);
        });

        // A school class in a school year: it must stay a school year.
        $this->makeClass($organization, "Turma Escolar Fictícia{$suffix}", [$teacher->id => 'owner']);

        return ['class' => $class, 'other' => $other];
    }

    /**
     * @param  list<string>  $students
     */
    private function higherUnit(User $teacher, Organization $organization, AcademicYear $year, string $label, array $students): SchoolClass
    {
        $class = $this->inTenant($organization, function () use ($organization, $teacher, $year, $label): SchoolClass {
            $subject = Subject::factory()->recycle($organization)->create(['name' => $label]);
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => $label,
            ]);
            $class->teachers()->attach($teacher->id, ['role' => 'owner']);

            return $class;
        });

        foreach ($students as $index => $name) {
            $this->enrolled($organization, $class, "Estudante Fictício {$label} {$name}", number: $index + 1);
        }

        return $class;
    }

    private function backupUpload(User $teacher, Organization $organization): UploadedFile
    {
        $this->actAs($teacher, $organization)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        /** @var array<string, mixed> $json */
        return $json;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>|null  $mutate
     */
    private function upload(UploadedFile $file, User $destinationActor, Organization $destination, ?callable $mutate = null): DataImport
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-higher-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $this->backupJson($file);
        $zip->addFromString('backup-lapis.json', (string) json_encode($mutate === null ? $json : $mutate($json)));
        $zip->close();

        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }

        $this->actAs($destinationActor, $destination)->post('/data-imports', ['file' => new UploadedFile($copy, 'backup.zip', 'application/zip', null, true)])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->where('requested_by', $destinationActor->id)->latest('id')->firstOrFail();
    }

    /**
     * @return array{rows: array<string, array<int, array<string, mixed>>>, counts: array<string, array<string, int>>, can_confirm: bool}
     */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    private function confirm(DataImport $import, User $actor, Organization $organization): void
    {
        $this->actAs($actor, $organization)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array{User, Organization} */
    private function destination(string $name): array
    {
        $actor = User::factory()->create(['name' => $name]);

        return [$actor, $actor->personalOrganization()];
    }

    /**
     * Everything the module stores for a unit, by position and enrolment order — never by id —
     * plus what the calculator and the unit page show for it.
     *
     * @return array<string, mixed>
     */
    private function snapshot(Organization $organization, string $classLabel): array
    {
        return $this->inTenant($organization, function () use ($classLabel): array {
            $class = SchoolClass::query()->where('label', $classLabel)->with('academicYear')->firstOrFail();
            $regime = HigherEducationRegime::query()->where('class_id', $class->id)->with('components')->firstOrFail();
            $enrollments = Enrollment::query()->where('class_id', $class->id)->orderBy('id')->get();
            $decimals = fn (HigherEducationRegime $model): array => [$model->global_minimum, $model->improvement_max, $model->exam_minimum, $model->exam_max_score, $model->portfolio_cap];
            $strip = function (mixed $value) use (&$strip): mixed {
                if (! is_array($value)) {
                    return $value;
                }
                unset($value['ulid'], $value['enrollment'], $value['number']);

                return array_map($strip, $value);
            };
            $results = $strip(app(HigherEducationUnitView::class)->propsFor($class)['results']);
            usort($results, fn (array $left, array $right): int => strcmp((string) json_encode($left), (string) json_encode($right)));

            return [
                'year' => [$class->academicYear->education_level->value, $class->academicYear->institution_name, $class->academicYear->label],
                'regime' => [...$decimals($regime), $regime->criteria],
                'components' => $regime->components->map(fn (HigherEducationComponent $component): array => [$component->label, $component->position, $component->weight, $component->minimum_value, $component->minimum_base, $component->max_score, $component->allows_portfolio])->all(),
                'students' => $enrollments->map(fn (Enrollment $enrollment): array => [
                    'scores' => HigherEducationComponentScore::query()->where('enrollment_id', $enrollment->id)->orderBy('component_id')->get()
                        ->map(fn (HigherEducationComponentScore $score): array => [$score->component->position, $score->score, $score->status, $score->portfolio_points])->all(),
                    'improvement' => HigherEducationImprovement::query()->where('enrollment_id', $enrollment->id)->get()->map(fn (HigherEducationImprovement $improvement): array => [$improvement->value, $improvement->justification])->first(),
                    'attempts' => HigherEducationExamAttempt::query()->where('enrollment_id', $enrollment->id)->orderBy('id')->get()
                        ->map(fn (HigherEducationExamAttempt $attempt): array => [$attempt->season, $attempt->taken_on?->toDateString(), $attempt->score, $attempt->status, $attempt->created_at?->toDateTimeString()])->all(),
                ])->all(),
                'results' => $results,
            ];
        });
    }

    /** @return array<string, string> a digest of every row of the module in the organization, by table */
    private function digest(Organization $organization): array
    {
        $digest = [];

        foreach (self::TABLES as $table) {
            $digest[$table] = md5((string) DB::table($table)->where('organization_id', $organization->id)->orderBy('id')->get()->toJson());
        }

        $digest['academic_years'] = md5((string) DB::table('academic_years')->where('organization_id', $organization->id)->orderBy('id')->get()->toJson());

        return $digest;
    }

    #[Test]
    public function a_grid_restores_with_its_criterion_and_the_comment_about_a_student(): void
    {
        ['class' => $class] = $this->scenario($this->teacher, $this->organization);
        $this->inTenant($this->organization, function () use ($class): void {
            $component = HigherEducationComponent::query()->whereHas('regime', fn ($query) => $query->where('class_id', $class->id))->orderBy('position')->firstOrFail();
            $grid = HigherEducationGrid::create(['class_id' => $class->id, 'component_id' => $component->id]);
            $item = HigherEducationGridItem::create(['grid_id' => $grid->id, 'position' => 1, 'label' => 'Q1', 'max_points' => '10.00', 'criterion_note' => 'Critério fictício.']);
            $enrollment = Enrollment::query()->where('class_id', $class->id)->orderBy('id')->firstOrFail();
            HigherEducationGridStudent::create(['grid_id' => $grid->id, 'enrollment_id' => $enrollment->id, 'status' => 'pending', 'version' => 0, 'comment' => 'Comentário fictício.', 'comment_version' => 2]);
            HigherEducationGridCell::create(['grid_id' => $grid->id, 'item_id' => $item->id, 'enrollment_id' => $enrollment->id, 'state' => 'scored', 'points' => '7.50', 'version' => 1]);
        });

        $file = $this->backupUpload($this->teacher, $this->organization);
        [$actor, $destination] = $this->destination('Docente Fictício Destino');
        $this->confirm($this->upload($file, $actor, $destination), $actor, $destination);

        $this->inTenant($destination, function (): void {
            $this->assertSame('Critério fictício.', HigherEducationGridItem::query()->sole()->criterion_note);
            $student = HigherEducationGridStudent::query()->sole();
            $this->assertSame(['Comentário fictício.', 2], [$student->comment, $student->comment_version]);
        });
    }

    #[Test]
    public function the_backup_carries_the_module_without_the_capability_and_the_decimals_as_exact_text(): void
    {
        $this->scenario($this->teacher, $this->organization);
        $this->assertFalse(app(Entitlements::class)->allowsFor($this->organization, 'higher_education'));

        $file = $this->backupUpload($this->teacher, $this->organization);
        $backup = $this->backupJson($file);

        $this->assertSame(60, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(60, $backup['schema_version']);
        foreach (self::TABLES as $table) {
            $this->assertContains($table, $backup['capabilities']);
        }
        $this->assertCount(2, $backup['higher_education_regimes']);
        $this->assertCount(3, $backup['higher_education_components']);
        $this->assertCount(9, $backup['higher_education_component_scores']);
        $this->assertCount(3, $backup['higher_education_improvements']);
        $this->assertCount(5, $backup['higher_education_exam_attempts']);

        $scores = collect($backup['higher_education_component_scores']);
        $this->assertSame('9.49', $scores->first()['score']);
        $this->assertSame('9.50', $scores->get(1)['score']);
        $this->assertSame('1.50', $scores->firstWhere('status', 'alternative')['portfolio_points']);
        $this->assertSame('0.00', $backup['higher_education_improvements'][0]['value']);
        $this->assertSame('0.30', $backup['higher_education_improvements'][1]['value']);
        $regime = collect($backup['higher_education_regimes'])->firstWhere('portfolio_cap', '5.00');
        $this->assertSame(['9.50', '1.50', '9.50', '20.00'], [$regime['global_minimum'], $regime['improvement_max'], $regime['exam_minimum'], $regime['exam_max_score']]);

        $years = collect($backup['academic_years']);
        $this->assertSame('higher', $years->firstWhere('label', '2026/2027 Superior')['education_level']);
        $this->assertSame('Instituição Fictícia', $years->firstWhere('label', '2026/2027 Superior')['institution_name']);
        $this->assertSame('school', $years->firstWhere('label', '2026/2027')['education_level']);
        $this->assertNull($years->firstWhere('label', '2026/2027')['institution_name']);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $raw = (string) $zip->getFromName('backup-lapis.json');
        $zip->close();
        $this->assertStringContainsString('"score": "9.49"', $raw);
        $this->assertStringContainsString('"weight": "50.00"', $raw);
    }

    #[Test]
    public function a_full_round_trip_restores_the_year_as_higher_and_every_value_and_result_identical(): void
    {
        ['class' => $class] = $this->scenario($this->teacher, $this->organization);
        $before = $this->snapshot($this->organization, $class->label);
        $this->assertNotSame([], $before['results']);

        $file = $this->backupUpload($this->teacher, $this->organization);
        [$actor, $destination] = $this->destination('Docente Fictício Destino');
        $import = $this->upload($file, $actor, $destination);
        $this->confirm($import, $actor, $destination);

        $after = $this->snapshot($destination, $class->label);
        $this->assertSame($before, $after);
        $this->assertSame(['higher', 'Instituição Fictícia'], array_slice($after['year'], 0, 2));
        // 4 students, 8 scores + 1 of the other unit; the miss, the alternative and the decimals came back.
        $this->assertSame(9, $this->inTenant($destination, fn (): int => HigherEducationComponentScore::query()->count()));
        $this->assertSame(5, $this->inTenant($destination, fn (): int => HigherEducationExamAttempt::query()->count()));
        $this->assertSame(['9.49', '9.50'], collect($after['students'][0]['scores'])->pluck(1)->all());
        $this->assertSame(['absent', 'recorded'], collect($after['students'][1]['scores'])->pluck(2)->all());
        $this->assertSame(['alternative', 'recorded'], collect($after['students'][2]['scores'])->pluck(2)->all());
        $this->assertSame('1.50', $after['students'][2]['scores'][0][3]);
        $this->assertSame(['0.00', 'Justificação fictícia de zero.'], $after['students'][0]['improvement']);
        $this->assertSame(['0.30', 'Justificação fictícia.'], $after['students'][2]['improvement']);
        $this->assertCount(2, $after['students'][1]['attempts']);
        $this->assertSame(['normal', 'absent'], [$after['students'][1]['attempts'][0][0], $after['students'][1]['attempts'][0][3]]);

        // The calculated outcome, not only the stored values: the scenario reaches the teacher's
        // decision (two approved attempts with different grades) and approvals by exam, among them
        // one after a missed normal season — identical after the restore.
        $examStates = collect($after['results'])->pluck('exam_state')->all();
        $this->assertContains('teacher_decision', $examStates);
        $this->assertContains('approved', $examStates);
        $this->assertSame(collect($before['results'])->pluck('exam_state')->all(), $examStates);
        $this->assertSame(collect($before['results'])->pluck('simulated_final')->all(), collect($after['results'])->pluck('simulated_final')->all());

        // The file's recorder is a person of ANOTHER account: nothing is attributed to the one that restores.
        $this->assertSame(0, $this->inTenant($destination, fn (): int => HigherEducationComponentScore::query()->whereNotNull('recorded_by')->count()));

        // The school class stays a school year, with no institution.
        $schoolYear = $this->inTenant($destination, fn (): AcademicYear => AcademicYear::query()->where('label', '2026/2027')->firstOrFail());
        $this->assertSame([EducationLevel::School, null], [$schoolYear->education_level, $schoolYear->institution_name]);
        $this->assertSame(1, $this->inTenant($destination, fn (): int => AcademicYear::query()->where('education_level', EducationLevel::Higher)->count()));

        // Restoring the same file again adds nothing and rewrites nothing.
        $again = $this->upload($file, $actor, $destination);
        $plan = $this->planFor($again, $actor, $destination);
        $this->assertFalse($plan['can_confirm']);
        $this->assertSame(0, $plan['counts']['higher_education_component_scores']['new']);
        $this->assertSame(9, $plan['counts']['higher_education_component_scores']['existing']);
        $this->assertSame($before, $this->snapshot($destination, $class->label));
    }

    #[Test]
    public function a_backup_without_the_new_fields_restores_the_year_as_school_and_brings_no_module_data(): void
    {
        ['class' => $class] = $this->scenario($this->teacher, $this->organization);
        $file = $this->backupUpload($this->teacher, $this->organization);

        [$actor, $destination] = $this->destination('Docente Fictício Antigo');
        $import = $this->upload($file, $actor, $destination, function (array $json): array {
            return $this->downgradeBackup($json, 54);
        });
        $this->assertSame(54, $import->source_schema_version);
        $this->confirm($import, $actor, $destination);

        $years = $this->inTenant($destination, fn () => AcademicYear::query()->orderBy('id')->get());
        $this->assertCount(2, $years);
        foreach ($years as $year) {
            $this->assertSame([EducationLevel::School, null], [$year->education_level, $year->institution_name]);
        }
        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->where('organization_id', $destination->id)->count());
        }
        $this->assertSame(1, $this->inTenant($destination, fn (): int => SchoolClass::query()->where('label', $class->label)->count()));
    }

    #[Test]
    public function an_adulterated_backup_has_its_incoherent_rows_refused_with_a_clear_message(): void
    {
        $this->scenario($this->teacher, $this->organization);
        $file = $this->backupUpload($this->teacher, $this->organization);
        $otherEnrollment = collect($this->backupJson($file)['enrollments'])->first(fn (array $row): bool => str_contains(
            (string) collect($this->backupJson($file)['classes'])->firstWhere('ulid', $row['class_ulid'])['label'], 'Outra',
        ));

        $cases = [
            'a score that points at an enrolment of another class' => [
                'higher_education_component_scores',
                function (array $json) use ($otherEnrollment): array {
                    $json['higher_education_component_scores'][0]['enrollment_ulid'] = $otherEnrollment['ulid'];

                    return $json;
                },
            ],
            'a season that does not exist' => [
                'higher_education_exam_attempts',
                function (array $json): array {
                    $json['higher_education_exam_attempts'][0]['season'] = 'extraordinary';

                    return $json;
                },
            ],
            'a weight that is not a number' => [
                'higher_education_components',
                function (array $json): array {
                    // Maiúsculas com «O» e «I»: não pode aparecer num ULID (minúsculas, sem i/l/o/u).
                    $json['higher_education_components'][0]['weight'] = 'PESO-INVALIDO';

                    return $json;
                },
            ],
            'a score above the maximum of the test' => [
                'higher_education_component_scores',
                function (array $json): array {
                    $json['higher_education_component_scores'][0]['score'] = '20.01';

                    return $json;
                },
            ],
            'a score as a float' => [
                'higher_education_component_scores',
                function (array $json): array {
                    $json['higher_education_component_scores'][0]['score'] = 9.495;

                    return $json;
                },
            ],
            'an improvement above the maximum of the regime' => [
                'higher_education_improvements',
                function (array $json): array {
                    $json['higher_education_improvements'][0]['value'] = '1.51';

                    return $json;
                },
            ],
            'an improvement without justification' => [
                'higher_education_improvements',
                function (array $json): array {
                    $json['higher_education_improvements'][1]['justification'] = '  ';

                    return $json;
                },
            ],
            'a miss with a score' => [
                'higher_education_component_scores',
                function (array $json): array {
                    $miss = array_search('absent', array_column($json['higher_education_component_scores'], 'status'), true);
                    $json['higher_education_component_scores'][$miss]['score'] = '5.00';

                    return $json;
                },
            ],
            'portfolio points in a test that does not admit them' => [
                'higher_education_component_scores',
                function (array $json): array {
                    $json['higher_education_component_scores'][1]['portfolio_points'] = '1.00';

                    return $json;
                },
            ],
            'weights that do not add up to 100 %' => [
                'higher_education_regimes',
                function (array $json): array {
                    $json['higher_education_components'][0]['weight'] = '60.00';

                    return $json;
                },
            ],
            'an attempt of an enrolment of another class' => [
                'higher_education_exam_attempts',
                function (array $json) use ($otherEnrollment): array {
                    $json['higher_education_exam_attempts'][0]['enrollment_ulid'] = $otherEnrollment['ulid'];

                    return $json;
                },
            ],
        ];

        foreach ($cases as $name => [$domain, $mutate]) {
            [$actor, $destination] = $this->destination('Docente Fictício '.md5($name));
            $import = $this->upload($file, $actor, $destination, $mutate);
            $issues = collect($import->canonical_snapshot['validation_issues'] ?? []);

            $this->assertContains($domain, $issues->pluck('domain')->all(), "Refused: {$name}.");
            $this->assertNotEmpty($issues->firstWhere('domain', $domain)['reason'], $name);
            // The sentence is fixed: it never repeats a value of the file.
            $this->assertStringNotContainsString('PESO-INVALIDO', (string) json_encode($issues->all()), $name);
        }

        // A refused row falls on its own: the rest of the file still restores.
        [$actor, $destination] = $this->destination('Docente Fictício Parcial');
        $import = $this->upload($file, $actor, $destination, function (array $json) use ($otherEnrollment): array {
            $json['higher_education_component_scores'][0]['enrollment_ulid'] = $otherEnrollment['ulid'];

            return $json;
        });
        $this->confirm($import, $actor, $destination);
        $this->assertSame(8, $this->inTenant($destination, fn (): int => HigherEducationComponentScore::query()->count()));
        $this->assertSame(5, $this->inTenant($destination, fn (): int => HigherEducationExamAttempt::query()->count()));
    }

    #[Test]
    public function the_restore_never_touches_another_organization_nor_the_source(): void
    {
        $this->scenario($this->teacher, $this->organization);
        [$bystander, $bystanderOrganization] = $this->destination('Docente Fictício Vizinho');
        $this->scenario($bystander, $bystanderOrganization, ' Vizinha');
        $bystanderBefore = $this->digest($bystanderOrganization);
        $sourceBefore = $this->digest($this->organization);

        $file = $this->backupUpload($this->teacher, $this->organization);
        [$actor, $destination] = $this->destination('Docente Fictício Destino');
        $this->confirm($this->upload($file, $actor, $destination), $actor, $destination);

        $this->assertSame($bystanderBefore, $this->digest($bystanderOrganization));
        $this->assertSame($sourceBefore, $this->digest($this->organization));
        $this->assertSame(0, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->whereNotIn('class_id', SchoolClass::withoutGlobalScopes()->where('organization_id', $destination->id)->pluck('id'))->count());
        $this->assertSame(2, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->count());
        // A neighbour's unit never travels in this teacher's file.
        $this->assertSame(0, $this->inTenant($destination, fn (): int => SchoolClass::query()->where('label', 'like', '%Vizinha')->count()));
    }

    #[Test]
    public function a_unit_the_account_already_has_with_other_grades_is_a_conflict_and_is_never_overwritten(): void
    {
        ['class' => $class] = $this->scenario($this->teacher, $this->organization);
        $file = $this->backupUpload($this->teacher, $this->organization);
        $before = $this->snapshot($this->organization, $class->label);

        // Restoring into the very account that exported: everything exists. One grade is then changed.
        $this->inTenant($this->organization, fn (): int => HigherEducationComponentScore::query()->where('score', '9.49')->update(['score' => '9.00']));
        $import = $this->upload($file, $this->teacher, $this->organization);

        $counts = $this->planFor($import, $this->teacher, $this->organization)['counts'];
        $this->assertSame(1, $counts['higher_education_component_scores']['conflict']);
        $this->assertSame(0, $counts['higher_education_component_scores']['new']);
        $this->assertSame(0, $counts['higher_education_exam_attempts']['new']);

        $this->inTenant($this->organization, fn (): int => HigherEducationComponentScore::query()->where('score', '9.00')->update(['score' => '9.49']));
        $this->assertSame($before, $this->snapshot($this->organization, $class->label));
    }
}

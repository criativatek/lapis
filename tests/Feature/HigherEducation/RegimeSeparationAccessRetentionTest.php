<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Accompaniment\AccompaniedMeasures;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\Retention\AcademicYearRetentionClassifier;
use App\Support\Retention\DeletionEligibility;
use App\Support\Retention\RetentionByRegime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * E4 da separação entre regimes: (b2) o acesso à ficha escolar do aluno só conta turmas da escola e
 * (b1) a janela de conservação conta-se dentro de cada regime. Dados fictícios.
 */
class RegimeSeparationAccessRetentionTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    /** @return array{Organization, User, User, SchoolClass, SchoolClass, Student} organização, docente da escola, docente da UC, turma, UC, aluno nas duas */
    private function sharedStudent(string $suffix = 'A'): array
    {
        $head = $this->plainUser("Responsável E4 {$suffix}");
        $schoolTeacher = $this->plainUser("Docente Escola E4 {$suffix}");
        $unitTeacher = $this->plainUser("Docente UC E4 {$suffix}");
        $organization = $this->institution($head, [$schoolTeacher, $unitTeacher]);

        $schoolClass = $this->makeClass($organization, "Turma E4 {$suffix}", [$schoolTeacher->id => 'owner']);
        $unit = $this->makeUnit($organization, "UC E4 {$suffix}", $unitTeacher);
        $student = $this->enrolled($organization, $schoolClass, "Estudante Fictício {$suffix}", number: 7);
        $this->enrollInUnit($organization, $unit, $student);

        return [$organization, $schoolTeacher, $unitTeacher, $schoolClass, $unit, $student];
    }

    private function makeUnit(Organization $organization, string $label, User $teacher): SchoolClass
    {
        return $this->inTenant($organization, function () use ($organization, $label, $teacher): SchoolClass {
            $year = AcademicYear::query()->forHigherEducation()->where('label', '2026/2027 · Instituto E4')->first()
                ?? AcademicYear::factory()->recycle($organization)->create([
                    'label' => '2026/2027 · Instituto E4', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher,
                ]);
            $unit = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => Subject::factory()->recycle($organization)->create()->id, 'label' => $label, 'grade_level' => null,
            ]);
            $unit->teachers()->attach($teacher->id, ['role' => 'owner']);

            return $unit;
        });
    }

    private function enrollInUnit(Organization $organization, SchoolClass $unit, Student $student): void
    {
        $this->inTenant($organization, fn () => Enrollment::factory()->recycle($organization)->create(['class_id' => $unit->id, 'student_id' => $student->id, 'status' => 'active']));
    }

    private function grantHigher(Organization $organization, User $operator): void
    {
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $operator, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($organization);
        $operator->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }

    /** @return array<string, bool> */
    private function schoolAccess(Organization $organization, User $user, Student $student): array
    {
        return $this->inTenant($organization, function () use ($user, $student): array {
            $access = app(StudentAccess::class);

            return [
                'teaches' => $access->teaches($user, $student),
                'maySupport' => $access->maySupport($user, $student),
                'profile' => $access->keepsPedagogicalProfile($user, $student),
                'notebook' => $access->writesStudentNotebook($user, $student),
                'history' => $access->mayReadAccompanimentHistory($user, $student),
                'historyBulk' => isset($access->readsAccompanimentHistoryOf($user, [$student->id])[$student->id]),
                'todayClasses' => $access->classesTaughtTodayAsWriter($user, $student)->isNotEmpty(),
                'photo' => Gate::forUser($user)->allows('viewPhoto', $student),
                'rename' => Gate::forUser($user)->allows('renameFromClass', $student),
                'requestContext' => app(CollaborationRequestAccess::class)->contextClasses($user, $student)->isNotEmpty(),
            ];
        });
    }

    #[Test]
    public function a_school_only_teacher_keeps_every_school_access_unchanged(): void
    {
        $head = $this->plainUser('Responsável E4 só escola');
        $teacher = $this->plainUser('Docente E4 só escola');
        $organization = $this->institution($head, [$teacher]);
        $class = $this->makeClass($organization, 'Turma E4 só escola', [$teacher->id => 'owner']);
        $student = $this->enrolled($organization, $class, 'Estudante Fictício só escola');
        $this->measureFor($organization, $class, $student, $teacher, ['title' => 'MEDIDA-ESCOLA-E4']);

        $access = $this->schoolAccess($organization, $teacher, $student);
        $this->assertSame(array_fill_keys(array_keys($access), true), $access);

        $measures = $this->inTenant($organization, fn () => app(AccompaniedMeasures::class)->forStudents([$student->id], $teacher)[$student->id] ?? []);
        $this->assertCount(1, $measures);
        $this->assertStringContainsString('Turma E4 só escola', json_encode($measures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        // E o pedido de colaboração pela turma da escola continua possível.
        $this->assertTrue($this->inTenant($organization, fn () => app(CollaborationRequestAccess::class)->mayRequestInClass($teacher, $class)));
    }

    #[Test]
    public function a_unit_teacher_does_not_gain_school_access_to_the_student_while_the_school_teacher_keeps_it(): void
    {
        [$organization, $schoolTeacher, $unitTeacher, , $unit, $student] = $this->sharedStudent();

        $this->assertSame(array_fill_keys(array_keys($this->schoolAccess($organization, $schoolTeacher, $student)), true), $this->schoolAccess($organization, $schoolTeacher, $student));
        $this->assertSame(array_fill_keys(array_keys($this->schoolAccess($organization, $unitTeacher, $student)), false), $this->schoolAccess($organization, $unitTeacher, $student));

        $this->assertFalse($this->inTenant($organization, fn () => app(CollaborationRequestAccess::class)->mayRequestInClass($unitTeacher, $unit)));

        // Medidas: uma medida registada na UC não entra na ficha escolar de quem a leciona.
        $this->measureFor($organization, $unit, $student, $unitTeacher, ['title' => 'MEDIDA-UC-E4']);
        $measures = $this->inTenant($organization, fn () => app(AccompaniedMeasures::class)->forStudents([$student->id], $unitTeacher)[$student->id] ?? []);
        $this->assertSame([], $measures);
    }

    #[Test]
    public function a_unit_only_teacher_keeps_the_higher_education_area_and_gets_no_school_file_access(): void
    {
        $unitTeacher = User::factory()->create(['name' => 'Docente UC E4 pessoal']);
        $organization = $unitTeacher->personalOrganization();
        $this->grantAccompaniment($organization);
        $this->grantHigher($organization, $unitTeacher);
        $unit = $this->makeUnit($organization, 'UC E4 pessoal', $unitTeacher);
        $student = $this->unenrolled($organization, 'Estudante Fictício só UC');
        $this->enrollInUnit($organization, $unit, $student);

        $this->assertSame(array_fill_keys(array_keys($this->schoolAccess($organization, $unitTeacher, $student)), false), $this->schoolAccess($organization, $unitTeacher, $student));

        $this->actAs($unitTeacher, $organization)->get('/superior')->assertOk();
        $this->actAs($unitTeacher, $organization)->get("/superior/unidades/{$unit->ulid}")->assertOk();
    }

    #[Test]
    public function revoking_the_higher_education_capability_deletes_nothing_and_leaves_school_access_untouched(): void
    {
        [$organization, $schoolTeacher, $unitTeacher, $schoolClass, $unit, $student] = $this->sharedStudent('Revogada');
        $this->grantHigher($organization, $unitTeacher);
        $before = $this->schoolAccess($organization, $schoolTeacher, $student);

        $this->overrideModule($organization, 'higher_education', false);
        app(Entitlements::class)->flush();

        $this->assertSame($before, $this->schoolAccess($organization, $schoolTeacher, $student));
        $this->assertSame(array_fill_keys(array_keys($before), false), $this->schoolAccess($organization, $unitTeacher, $student));
        $this->inTenant($organization, function () use ($unit, $schoolClass, $student): void {
            $this->assertSame(2, Enrollment::query()->where('student_id', $student->id)->count());
            $this->assertNotNull(SchoolClass::query()->find($unit->id));
            $this->assertNotNull(SchoolClass::query()->find($schoolClass->id));
        });
    }

    #[Test]
    public function two_organizations_stay_isolated_and_same_named_students_do_not_cross(): void
    {
        [$organizationOne, $schoolOne, $unitOne, , , $studentOne] = $this->sharedStudent('Um');
        [$organizationTwo, $schoolTwo, $unitTwo, , , $studentTwo] = $this->sharedStudent('Um'); // mesmos nomes e números

        $this->assertNotSame($studentOne->id, $studentTwo->id);
        $this->assertSame(array_fill_keys(array_keys($this->schoolAccess($organizationOne, $schoolOne, $studentOne)), true), $this->schoolAccess($organizationOne, $schoolOne, $studentOne));
        $this->assertSame(array_fill_keys(array_keys($this->schoolAccess($organizationTwo, $schoolTwo, $studentTwo)), true), $this->schoolAccess($organizationTwo, $schoolTwo, $studentTwo));

        // O docente da escola de uma organização não chega ao aluno da outra, nem o da UC.
        foreach ([[$organizationTwo, $schoolOne], [$organizationTwo, $unitOne], [$organizationOne, $schoolTwo], [$organizationOne, $unitTwo]] as [$organization, $user]) {
            $other = $organization->is($organizationOne) ? $studentOne : $studentTwo;
            $this->assertSame(array_fill_keys(array_keys($this->schoolAccess($organization, $user, $other)), false), $this->schoolAccess($organization, $user, $other));
        }
    }

    // ------------------------------------------------------------ b1: retenção

    /**
     * @param  list<array{string, string, AcademicYearStatus}>  $years  designação, início, estado
     */
    private function seedYears(Organization $organization, EducationLevel $level, array $years): void
    {
        $this->inTenant($organization, function () use ($organization, $level, $years): void {
            foreach ($years as [$label, $startsOn, $status]) {
                AcademicYear::factory()->recycle($organization)->create([
                    'label' => $label, 'starts_on' => $startsOn, 'ends_on' => CarbonImmutable::parse($startsOn)->addMonths(11)->toDateString(), 'status' => $status, 'education_level' => $level,
                ]);
            }
        });
    }

    /** @return array<string, bool> designação → dentro da janela */
    private function retention(Organization $organization): array
    {
        $entry = collect(app(DeletionEligibility::class)->academicYears())->first(fn (array $row): bool => $row['organization']->is($organization));

        return collect($entry['years'] ?? [])->mapWithKeys(fn (array $row): array => [$row['year']->label => $row['within_retention']])->all();
    }

    /** @return list<array{string, string, AcademicYearStatus}> */
    private function schoolYears(): array
    {
        return [
            ['2020/2021', '2020-09-01', AcademicYearStatus::Closed],
            ['2021/2022', '2021-09-01', AcademicYearStatus::Closed],
            ['2022/2023', '2022-09-01', AcademicYearStatus::Closed],
            ['2023/2024', '2023-09-01', AcademicYearStatus::Closed],
            ['2024/2025', '2024-09-01', AcademicYearStatus::Active],
        ];
    }

    #[Test]
    public function a_more_recent_higher_education_year_does_not_shift_the_school_window_and_vice_versa(): void
    {
        $organization = Organization::factory()->institutional()->create();
        $this->seedYears($organization, EducationLevel::School, $this->schoolYears());
        $schoolAlone = $this->retention($organization);

        $this->seedYears($organization, EducationLevel::Higher, [
            ['2025/2026 · Instituto', '2025-09-01', AcademicYearStatus::Active],
            ['2026/2027 · Instituto', '2026-09-01', AcademicYearStatus::Draft],
        ]);
        $both = $this->retention($organization);

        // Escola: o ano corrente continua a ser 2024/2025 (corrente + 3 anteriores); só 2020/2021 sai.
        $this->assertEquals([
            '2020/2021' => false, '2021/2022' => true, '2022/2023' => true, '2023/2024' => true, '2024/2025' => true,
        ], array_intersect_key($both, $schoolAlone));
        $this->assertEquals($schoolAlone, array_intersect_key($both, $schoolAlone));
        // Superior: classificado entre os seus, com o corrente em 2025/2026.
        $this->assertTrue($both['2025/2026 · Instituto']);
        $this->assertFalse($both['2026/2027 · Instituto']); // posterior ao corrente do superior: nunca «dentro»

        // Inverso: cinco anos do superior antigos, um ano da escola recente não desloca a janela do superior.
        $other = Organization::factory()->institutional()->create();
        $this->seedYears($other, EducationLevel::Higher, [
            ['2019/2020 · Instituto', '2019-09-01', AcademicYearStatus::Closed],
            ['2020/2021 · Instituto', '2020-09-01', AcademicYearStatus::Closed],
            ['2021/2022 · Instituto', '2021-09-01', AcademicYearStatus::Closed],
            ['2022/2023 · Instituto', '2022-09-01', AcademicYearStatus::Closed],
            ['2023/2024 · Instituto', '2023-09-01', AcademicYearStatus::Active],
        ]);
        $higherAlone = $this->retention($other);
        $this->seedYears($other, EducationLevel::School, [['2025/2026', '2025-09-01', AcademicYearStatus::Active]]);
        $mixed = $this->retention($other);

        $this->assertEquals($higherAlone, array_intersect_key($mixed, $higherAlone));
        $this->assertFalse($higherAlone['2019/2020 · Instituto']);
        $this->assertTrue($higherAlone['2020/2021 · Instituto']);
        $this->assertTrue($mixed['2025/2026']);
    }

    #[Test]
    public function a_school_only_organization_is_classified_exactly_as_before(): void
    {
        $organization = Organization::factory()->institutional()->create();
        $this->seedYears($organization, EducationLevel::School, $this->schoolYears());

        $expected = $this->inTenant($organization, function (): array {
            $years = AcademicYear::query()->get();
            $classifier = app(AcademicYearRetentionClassifier::class);

            return $classifier->classify($years, $classifier->currentYearFor($years))->mapWithKeys(fn (array $row): array => [$row['year']->label => $row['within_retention']])->all();
        });

        $this->assertEquals($expected, $this->retention($organization));
    }

    #[Test]
    public function retention_status_reports_the_regime_and_deletes_nothing(): void
    {
        $organization = Organization::factory()->institutional()->create();
        $this->seedYears($organization, EducationLevel::School, $this->schoolYears());
        $this->seedYears($organization, EducationLevel::Higher, [
            ['2018/2019 · Instituto', '2018-09-01', AcademicYearStatus::Closed],
            ['2019/2020 · Instituto', '2019-09-01', AcademicYearStatus::Closed],
            ['2020/2021 · Instituto', '2020-09-01', AcademicYearStatus::Closed],
            ['2021/2022 · Instituto', '2021-09-01', AcademicYearStatus::Closed],
            ['2022/2023 · Instituto', '2022-09-01', AcademicYearStatus::Closed],
            ['2023/2024 · Instituto', '2023-09-01', AcademicYearStatus::Active],
        ]);
        $count = AcademicYear::query()->withoutGlobalScope('organization')->count();

        Artisan::call('retention:status', ['--json' => true]);
        $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $years = array_column($decoded['academic_years'], null, 'year');

        $this->assertCount(11, $years);
        $this->assertSame('school', $years['2024/2025']['regime']);
        $this->assertSame('school', $years['2020/2021']['regime']);
        $this->assertFalse($years['2020/2021']['within_retention']);
        $this->assertSame('higher', $years['2023/2024 · Instituto']['regime']);
        $this->assertTrue($years['2023/2024 · Instituto']['within_retention']);
        $this->assertSame('higher', $years['2018/2019 · Instituto']['regime']);
        $this->assertFalse($years['2018/2019 · Instituto']['within_retention']);
        $this->assertTrue($years['2020/2021 · Instituto']['within_retention']);

        Artisan::call('retention:status');
        $text = Artisan::output();
        $this->assertStringContainsString('2018/2019 · Instituto (Ensino Superior)', $text);
        $this->assertStringContainsString('Nada foi apagado', $text);

        $this->assertSame($count, AcademicYear::query()->withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function two_active_years_in_one_regime_and_an_empty_regime_are_classified_within_each_regime(): void
    {
        $organization = Organization::factory()->institutional()->create();
        $this->seedYears($organization, EducationLevel::Higher, [
            ['2021/2022 · Instituto', '2021-09-01', AcademicYearStatus::Active],
            ['2022/2023 · Instituto', '2022-09-01', AcademicYearStatus::Active],
        ]);

        // Regime da escola vazio: não aparece nem rebenta. Com dois ativos, vale o mais recente.
        $result = $this->retention($organization);
        $this->assertSame(['2022/2023 · Instituto' => true, '2021/2022 · Instituto' => true], $result);

        $expected = $this->inTenant($organization, function (): array {
            $years = AcademicYear::query()->get();
            $classifier = app(AcademicYearRetentionClassifier::class);

            return $classifier->classify($years, $classifier->currentYearFor($years))->mapWithKeys(fn (array $row): array => [$row['year']->label => $row['within_retention']])->all();
        });
        $this->assertEquals($expected, $result);
    }

    #[Test]
    public function every_education_level_is_classified_so_a_new_regime_is_never_left_out(): void
    {
        $organization = Organization::factory()->institutional()->create();

        foreach (EducationLevel::cases() as $index => $level) {
            $this->seedYears($organization, $level, [["202{$index}/202".($index + 1), "202{$index}-09-01", AcademicYearStatus::Active]]);
        }

        $classified = $this->inTenant($organization, fn () => RetentionByRegime::classify(app(AcademicYearRetentionClassifier::class), AcademicYear::query()->get()));

        $this->assertCount(count(EducationLevel::cases()), $classified);
        $this->assertSame(
            collect(EducationLevel::cases())->map->value->sort()->values()->all(),
            $classified->map(fn (array $row): string => $row['year']->education_level->value)->sort()->values()->all(),
        );
    }
}

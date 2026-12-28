<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/**
 * Esquema 56 — o número de estudante (`school_number`) viaja só para quem tem inscrições no Ensino Superior,
 * onde é a chave da importação de listas; a cópia escolar fica igual. Só dados fictícios.
 */
class HigherEducationBackupStudentNumberTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsHigherEducationUnits;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    private const LIST = "Número\tNome\n00456\tIvo Zero Inicial\nB12-x\tJoana Alfanumérica\n7\tRui Sete\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function higherUnitWithListAndASchoolStudent(): void
    {
        $this->higherUnit(0);
        $base = "/superior/unidades/{$this->heClass->ulid}/estudantes/lista";
        $preview = $this->heAct()->postJson("{$base}/pre-visualizar", ['text' => self::LIST])->assertOk();
        $this->heAct()->postJson($base, ['text' => self::LIST, 'operation' => (string) Str::ulid(), 'fingerprint' => $preview->json('fingerprint')])->assertOk()->assertJsonPath('enrolled', 3);

        // Um estudante só da escola, com número de processo.
        $organization = $this->heOrganization;
        $teacher = $this->heTeacher;
        $this->inTenant($organization, function () use ($organization, $teacher): void {
            $class = SchoolClass::factory()->recycle($organization)->create(['label' => 'Turma Escolar Fictícia']);
            $class->teachers()->attach($teacher->id, ['role' => 'owner']);
            $student = Student::factory()->recycle($organization)->create();
            StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => 'Estudante Escolar', 'school_number' => 'S-0001']);
            Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id, 'student_id' => $student->id, 'class_number' => 1]);
        });
    }

    /** @return array<string, string|null> nome ⇒ número */
    private function numbers(Organization $organization): array
    {
        $numbers = $this->inTenant($organization, fn (): array => StudentIdentity::query()->get()->pluck('school_number', 'display_name')->all());
        ksort($numbers);

        return $numbers;
    }

    #[Test]
    public function numbers_travel_only_for_higher_education_students_and_come_back_exactly(): void
    {
        $this->higherUnitWithListAndASchoolStudent();
        $before = $this->numbers($this->heOrganization);
        $this->assertSame(['Estudante Escolar' => 'S-0001', 'Ivo Zero Inicial' => '00456', 'Joana Alfanumérica' => 'B12-x', 'Rui Sete' => '7'], $before);

        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        $students = collect($this->backupJson($file)['students'])->keyBy('display_name');
        // O estudante só da escola NÃO leva o campo (a cópia escolar fica igual).
        $this->assertArrayNotHasKey('school_number', $students['Estudante Escolar']);
        $this->assertSame('00456', $students['Ivo Zero Inicial']['school_number']);
        $this->assertSame('B12-x', $students['Joana Alfanumérica']['school_number']);

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);

        // Zeros à esquerda e alfanuméricos preservados; o da escola continua sem número.
        $this->assertSame(['Estudante Escolar' => null, 'Ivo Zero Inicial' => '00456', 'Joana Alfanumérica' => 'B12-x', 'Rui Sete' => '7'], $this->numbers($destination));
    }

    #[Test]
    public function reimporting_the_same_list_after_a_restore_recognises_everyone(): void
    {
        $this->higherUnitWithListAndASchoolStudent();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);

        $actor->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($destination, $actor, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($destination);
        $actor->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
        $class = $this->inTenant($destination, fn (): SchoolClass => SchoolClass::query()->whereHas('academicYear', fn ($query) => $query->forHigherEducation())->sole());
        $studentsBefore = DB::table('students')->where('organization_id', $destination->id)->count();

        $preview = $this->actAs($actor, $destination)->postJson("/superior/unidades/{$class->ulid}/estudantes/lista/pre-visualizar", ['text' => self::LIST])->assertOk();

        // «Inscrever 0»: todos reconhecidos como já inscritos, sem duplicados nem «sem número».
        $preview->assertJsonPath('to_enroll_count', 0)->assertJsonPath('counts_by_category.already_enrolled', 3);
        $categories = collect($preview->json('counts_by_category'))->filter()->keys()->all();
        $this->assertSame(['already_enrolled'], $categories);
        $this->assertSame($studentsBefore, DB::table('students')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function the_validator_refuses_invalid_and_repeated_numbers_in_the_same_unit(): void
    {
        $this->higherUnitWithListAndASchoolStudent();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        $invalid = [
            'only spaces' => '   ',
            'more than 30 characters' => str_repeat('9', 31),
            'an e-mail' => 'joana@exemplo.test',
            'not a string' => 12345,
        ];

        foreach ($invalid as $name => $value) {
            [$actor, $destination] = $this->cleanDestination('Docente Fictício '.md5($name));
            $import = $this->uploadBackup($file, $actor, $destination, function (array $json) use ($value): array {
                foreach ($json['students'] as $index => $student) {
                    if ($student['display_name'] === 'Joana Alfanumérica') {
                        $json['students'][$index]['school_number'] = $value;
                    }
                }

                return $json;
            });
            $this->assertContains('students', collect($import->canonical_snapshot['validation_issues'] ?? [])->pluck('domain')->all(), "Refused: {$name}.");
            $this->assertNotContains('Joana Alfanumérica', collect($import->canonical_snapshot['students'])->pluck('display_name')->all(), $name);
        }

        // O limite exato (30) passa.
        [$actor, $destination] = $this->cleanDestination('Docente Fictício Limite');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json): array {
            foreach ($json['students'] as $index => $student) {
                if ($student['display_name'] === 'Joana Alfanumérica') {
                    $json['students'][$index]['school_number'] = str_repeat('9', 30);
                }
            }

            return $json;
        });
        $this->assertSame([], collect($import->canonical_snapshot['validation_issues'] ?? [])->all());

        // Repetido na mesma unidade (mesmo sem distinguir maiúsculas): a segunda ficha cai, e a sua inscrição.
        [$actor, $destination] = $this->cleanDestination('Docente Fictício Repetido');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json): array {
            foreach ($json['students'] as $index => $student) {
                if ($student['display_name'] === 'Joana Alfanumérica') {
                    $json['students'][$index]['school_number'] = ' 00456';
                }
                if ($student['display_name'] === 'Ivo Zero Inicial') {
                    $json['students'][$index]['school_number'] = '00456';
                }
            }

            return $json;
        });
        $issues = collect($import->canonical_snapshot['validation_issues'] ?? []);
        $this->assertSame(1, $issues->where('domain', 'students')->count());
        $this->confirmImport($import, $actor, $destination);
        $this->assertSame(3, $this->inTenant($destination, fn (): int => StudentIdentity::query()->count()));
        $this->assertSame(['Estudante Escolar' => null, 'Ivo Zero Inicial' => '00456'], collect($this->numbers($destination))->only(['Estudante Escolar', 'Ivo Zero Inicial'])->all());
        $this->assertSame(3, $this->inTenant($destination, fn (): int => Enrollment::query()->count()));
    }

    #[Test]
    public function a_repeated_number_names_the_refused_record_and_its_unit_without_repeating_personal_data(): void
    {
        $this->higherUnitWithListAndASchoolStudent();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Repetido Claro');
        $refusedCode = null;
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json) use (&$refusedCode): array {
            foreach ($json['students'] as $index => $student) {
                if (in_array($student['display_name'], ['Joana Alfanumérica', 'Ivo Zero Inicial'], true)) {
                    $json['students'][$index]['school_number'] = '00456';
                }
            }

            // A segunda ficha com o número, pela ordem das inscrições, é a recusada.
            $byUlid = collect($json['students'])->keyBy('ulid');
            $refusedCode = collect($json['enrollments'])->map(fn (array $enrollment): ?array => $byUlid->get($enrollment['student_ulid']))
                ->filter(fn (?array $student): bool => $student !== null && ($student['school_number'] ?? null) === '00456')->values()->get(1)['pseudonym_code'];

            return $json;
        });
        // A pré-visualização junta as recusas da validação às linhas, como a página da importação mostra.
        $snapshot = $import->canonical_snapshot ?? [];
        $plan = $this->inTenant($destination, fn (): array => app(BuildImportPlan::class)->build($snapshot, $destination, $actor, $snapshot['validation_issues'] ?? []));
        $issue = collect($plan['rows']['students'])->where('classification', 'invalid')->sole();

        $this->assertStringContainsString('«'.$this->heClass->label.'»', $issue['reason']);
        $this->assertStringContainsString((string) $refusedCode, $issue['reason']);
        foreach (['00456', 'Joana', 'Ivo'] as $personal) {
            $this->assertStringNotContainsString($personal, $issue['reason']);
        }
    }

    #[Test]
    public function the_school_only_backup_has_no_school_number_anywhere(): void
    {
        $this->higherUnitWithListAndASchoolStudent();
        $organization = $this->heOrganization;
        // Sem nada do superior na conta de destino do ficheiro: um ficheiro só com a escola.
        [$teacher, $schoolOrganization] = $this->personalAccount('Docente Só Escola');
        $this->inTenant($schoolOrganization, function () use ($schoolOrganization, $teacher): void {
            $class = SchoolClass::factory()->recycle($schoolOrganization)->create(['label' => 'Turma Escolar Fictícia']);
            $class->teachers()->attach($teacher->id, ['role' => 'owner']);
            $student = Student::factory()->recycle($schoolOrganization)->create();
            StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $schoolOrganization->id, 'display_name' => 'Estudante Escolar', 'school_number' => 'S-0001']);
            Enrollment::factory()->recycle($schoolOrganization)->create(['class_id' => $class->id, 'student_id' => $student->id, 'class_number' => 1]);
        });

        $json = $this->backupJson($this->backupUpload($teacher, $schoolOrganization));
        $this->assertStringNotContainsString('school_number', (string) json_encode($json['students']));
        $this->assertNotNull(User::query()->find($teacher->id));
        $this->assertNotNull($organization);
    }
}

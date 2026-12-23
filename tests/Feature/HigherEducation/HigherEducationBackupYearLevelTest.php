<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\DataImports\WriteHigherEducation;
use App\Models\AcademicYear;
use App\Models\DataImport;
use App\Models\EducationLevel;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationScoreEvent;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Import\Backup\ValidateHigherEducationRows;
use App\Support\Import\Backup\UnresolvedRestoreReferenceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/**
 * Revisão da E5 — o nível do ano nunca se perde na cópia: uma unidade do superior não cai num ano da escola
 * com a mesma designação (A1, M2), as rotas escolares de anos não tocam no superior (M4), os textos cabem na
 * coluna depois de cifrados (M5) e o fecho coletivo de melhorias volta por inteiro (A2). Só dados fictícios.
 */
class HigherEducationBackupYearLevelTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** Uma unidade do superior e, na MESMA conta, um ano da escola com a mesma designação e a sua turma. */
    private function higherAndSchoolWithTheSameLabel(): AcademicYear
    {
        $this->higherUnit(1);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => 'Justificação fictícia.'])->assertSessionHasNoErrors();
        $label = $this->heClass->academicYear->label;
        $organization = $this->heOrganization;
        $teacher = $this->heTeacher;
        $school = $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->create(['label' => $label]));
        $this->inTenant($organization, function () use ($organization, $teacher, $school): void {
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $school->id, 'label' => 'Turma Escolar Fictícia']);
            $class->teachers()->attach($teacher->id, ['role' => 'owner']);
        });

        return $school;
    }

    /** @return list<array{string, string}> turma, nível do ano */
    private function placement(Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => SchoolClass::query()->with('academicYear')->orderBy('label')->get()
            ->map(fn (SchoolClass $class): array => [$class->label, $class->academicYear->education_level->value])->all());
    }

    #[Test]
    public function a_higher_year_refused_in_a_56_file_never_drags_its_unit_into_the_school_year_with_the_same_designation(): void
    {
        $this->higherAndSchoolWithTheSameLabel();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        $this->assertSame([['Turma Escolar Fictícia', 'school'], ['Turma Fictícia', 'higher']], $this->placement($this->heOrganization));

        // O ano do superior é recusado (chave da instituição adulterada): as suas turmas ficam sem ano.
        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json): array {
            foreach ($json['academic_years'] as $index => $year) {
                if ($year['education_level'] === 'higher') {
                    $json['academic_years'][$index]['institution_key'] = 'adulterada';
                }
            }

            return $json;
        });
        $this->confirmImport($import, $actor, $destination);

        // Só a turma escolar chegou, e no ano escolar; a do superior não foi parar a um ano da escola.
        $this->assertSame([['Turma Escolar Fictícia', 'school']], $this->placement($destination));
        $this->assertSame(0, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->count());
        $this->assertSame(1, $this->inTenant($destination, fn (): int => AcademicYear::query()->count()));
    }

    #[Test]
    public function a_reference_to_a_year_the_file_does_not_have_refuses_the_row_and_never_falls_back_to_the_designation(): void
    {
        $this->higherAndSchoolWithTheSameLabel();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json): array {
            foreach ($json['classes'] as $index => $class) {
                $json['classes'][$index]['academic_year_ulid'] = (string) Str::ulid();
            }

            return $json;
        });
        $issues = collect($import->canonical_snapshot['validation_issues'] ?? []);
        $this->assertContains('classes', $issues->pluck('domain')->all());
        $this->confirmImport($import, $actor, $destination);
        $this->assertSame([], $this->placement($destination));

        // E num ficheiro 56 uma linha que aponta para um ano sem trazer o ulid também é recusada.
        [$actor, $other] = $this->cleanDestination('Docente Fictício Sem Referência');
        $import = $this->uploadBackup($file, $actor, $other, function (array $json): array {
            foreach ($json['classes'] as $index => $class) {
                unset($json['classes'][$index]['academic_year_ulid']);
            }

            return $json;
        });
        $this->assertContains('classes', collect($import->canonical_snapshot['validation_issues'] ?? [])->pluck('domain')->all());
    }

    #[Test]
    public function an_institution_name_differing_only_in_case_or_spaces_is_the_same_institution_not_a_conflict(): void
    {
        $this->higherUnit(1);
        $year = $this->heClass->academicYear;
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        // Restaurar na própria conta, com a instituição escrita com outras maiúsculas e espaços (mesma chave).
        $import = $this->uploadBackup($file, $this->heTeacher, $this->heOrganization, function (array $json) use ($year): array {
            foreach ($json['academic_years'] as $index => $row) {
                if ($row['ulid'] === $year->ulid) {
                    $json['academic_years'][$index]['institution_name'] = '  '.mb_strtoupper((string) $year->institution_name).'   ';
                    $json['academic_years'][$index]['institution_name'] = (string) preg_replace('/ /', '   ', $json['academic_years'][$index]['institution_name']);
                }
            }

            return $json;
        });
        $this->assertNotContains('academic_years', collect($import->canonical_snapshot['validation_issues'] ?? [])->pluck('domain')->all());

        $row = collect($this->planOf($import, $this->heTeacher, $this->heOrganization)['rows']['academic_years'])->firstWhere('ulid', $year->ulid);
        $this->assertIsArray($row);
        $this->assertSame('existing', $row['classification'], 'Uma instituição que só difere em maiúsculas ou espaços não é um conflito.');
    }

    #[Test]
    public function a_55_file_with_a_repeated_designation_is_ambiguous_and_nothing_resolves_by_it(): void
    {
        $school = $this->higherAndSchoolWithTheSameLabel();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        // Um ficheiro ≤55 só tem a designação: as duas iguais (escola e superior) não identificam um ano.
        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $this->inTenant($destination, fn () => AcademicYear::factory()->recycle($destination)->create(['label' => $school->label]));
        $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->downgradeBackup($json, 55));
        $plan = $this->planOf($import, $actor, $destination);

        $years = collect($plan['rows']['academic_years'])->where('label', $school->label);
        $this->assertSame(['invalid', 'invalid'], $years->pluck('classification')->values()->all());
        $this->assertSame(['invalid', 'invalid'], collect($plan['rows']['classes'])->pluck('classification')->all());

        $this->confirmOrNothing($import, $actor, $destination);
        // O ano escolar do destino não recebeu a turma do superior nem a escolar.
        $this->assertSame([], $this->placement($destination));
        $this->assertSame(0, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->count());
    }

    private function confirmOrNothing(DataImport $import, User $actor, Organization $destination): void
    {
        $plan = $this->planOf($import, $actor, $destination);

        if ($plan['can_confirm']) {
            $this->confirmImport($import, $actor, $destination);
        }
    }

    #[Test]
    public function the_writer_refuses_a_regime_for_a_unit_that_is_in_a_school_year(): void
    {
        $school = $this->higherAndSchoolWithTheSameLabel();
        $schoolClass = $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->where('academic_year_id', $school->id)->sole());

        $this->expectException(UnresolvedRestoreReferenceException::class);
        $this->inTenant($this->heOrganization, fn () => app(WriteHigherEducation::class)->write(
            ['higher_education_regimes' => [[
                'classification' => 'new', 'ulid' => (string) Str::ulid(), 'class_ulid' => 'turma', 'global_minimum' => '9.50', 'improvement_max' => '1.50',
                'exam_minimum' => '9.50', 'exam_max_score' => '20.00', 'portfolio_cap' => '5.00', 'criteria' => [], 'revision' => 1,
            ]]],
            ['schema_version' => 56], ['turma' => $schoolClass->id], [], $this->heOrganization,
        ));
    }

    #[Test]
    public function a_repeated_designation_is_a_422_never_a_500_in_either_regime(): void
    {
        $school = $this->higherAndSchoolWithTheSameLabel();
        $higher = $this->heClass->academicYear;
        $second = $this->inTenant($this->heOrganization, fn () => AcademicYear::factory()->recycle($this->heOrganization)->create());

        // A troca de ano da navegação (#384) aceita um ano do superior: sem o bind global, nunca um 404.
        $this->heAct()->post("/academic-years/{$higher->ulid}/select")->assertRedirect('/superior');
        $payload = fn (string $label): array => [
            'label' => $label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'status' => 'draft', 'country_code' => 'PT',
            'periods' => [['label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1, 'starts_on' => '2026-09-01', 'ends_on' => '2027-01-31']],
        ];
        // As outras rotas escolares {academic_year} recusam um ano do superior (middleware `school-year`, #382): 404, sem tocar no ano.
        $this->heAct()->get("/academic-years/{$higher->ulid}/edit")->assertNotFound();
        $this->heAct()->put("/academic-years/{$higher->ulid}", $payload('Outra designação'))->assertNotFound();
        $this->heAct()->delete("/academic-years/{$higher->ulid}")->assertNotFound();
        $this->assertSame('2026/2027 Fictício', $this->inTenant($this->heOrganization, fn () => $higher->fresh()->label));
        $this->assertNotNull($this->inTenant($this->heOrganization, fn () => AcademicYear::query()->find($higher->id)));
        // Escola: repetir a designação de outro ano ESCOLAR é um erro de validação.
        $this->heAct()->put("/academic-years/{$second->ulid}", $payload($school->label))->assertSessionHasErrors('label');
        // Uma designação livre passa (e a designação do superior nunca bloqueia a escola, ver a unicidade por nível).
        $this->heAct()->put("/academic-years/{$second->ulid}", $payload('Livre 2031/2032'))->assertSessionHasNoErrors();

        // Superior: repetir a designação na mesma instituição é um 422 (sessão com erro), nunca um 500.
        $other = $this->heAct()->post('/superior/anos', ['label' => 'Outro 2026', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => $higher->institution_name])->assertSessionHasNoErrors();
        $this->assertNotNull($other);
        $otherYear = $this->inTenant($this->heOrganization, fn () => AcademicYear::query()->forHigherEducation()->where('label', 'Outro 2026')->sole());
        $this->heAct()->put("/superior/anos/{$otherYear->ulid}", ['label' => $higher->label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => $higher->institution_name])
            ->assertSessionHasErrors('label');
        $this->assertSame(EducationLevel::Higher, $otherYear->education_level);
    }

    #[Test]
    public function a_collective_closing_comes_back_whole_and_the_validator_knows_every_action_the_model_writes(): void
    {
        $this->higherUnit(2);
        $this->grade('12.00', '14.00', null, 0)->assertSessionHasNoErrors();
        $this->grade('13.00', '15.00', null, 1)->assertSessionHasNoErrors();
        $closing = $this->unitProps()['improvementClosing'];
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/melhorias/concluir", [
            'operation' => (string) Str::ulid(), 'pending' => $closing['pending'], 'fingerprint' => $closing['fingerprint'],
        ])->assertSessionHasNoErrors();
        $bulk = HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO;
        $this->assertSame(2, DB::table('higher_education_score_events')->where('action', $bulk)->count());

        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $import = $this->uploadBackup($file, $actor, $destination);
        $this->assertSame([], collect($import->canonical_snapshot['validation_issues'] ?? [])->where('domain', 'higher_education_score_events')->all());
        $this->confirmImport($import, $actor, $destination);

        $restored = DB::table('higher_education_score_events')->where('organization_id', $destination->id)->where('action', $bulk)->get();
        $this->assertCount(2, $restored);
        $this->assertSame(2, $restored->pluck('operation_ulid')->filter()->unique()->count() === 1 ? 2 : 0, 'A operação coletiva é a mesma nas duas linhas.');

        // A lista fechada do modelo é a do validador: nenhuma ação escrita pelo código pode ser recusada na leitura.
        $known = (new ReflectionClassConstant(ValidateHigherEducationRows::class, 'EVENT_ACTIONS'))->getValue();
        foreach (HigherEducationScoreEvent::ACTIONS as $action) {
            $this->assertTrue(collect($known)->flatten()->contains($action), "O validador não conhece a ação «{$action}».");
        }
    }

    #[Test]
    public function texts_that_fit_the_application_fit_the_column_after_the_seal_and_longer_ones_are_refused_in_the_preview(): void
    {
        $this->higherUnit(1);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => 'Curta.'])->assertSessionHasNoErrors();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        $longest = str_repeat('ç', 2000);
        $setJustification = fn (string $text): callable => function (array $json) use ($text): array {
            $json['higher_education_improvements'][0]['justification'] = $text;
            foreach ($json['higher_education_score_events'] as $index => $event) {
                if ($event['subject'] === 'improvement') {
                    $json['higher_education_score_events'][$index]['justification'] = $text;
                }
            }

            return $json;
        };

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Longo');
        $import = $this->uploadBackup($file, $actor, $destination, $setJustification($longest));
        $this->assertSame([], collect($import->canonical_snapshot['validation_issues'] ?? [])->all());
        $this->confirmImport($import, $actor, $destination);
        $this->assertSame($longest, $this->inTenant($destination, fn () => HigherEducationImprovement::query()->sole()->justification));

        [$actor, $other] = $this->cleanDestination('Docente Fictício Demasiado Longo');
        $import = $this->uploadBackup($file, $actor, $other, $setJustification(str_repeat('ç', 2001)));
        $domains = collect($import->canonical_snapshot['validation_issues'] ?? [])->pluck('domain')->all();
        $this->assertContains('higher_education_improvements', $domains);
        $this->assertContains('higher_education_score_events', $domains);
    }
}

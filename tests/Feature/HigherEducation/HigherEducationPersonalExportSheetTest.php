<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\EducationLevel;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;
use ZipArchive;

/**
 * «Exportar os meus dados» leva a pauta do Ensino Superior no `Exportacao-Lapispro.xlsx`: uma folha
 * por unidade curricular, a MESMA do Excel da unidade, célula a célula — também depois de o acesso
 * à área terminar (expirado ou revogado), sem mudar nenhuma permissão. Sem texto livre. Só dados
 * fictícios.
 */
class HigherEducationPersonalExportSheetTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private const JUSTIFICATION = 'JUSTIFICACAO-QUE-NAO-VIAJA-NO-EXCEL';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function gradedUnit(): void
    {
        $this->higherUnit(3);
        $this->grade('12.00', '14.00', ['value' => '1.50', 'justification' => self::JUSTIFICATION], 0)->assertSessionHasNoErrors();
        $this->grade('6.00', '7.00', null, 1)->assertSessionHasNoErrors();
        $this->grade('10.00', null, null, 2, 'absent')->assertSessionHasNoErrors();
    }

    private function personalWorkbook(User $user, Organization $organization): Spreadsheet
    {
        $this->actAs($user, $organization)->post('/data-exports')->assertRedirect()->assertSessionHasNoErrors();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)) === true);
        $bytes = $zip->getFromName('Exportacao-Lapispro.xlsx');
        $zip->close();
        $this->assertNotFalse($bytes);

        return $this->load((string) $bytes);
    }

    private function unitWorkbook(): Spreadsheet
    {
        $response = $this->heAct()->get("/superior/unidades/{$this->heClass->ulid}/exportar")->assertOk();

        return $this->load((string) $response->getContent());
    }

    private function load(string $bytes): Spreadsheet
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lapis_he_sheet_');
        file_put_contents($path, $bytes);

        try {
            return IOFactory::createReader('Xlsx')->load($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Every cell of the sheet, value and number format, except the «Gerado em» line of the footer
     * (two exports never share the same second).
     *
     * @return array<string, array{0: mixed, 1: string}>
     */
    private function cells(Worksheet $sheet): array
    {
        $cells = [];

        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $value = $cell->getValue();
                if ($value === null || $value === '') {
                    continue;
                }
                $cells[$cell->getCoordinate()] = [$value, $cell->getStyle()->getNumberFormat()->getFormatCode()];
            }
        }

        return array_filter($cells, fn (array $cell): bool => ! (is_string($cell[0]) && preg_match('/^\d{2}\/\d{2}\/\d{4}|\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $cell[0]) === 1));
    }

    private function heSheet(Spreadsheet $workbook): Worksheet
    {
        $sheets = array_values(array_filter($workbook->getAllSheets(), fn (Worksheet $sheet): bool => str_starts_with($sheet->getTitle(), 'ES ')));
        $this->assertCount(1, $sheets, 'Uma folha por unidade curricular, com o prefixo «ES ».');

        return $sheets[0];
    }

    private function resumoValue(Spreadsheet $workbook, string $label): mixed
    {
        $resumo = $workbook->getSheetByName('Resumo');
        $this->assertNotNull($resumo);

        foreach ($resumo->getRowIterator() as $row) {
            $index = $row->getRowIndex();
            if ($resumo->getCell("A{$index}")->getValue() === $label) {
                return $resumo->getCell("B{$index}")->getValue();
            }
        }

        $this->fail("Sem a linha «{$label}» no Resumo.");
    }

    #[Test]
    public function the_personal_workbook_carries_the_unit_sheet_exactly_as_the_unit_export(): void
    {
        // O rodapé «Exportado em …» vai ao minuto e o filtro de cells() não o apanha: com o relógio
        // a andar, as duas folhas diferiam quando o minuto mudava a meio do teste.
        $this->freezeTime();
        $this->gradedUnit();

        $personal = $this->heSheet($this->personalWorkbook($this->heTeacher, $this->heOrganization));
        $unit = $this->unitWorkbook()->getSheet(0);

        $this->assertSame($this->cells($unit), $this->cells($personal), 'A folha da exportação pessoal é a do Excel da unidade.');
        $this->assertStringStartsWith('ES ', $personal->getTitle());
        $this->assertLessThanOrEqual(31, mb_strlen($personal->getTitle()));
    }

    #[Test]
    public function the_sheet_has_no_free_text(): void
    {
        $this->gradedUnit();

        $workbook = $this->personalWorkbook($this->heTeacher, $this->heOrganization);
        $all = '';
        foreach ($workbook->getAllSheets() as $sheet) {
            $all .= json_encode($sheet->toArray(null, false, false, false));
        }

        $this->assertStringNotContainsString(self::JUSTIFICATION, $all, 'As justificações vão só no backup técnico.');
    }

    #[Test]
    public function after_the_access_expires_or_is_revoked_the_sheet_still_comes(): void
    {
        // O rodapé «Exportado em …» vai ao minuto: sem relógio parado, a folha mudava com o minuto.
        $this->freezeTime();
        $this->gradedUnit();
        $expected = $this->cells($this->unitWorkbook()->getSheet(0));

        // Expirada: a concessão começou há 10 dias e acabou ontem (o MySQL exige starts_at < expires_at). Fica só de consulta.
        DB::table('capability_grants')->where('organization_id', $this->heOrganization->id)->update(['starts_at' => now()->subDays(10), 'expires_at' => now()->subDay()]);
        app(Entitlements::class)->flush();
        $this->heAct()->get("/superior/unidades/{$this->heClass->ulid}")->assertOk();
        $this->heAct()->get("/superior/unidades/{$this->heClass->ulid}/exportar")->assertOk();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => 'Outro Fictício'])->assertForbidden();
        $this->assertSame($expected, $this->cells($this->heSheet($this->personalWorkbook($this->heTeacher, $this->heOrganization))));

        // Revogada.
        DB::table('capability_grants')->where('organization_id', $this->heOrganization->id)->update(['starts_at' => now()->subDays(10), 'expires_at' => now()->addDays(30), 'revoked_at' => now()]);
        app(Entitlements::class)->flush();
        $this->heAct()->get("/superior/unidades/{$this->heClass->ulid}")->assertForbidden();
        $this->assertSame($expected, $this->cells($this->heSheet($this->personalWorkbook($this->heTeacher, $this->heOrganization))));
    }

    #[Test]
    public function the_resumo_counts_the_units_and_an_account_without_higher_education_gets_no_sheet(): void
    {
        $this->gradedUnit();
        $this->assertSame(1, $this->resumoValue($this->personalWorkbook($this->heTeacher, $this->heOrganization), 'Nº de unidades curriculares do ensino superior (pautas)'));

        [$other, $otherOrganization] = $this->personalAccount('Professora Sem Superior');
        $workbook = $this->personalWorkbook($other, $otherOrganization);

        $this->assertSame([], array_values(array_filter($workbook->getSheetNames(), fn (string $name): bool => str_starts_with($name, 'ES '))));
        $this->assertSame(0, $this->resumoValue($workbook, 'Nº de unidades curriculares do ensino superior (pautas)'));
    }

    #[Test]
    public function another_accounts_units_never_reach_this_workbook(): void
    {
        $this->gradedUnit();

        [$other, $otherOrganization] = $this->personalAccount('Professora Sem Superior');
        $workbook = $this->personalWorkbook($other, $otherOrganization);
        $all = '';
        foreach ($workbook->getAllSheets() as $sheet) {
            $all .= json_encode($sheet->toArray(null, false, false, false), JSON_UNESCAPED_UNICODE);
        }

        $this->assertStringNotContainsString('Estudante Fictício 1', $all);
        $this->assertStringNotContainsString('Unidade Fictícia', $all);
    }

    /**
     * A mesma pessoa, com a sua área pessoal (já montada por `gradedUnit()`), passa a ser membro de
     * uma instituição onde abre uma UC do superior e lança notas. O ano e a disciplina são do titular,
     * como no modelo de acesso.
     *
     * @return array{0: Organization, 1: SchoolClass}
     */
    private function institutionalUnitFor(User $member): array
    {
        $head = User::factory()->create(['name' => 'Responsável Fictícia']);
        $school = $this->institution($head, [$member]);
        $this->overrideModule($school, 'higher_education', true);
        $this->acceptHigherEducationConditions($school);
        app(Entitlements::class)->flush();

        $this->actAs($head, $school)->post('/superior/anos', ['label' => '2026/2027 Institucional', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'])->assertRedirect()->assertSessionHasNoErrors();
        $year = $this->inTenant($school, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $this->inTenant($school, fn () => Subject::create(['name' => 'Unidade Institucional', 'code' => 'UI01']));
        $this->actAs($member, $school)->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Institucional', 'code' => 'UI01', 'label' => 'Turma Institucional'])->assertRedirect()->assertSessionHasNoErrors();
        $class = $this->inTenant($school, fn () => SchoolClass::query()->where('academic_year_id', $year->id)->sole());
        $this->actAs($member, $school)->post("/superior/unidades/{$class->ulid}/regime/modelo", ['template' => 'two_exams_minimums_improvement'])->assertSessionHasNoErrors();
        $this->actAs($member, $school)->post("/superior/unidades/{$class->ulid}/estudantes", ['name' => 'Estudante Institucional Fictício', 'number' => 'I01'])->assertSessionHasNoErrors();

        return [$school, $class];
    }

    /**
     * @return list<string>
     */
    private function heSheetNames(Spreadsheet $workbook): array
    {
        return array_values(array_filter($workbook->getSheetNames(), fn (string $name): bool => str_starts_with($name, 'ES ')));
    }

    private function workbookText(Spreadsheet $workbook): string
    {
        $all = '';
        foreach ($workbook->getAllSheets() as $sheet) {
            $all .= json_encode($sheet->toArray(null, false, false, false), JSON_UNESCAPED_UNICODE);
        }

        return $all;
    }

    #[Test]
    public function a_teacher_with_a_personal_area_and_an_institution_only_exports_the_organization_in_use_and_nothing_after_leaving(): void
    {
        $this->gradedUnit();
        $teacher = $this->heTeacher;
        $personal = $this->heOrganization;
        [$school] = $this->institutionalUnitFor($teacher);

        // Cada exportação é de UMA organização, a atual: a pessoal não leva a UC da instituição…
        $fromPersonal = $this->personalWorkbook($teacher, $personal);
        $this->assertCount(1, $this->heSheetNames($fromPersonal));
        $this->assertStringNotContainsString('Estudante Institucional Fictício', $this->workbookText($fromPersonal));

        // …e a da instituição leva a UC que a pessoa leciona lá, sem nada da área pessoal.
        $fromSchool = $this->personalWorkbook($teacher, $school);
        $this->assertCount(1, $this->heSheetNames($fromSchool));
        $this->assertStringContainsString('Estudante Institucional Fictício', $this->workbookText($fromSchool));
        $this->assertStringNotContainsString('Estudante Fictício 1', $this->workbookText($fromSchool));
        $schoolExport = DataExport::withoutGlobalScope('organization')->where('organization_id', $school->id)->latest('id')->firstOrFail();

        // A pessoa sai da instituição.
        $this->actAs($teacher, $school)->post('/organizations/leave')->assertRedirect();

        // A sessão a apontar para a instituição já não a resolve: cai na área pessoal, que não tem
        // a UC institucional. Não há forma de exportar de novo o que deixou de lhe estar acessível.
        $afterLeaving = $this->personalWorkbook($teacher, $school);
        $this->assertStringNotContainsString('Estudante Institucional Fictício', $this->workbookText($afterLeaving));
        $this->assertSame(
            (int) $personal->id,
            (int) DataExport::withoutGlobalScope('organization')->where('requested_by', $teacher->id)->latest('id')->value('organization_id'),
        );

        // E a exportação institucional feita antes de sair também já não se descarrega (404, não só «não 200»).
        $this->actAs($teacher, $school)->get("/data-exports/{$schoolExport->getRouteKey()}")->assertNotFound();
    }

    #[Test]
    public function the_commercial_end_of_the_module_is_not_the_end_of_institutional_permissions(): void
    {
        $this->gradedUnit();
        $teacher = $this->heTeacher;
        [$school] = $this->institutionalUnitFor($teacher);

        // Fim COMERCIAL do módulo na instituição: a área fecha, a pessoa continua membro e a lecionar
        // a UC — a pauta dela continua a sair na exportação, porque o direito de acesso é institucional.
        $this->overrideModule($school, 'higher_education', false);
        app(Entitlements::class)->flush();
        $this->actAs($teacher, $school)->get('/superior')->assertForbidden();
        $withModuleClosed = $this->personalWorkbook($teacher, $school);
        // A folha «ES» tem de existir: o nome do estudante também está na folha «Alunos», por isso o
        // texto sozinho passava mesmo sem a pauta.
        $this->assertCount(1, $this->heSheetNames($withModuleClosed));
        $this->assertStringContainsString('Estudante Institucional Fictício', $this->workbookText($withModuleClosed));

        // Fim das PERMISSÕES institucionais (a pessoa deixa de lecionar a UC, mas continua membro):
        // a pauta deixa de sair, haja ou não o módulo.
        $this->overrideModule($school, 'higher_education', true);
        $this->acceptHigherEducationConditions($school);
        app(Entitlements::class)->flush();
        $this->inTenant($school, fn () => DB::table('class_teachers')->where('user_id', $teacher->id)->delete());
        $this->assertSame([], $this->heSheetNames($this->personalWorkbook($teacher, $school)));
    }

    #[Test]
    public function two_units_with_the_same_code_get_distinct_titles_within_31_characters(): void
    {
        $this->gradedUnit();
        // Duas turmas cujos nomes só diferem depois do corte do título (31 caracteres no Excel).
        foreach (['Turma Fictícia com um nome muito comprido A', 'Turma Fictícia com um nome muito comprido B'] as $label) {
            $this->heAct()->post('/superior/unidades', [
                'academic_year' => $this->heClass->academicYear->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => $label,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $names = array_values(array_filter(
            $this->personalWorkbook($this->heTeacher, $this->heOrganization)->getSheetNames(),
            fn (string $name): bool => str_starts_with($name, 'ES '),
        ));

        $this->assertCount(3, $names);
        $this->assertCount(3, array_unique(array_map('mb_strtolower', $names)));
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(31, mb_strlen($name));
        }
    }
}

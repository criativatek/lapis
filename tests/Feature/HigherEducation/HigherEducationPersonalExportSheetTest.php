<?php

namespace Tests\Feature\HigherEducation;

use App\Models\DataExport;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\Test;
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
    public function after_the_access_expires_or_is_revoked_the_sheet_still_comes_and_the_area_stays_closed(): void
    {
        $this->gradedUnit();
        $expected = $this->cells($this->unitWorkbook()->getSheet(0));

        // Expirada: a concessão acabou ontem.
        DB::table('capability_grants')->where('organization_id', $this->heOrganization->id)->update(['expires_at' => now()->subDay()]);
        app(Entitlements::class)->flush();
        $this->heAct()->get("/superior/unidades/{$this->heClass->ulid}")->assertForbidden();
        $this->heAct()->get("/superior/unidades/{$this->heClass->ulid}/exportar")->assertForbidden();
        $this->assertSame($expected, $this->cells($this->heSheet($this->personalWorkbook($this->heTeacher, $this->heOrganization))));

        // Revogada.
        DB::table('capability_grants')->where('organization_id', $this->heOrganization->id)->update(['expires_at' => now()->addDays(30), 'revoked_at' => now()]);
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

<?php

namespace Tests\Feature\HigherEducation;

use App\Services\HigherEducation\Export\HigherEducationXlsxWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * E5 — a pauta do Ensino Superior em Excel: abre-se o ficheiro gerado e verificam-se os TIPOS das células.
 * Só dados fictícios.
 */
class HigherEducationExcelExportTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    /** @return array{Spreadsheet, string} */
    private function download(string $url): array
    {
        $response = $this->heAct()->get($url)->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="ensino-superior-pauta-', (string) $response->headers->get('Content-Disposition'));

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lapis-he-'.bin2hex(random_bytes(6)).'.xlsx';
        file_put_contents($path, (string) $response->getContent());

        try {
            return [IOFactory::load($path), $path];
        } finally {
            @unlink($path);
        }
    }

    /** @return array<string, int> o índice da coluna (1-based) por cabeçalho */
    private function columns(Worksheet $sheet, int $headerRow = 9): array
    {
        $columns = [];
        $highest = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        for ($column = 1; $column <= $highest; $column++) {
            $columns[(string) $sheet->getCell([$column, $headerRow])->getValue()] = $column;
        }

        return $columns;
    }

    #[Test]
    public function the_sheet_has_the_approved_text_real_numbers_empty_cells_and_never_a_provisional_as_final(): void
    {
        $this->higherUnit(4);
        // 0: concluído (melhoria decidida: sem acréscimo). 1: provisório (melhoria por decidir). 2: falta uma prova. 3: nada lançado.
        $this->grade('12.00', '14.00', ['value' => '0.00', 'justification' => 'Justificação fictícia.'], 0)->assertSessionHasNoErrors();
        $this->grade('12.00', '14.00', null, 1)->assertSessionHasNoErrors();
        $this->grade('8.00', null, null, 2)->assertSessionHasNoErrors();

        [$spreadsheet] = $this->download("/superior/unidades/{$this->heClass->ulid}/exportar");

        $this->assertSame(1, $spreadsheet->getSheetCount());
        $sheet = $spreadsheet->getSheet(0);
        $this->assertSame(HigherEducationXlsxWriter::TITLE, $sheet->getCell('A1')->getValue());
        $this->assertSame('Pauta de avaliação — Ensino Superior', $sheet->getCell('A1')->getValue());
        $this->assertSame(HigherEducationXlsxWriter::DISCLAIMER, $sheet->getCell('A2')->getValue());
        // Decisão de 23/12: o aviso uniforme da pauta, texto exato.
        $this->assertSame('Documento de apoio à avaliação. Não substitui a pauta oficial da instituição.', $sheet->getCell('A2')->getValue());

        $columns = $this->columns($sheet);
        $first = 10;

        // Notas: números reais, não texto.
        $score = $sheet->getCell([$columns['PE1'], $first + 0]);
        $this->assertSame(DataType::TYPE_NUMERIC, $score->getDataType());
        $this->assertEqualsWithDelta(12.0, (float) $score->getValue(), 0.0001);
        $this->assertSame('0.00', $score->getStyle()->getNumberFormat()->getFormatCode());

        // Aluna 0: concluída; M e R números; o resultado está em «Resultado» e a provisória vazia.
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell([$columns['M (média)'], $first])->getDataType());
        $this->assertEqualsWithDelta(13.0, (float) $sheet->getCell([$columns['M (média)'], $first])->getValue(), 0.0001);
        $this->assertSame(13, $sheet->getCell([$columns['Resultado'], $first])->getValue());
        $this->assertNull($sheet->getCell([$columns['Resultado provisório'], $first])->getValue());
        $this->assertSame('Concluído', $sheet->getCell([$columns['Conclusão'], $first])->getValue());
        // «Sem acréscimo» é uma decisão real: o acréscimo atribuído é o número 0, com o estado ao lado.
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell([$columns['Acréscimo atribuído'], $first])->getDataType());
        $this->assertEqualsWithDelta(0.0, (float) $sheet->getCell([$columns['Acréscimo atribuído'], $first])->getValue(), 0.0001);
        $this->assertSame('Sem acréscimo', $sheet->getCell([$columns['Estado do acréscimo'], $first])->getValue());

        // Aluna 1: provisório — NUNCA em «Resultado».
        $this->assertNull($sheet->getCell([$columns['Resultado'], $first + 1])->getValue());
        $this->assertNotNull($sheet->getCell([$columns['Resultado provisório'], $first + 1])->getValue());
        $this->assertSame('Provisório — falta decidir a melhoria', $sheet->getCell([$columns['Conclusão'], $first + 1])->getValue());
        // O acréscimo por decidir NÃO é zero: a célula está vazia e o estado diz porquê.
        $this->assertNull($sheet->getCell([$columns['Acréscimo atribuído'], $first + 1])->getValue());
        $this->assertSame('Por decidir', $sheet->getCell([$columns['Estado do acréscimo'], $first + 1])->getValue());

        // Aluna 2: uma prova por lançar — célula vazia (não zero), estado explícito.
        $this->assertNull($sheet->getCell([$columns['PE2'], $first + 2])->getValue());
        $this->assertStringContainsString('PE2: por lançar', (string) $sheet->getCell([$columns['Estado das provas'], $first + 2])->getValue());
        $this->assertNull($sheet->getCell([$columns['Resultado'], $first + 2])->getValue());
        $this->assertStringStartsWith('Informação insuficiente', (string) $sheet->getCell([$columns['Conclusão'], $first + 2])->getValue());

        // Aluna 3: nada lançado — tudo vazio, nunca zero.
        $this->assertNull($sheet->getCell([$columns['PE1'], $first + 3])->getValue());
        $this->assertNull($sheet->getCell([$columns['M (média)'], $first + 3])->getValue());

        // Rodapé: regras, revisão, data e hora.
        $footer = collect(range(14, $sheet->getHighestRow()))->map(fn (int $row): string => (string) $sheet->getCell([1, $row])->getValue())->implode("\n");
        $this->assertStringContainsString('Limiar global de aprovação: 9,50', $footer);
        // O mesmo termo da interface («carteira»), nunca «portefólio».
        $this->assertStringContainsString('Máximo da carteira: 5,00', $footer);
        $this->assertStringNotContainsString('Portefólio', $footer);
        $this->assertStringContainsString('Revisão do regime: ', $footer);
        $this->assertMatchesRegularExpression('/Exportado em \d{2}\/\d{2}\/\d{4} \d{2}:\d{2}/', $footer);
    }

    #[Test]
    public function the_year_export_has_one_sheet_per_unit_and_a_name_starting_with_an_equals_sign_is_text(): void
    {
        $this->higherUnit(1);
        $year = $this->heClass->academicYear;
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Segunda Unidade Fictícia', 'code' => 'UF02', 'label' => 'Turma Fictícia 2'])->assertSessionHasNoErrors();

        [$spreadsheet] = $this->download("/superior/anos/{$year->ulid}/exportar");

        $this->assertSame(2, $spreadsheet->getSheetCount());
        $titles = $spreadsheet->getSheetNames();
        $this->assertCount(2, array_unique(array_map('mb_strtolower', $titles)));
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $this->assertSame(HigherEducationXlsxWriter::TITLE, $sheet->getCell('A1')->getValue());
        }
    }

    #[Test]
    public function the_writer_keeps_a_formula_looking_name_as_text_and_a_unit_without_regime_still_exports(): void
    {
        $unit = [
            'unit' => ['ulid' => 'x', 'name' => 'Unidade Fictícia', 'code' => 'UF', 'label' => 'T', 'year_label' => '2026/2027', 'institution_name' => null],
            'regime' => null,
            'students' => [['enrollment' => 'e1', 'name' => '=1+1', 'number' => '007']],
            'scores' => (object) ['e1' => (object) []],
            'results' => [],
        ];

        $content = (new HigherEducationXlsxWriter)->write([$unit], now());
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lapis-he-'.bin2hex(random_bytes(6)).'.xlsx';
        file_put_contents($path, $content);
        $cell = IOFactory::load($path)->getSheet(0)->getCell('B10');
        @unlink($path);

        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertSame('=1+1', $cell->getValue());
    }

    #[Test]
    public function another_account_and_a_school_class_are_refused(): void
    {
        $this->higherUnit(1);
        [$stranger, $strangerOrganization] = $this->personalAccount('Docente Fictícia Alheia');
        $this->actAs($stranger, $strangerOrganization)->get("/superior/unidades/{$this->heClass->ulid}/exportar")->assertNotFound();

        $schoolClass = $this->makeClass($this->heOrganization, 'Turma Escolar Fictícia', [$this->heTeacher->id => 'owner']);
        $this->heAct()->get("/superior/unidades/{$schoolClass->ulid}/exportar")->assertNotFound();
    }
}

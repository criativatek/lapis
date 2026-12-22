<?php

namespace Tests\Unit\Assessment;

use App\Models\ClassificationScope;
use App\Models\SheetMomentKind;
use App\Services\Assessment\Export\CsvDialect;
use App\Services\Assessment\Export\EvaluationSheetCellText;
use App\Services\Assessment\Export\EvaluationSheetCsvWriter;
use App\Services\Assessment\Export\EvaluationSheetDocument;
use App\Services\Assessment\Export\EvaluationSheetXlsxWriter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EvaluationSheetSample;
use Tests\TestCase;

/**
 * O CSV e o Excel da pauta, byte a byte e célula a célula, contra o que
 * escreviam ANTES de o texto das células ter sido extraído para
 * `EvaluationSheetCellText`.
 *
 * Os ficheiros em `tests/Fixtures/EvaluationSheet/` foram gerados pelo código
 * anterior à extração, não por este: um teste que comparasse o escritor com ele
 * próprio não provaria nada. Se um destes testes falhar, o que mudou foi o que
 * um professor encontra no ficheiro — e isso nunca é um efeito colateral aceitável
 * de uma refatoração (§13.3: a proposta nunca passa por decisão).
 *
 * O documento cobre as ramificações do texto: decisão em domínio, proposta sem
 * decisão, linha sem classificação, valor decidido numa escala de percentagem,
 * domínio em falta, aviso de cobertura, aluno sem número, e as duas origens
 * (momento guardado e pauta viva), com e sem autoavaliação.
 */
class EvaluationSheetWritersCharacterizationTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/EvaluationSheet/';

    private ?Spreadsheet $scaleValueBook = null;

    // ------------------------------------------------------------ CSV

    #[Test]
    public function the_csv_of_a_kept_sheet_is_unchanged(): void
    {
        $this->assertSameAsFixture('kept.csv', (new EvaluationSheetCsvWriter)->write(EvaluationSheetSample::kept(withSelfAssessment: false), CsvDialect::Conventional));
    }

    #[Test]
    public function the_csv_of_a_kept_sheet_with_self_assessment_is_unchanged(): void
    {
        $this->assertSameAsFixture('kept-self-assessment.csv', (new EvaluationSheetCsvWriter)->write(EvaluationSheetSample::kept(withSelfAssessment: true), CsvDialect::Conventional));
    }

    #[Test]
    public function the_csv_of_the_live_sheet_is_unchanged(): void
    {
        $this->assertSameAsFixture('live.csv', (new EvaluationSheetCsvWriter)->write(EvaluationSheetSample::live(), CsvDialect::Conventional));
    }

    #[Test]
    public function the_portuguese_csv_only_changes_the_delimiter_and_the_decimal_separator(): void
    {
        foreach ([EvaluationSheetSample::kept(withSelfAssessment: true), EvaluationSheetSample::live()] as $document) {
            $writer = new EvaluationSheetCsvWriter;
            $conventional = $this->parseCsv($writer->write($document, CsvDialect::Conventional), ',');
            $portuguese = $this->parseCsv($writer->write($document), ';');

            $this->assertStringStartsWith(EvaluationSheetCsvWriter::BOM, $writer->write($document));
            $this->assertSameSize($conventional, $portuguese);

            foreach ($conventional as $i => $row) {
                $expected = array_map(fn (?string $cell): ?string => is_numeric($cell) ? str_replace('.', ',', $cell) : $cell, $row);
                $this->assertSame($expected, $portuguese[$i]);
            }
        }
    }

    /**
     * @return list<list<string|null>>
     */
    private function parseCsv(string $csv, string $delimiter): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, substr($csv, strlen(EvaluationSheetCsvWriter::BOM)));
        rewind($handle);
        $rows = [];

        while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    // ------------------------------------------------------------ Excel

    #[Test]
    public function the_xlsx_of_a_kept_sheet_is_unchanged(): void
    {
        $this->assertSameAsFixture('kept.xlsx.txt', $this->fingerprint((new EvaluationSheetXlsxWriter)->write(EvaluationSheetSample::kept(withSelfAssessment: false))));
    }

    #[Test]
    public function the_xlsx_of_a_kept_sheet_with_self_assessment_is_unchanged(): void
    {
        $this->assertSameAsFixture('kept-self-assessment.xlsx.txt', $this->fingerprint((new EvaluationSheetXlsxWriter)->write(EvaluationSheetSample::kept(withSelfAssessment: true))));
    }

    #[Test]
    public function the_xlsx_of_the_live_sheet_is_unchanged(): void
    {
        $this->assertSameAsFixture('live.xlsx.txt', $this->fingerprint((new EvaluationSheetXlsxWriter)->write(EvaluationSheetSample::live())));
    }

    // ------------------------------------------------------------ o texto das células

    #[Test]
    public function the_proposal_is_never_read_as_a_decision(): void
    {
        $proposedOnly = ['proposed_scale_level_code' => 'B', 'final_scale_level_code' => null, 'final_value' => null];

        $this->assertSame('B', EvaluationSheetCellText::proposed($proposedOnly));
        $this->assertSame(['', 'Proposta do Lapispro (não decidida)'], EvaluationSheetCellText::decided($proposedOnly));
        $this->assertSame(['', 'Sem classificação registada'], EvaluationSheetCellText::decided(null));
        $this->assertSame('', EvaluationSheetCellText::proposed(null));
    }

    #[Test]
    public function a_decision_on_a_percentage_scale_reads_as_a_percentage_and_never_as_a_level(): void
    {
        $decided = EvaluationSheetCellText::decided(['final_value' => '65', 'final_value_is_percentage' => true]);

        $this->assertSame('Decisão do professor', $decided[1]);
        $this->assertStringContainsString('%', $decided[0]);
        $this->assertSame(['5', 'Decisão do professor'], EvaluationSheetCellText::decided(['final_value' => '5', 'final_value_is_percentage' => false]));
    }

    #[Test]
    public function the_level_of_a_row_prefers_the_code_then_the_label_and_a_missing_row_is_empty(): void
    {
        $this->assertSame('B', EvaluationSheetCellText::level(['scale_level_code' => 'B', 'scale_level_label' => 'Bom']));
        $this->assertSame('Bom', EvaluationSheetCellText::level(['scale_level_code' => null, 'scale_level_label' => 'Bom']));
        $this->assertSame('', EvaluationSheetCellText::level(['scale_level_code' => null]));
        $this->assertSame('', EvaluationSheetCellText::level(null));

        $this->assertSame('MB', EvaluationSheetCellText::decidedLevel(['decided_scale_level_code' => 'MB']));
        $this->assertSame('Muito Bom', EvaluationSheetCellText::decidedLevel(['decided_scale_level_label' => 'Muito Bom']));
        // Uma fotografia antiga não traz a chave: ninguém se pronunciou.
        $this->assertSame('', EvaluationSheetCellText::decidedLevel(['scale_level_code' => 'B']));
        $this->assertSame('', EvaluationSheetCellText::decidedLevel(null));
    }

    #[Test]
    public function the_header_dates_read_as_portuguese_dates_in_portuguese_time(): void
    {
        $this->assertSame('15/12/2026', EvaluationSheetCellText::date('2026-12-15'));
        $this->assertSame('', EvaluationSheetCellText::date(null));
        // Um texto que não é uma data sai como veio: não se inventa outra.
        $this->assertSame('sem data', EvaluationSheetCellText::date('sem data'));

        // Guardada em UTC, escrita na hora de Portugal — no inverno e no verão.
        $this->assertSame('16/12/2026, 10:30', EvaluationSheetCellText::dateTime('2026-12-16T10:30:00+00:00'));
        $this->assertSame('15/06/2027, 10:00', EvaluationSheetCellText::dateTime('2027-06-15T09:00:00+00:00'));
        $this->assertSame('', EvaluationSheetCellText::dateTime(null));
    }

    #[Test]
    public function the_scale_value_keeps_its_digits_and_only_takes_the_writers_decimal_separator(): void
    {
        $this->assertSame('4,000', EvaluationSheetCellText::scaleValue('4.000', ','));
        $this->assertSame('4.000', EvaluationSheetCellText::scaleValue('4.000'));
        $this->assertSame('', EvaluationSheetCellText::scaleValue(null, ','));
        $this->assertSame('Bom', EvaluationSheetCellText::scaleValue('Bom', ','));
    }

    #[Test]
    public function the_xlsx_writes_the_scale_value_as_a_real_number_with_three_decimals(): void
    {
        // A escala guarda três casas decimais: é assim que o valor chega da base
        // de dados. Inteiro, decimal, zero e ausência — cada um com a sua leitura.
        [$sheet, $coordinates] = $this->scaleValueColumn(['4.000', '13.457', '0.000', null]);
        [$integer, $decimal, $zero, $missing] = $coordinates;

        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell($integer)->getDataType());
        $this->assertSame(4.0, (float) $sheet->getCell($integer)->getValue());

        // Três casas decimais na forma; o separador é o das definições regionais.
        foreach ([$integer, $decimal, $zero] as $coordinate) {
            $this->assertSame('0.000', $sheet->getStyle($coordinate)->getNumberFormat()->getFormatCode());
        }

        // Os dígitos guardados, sem arredondamento nenhum.
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell($decimal)->getDataType());
        $this->assertSame(13.457, (float) $sheet->getCell($decimal)->getValue());

        // Um zero guardado é um zero — e continua a ser um número.
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell($zero)->getDataType());
        $this->assertSame(0.0, (float) $sheet->getCell($zero)->getValue());

        // Sem valor, a célula fica VAZIA: nunca se transforma em zero (§13.3).
        $this->assertSame(DataType::TYPE_NULL, $sheet->getCell($missing)->getDataType());
        $this->assertNull($sheet->getCell($missing)->getValue());
    }

    #[Test]
    public function the_scale_value_cells_can_be_used_in_excel_formulas(): void
    {
        [$sheet, $coordinates] = $this->scaleValueColumn(['4.000', '13.457', '0.000', null]);
        $range = $coordinates[0].':'.$coordinates[3];

        // Soma, média e máximo, calculados pelo motor de fórmulas da folha. A
        // média só conta as três células com valor: a vazia não entra como zero.
        $sheet->setCellValue('Z1', "=SUM({$range})");
        $sheet->setCellValue('Z2', "=AVERAGE({$range})");
        $sheet->setCellValue('Z3', "=MAX({$range})");

        $this->assertEqualsWithDelta(17.457, $sheet->getCell('Z1')->getCalculatedValue(), 1e-9);
        $this->assertEqualsWithDelta(17.457 / 3, $sheet->getCell('Z2')->getCalculatedValue(), 1e-9);
        $this->assertEqualsWithDelta(13.457, $sheet->getCell('Z3')->getCalculatedValue(), 1e-9);
    }

    #[Test]
    public function a_scale_value_that_is_not_a_number_stays_text_as_it_came(): void
    {
        [$sheet, $coordinates] = $this->scaleValueColumn(['Bom', null, null, null]);

        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell($coordinates[0])->getDataType());
        $this->assertSame('Bom', $sheet->getCell($coordinates[0])->getValue());
    }

    /**
     * A folha de um Excel escrito com estes valores na coluna «Valor na escala»,
     * e as coordenadas dessas células, pela ordem dos alunos da amostra.
     *
     * Coordenadas, não objetos `Cell`: a folha só mantém válido o último `Cell`
     * pedido, e guardar vários leria células já desligadas.
     *
     * @param  array{0: ?string, 1: ?string, 2: ?string, 3: ?string}  $values
     * @return array{0: Worksheet, 1: list<string>}
     */
    private function scaleValueColumn(array $values): array
    {
        $sheet = EvaluationSheetSample::sheet(withSelfAssessment: false);

        foreach ($values as $index => $value) {
            $sheet['students'][$index]['overall']['scale_value'] = $value;
        }

        $document = EvaluationSheetDocument::fromLiveSheet(EvaluationSheetSample::schoolClass(), EvaluationSheetSample::period(), $sheet, ClassificationScope::Period);
        $bytes = (new EvaluationSheetXlsxWriter)->write($document);

        $path = tempnam(sys_get_temp_dir(), 'lapis_scale_value_');
        $this->assertIsString($path);
        file_put_contents($path, $bytes);

        try {
            // O livro fica vivo enquanto o teste usa a folha.
            $this->scaleValueBook = (new XlsxReader)->load($path);
        } finally {
            @unlink($path);
        }

        $worksheet = $this->scaleValueBook->getActiveSheet();
        $header = null;

        foreach ($worksheet->getCoordinates() as $coordinate) {
            if ($worksheet->getCell($coordinate)->getValue() === 'Valor na escala') {
                $header = $coordinate;

                break;
            }
        }

        $this->assertNotNull($header, 'O Excel tem de ter a coluna «Valor na escala».');
        [$column, $row] = Coordinate::coordinateFromString($header);

        $coordinates = [];

        foreach (array_keys($values) as $index) {
            $coordinates[] = $column.((int) $row + 1 + $index);
        }

        return [$worksheet, $coordinates];
    }

    // ------------------------------------------------------------ fromLiveSheet e o momento

    #[Test]
    public function the_live_document_still_names_the_final_moment_when_none_is_given(): void
    {
        $live = EvaluationSheetSample::live();

        $this->assertSame('Semestre — 1.º Semestre', $live->momentLabel);
        $this->assertFalse($live->isHistorical);
        $this->assertNull($live->keptAt);
        $this->assertNull($live->effectiveAt);
    }

    #[Test]
    public function the_live_document_can_be_prepared_for_a_given_moment_and_nothing_else_changes(): void
    {
        $period = EvaluationSheetSample::period();
        $sheet = EvaluationSheetSample::sheet(withSelfAssessment: false);

        $final = EvaluationSheetDocument::fromLiveSheet(EvaluationSheetSample::schoolClass(), $period, $sheet, ClassificationScope::Period, SheetMomentKind::Final);
        $interim = EvaluationSheetDocument::fromLiveSheet(EvaluationSheetSample::schoolClass(), $period, $sheet, ClassificationScope::Period, SheetMomentKind::Interim);
        $default = EvaluationSheetDocument::fromLiveSheet(EvaluationSheetSample::schoolClass(), $period, $sheet, ClassificationScope::Period);

        $this->assertEquals($default, $final);
        $this->assertSame('Momento intercalar do 1.º Semestre', $interim->momentLabel);

        // Só o título do momento muda: os números são os mesmos nos dois (§ SheetMomentKind).
        $this->assertSame($final->domains, $interim->domains);
        $this->assertSame($final->students, $interim->students);
        $this->assertSame($final->scopeLabel, $interim->scopeLabel);
        $this->assertSame($final->periodLabel, $interim->periodLabel);
    }

    // ------------------------------------------------------------ fixtures

    private function assertSameAsFixture(string $name, string $actual): void
    {
        $path = self::FIXTURES.$name;

        $this->assertFileExists($path);
        $this->assertSame(
            (string) file_get_contents($path),
            $actual,
            "O ficheiro «{$name}» já não é igual ao que a pauta escrevia antes da extração.",
        );
    }

    /**
     * Cada célula do Excel, com o que o professor vê: valor, tipo, formato,
     * negrito, cor de fundo; mais fusões, painel congelado, filtro e larguras.
     */
    private function fingerprint(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'lapis_characterization_');
        $this->assertIsString($path);
        file_put_contents($path, $bytes);

        try {
            $spreadsheet = (new XlsxReader)->load($path);
        } finally {
            @unlink($path);
        }

        $sheet = $spreadsheet->getActiveSheet();
        $lines = [
            'title='.$sheet->getTitle(),
            'doc-title='.$spreadsheet->getProperties()->getTitle(),
            'doc-description='.$spreadsheet->getProperties()->getDescription(),
            'freeze='.$sheet->getFreezePane(),
            'autofilter='.$sheet->getAutoFilter()->getRange(),
            'merges='.implode(',', array_values($sheet->getMergeCells())),
        ];

        $highest = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        for ($column = 1; $column <= $highest; $column++) {
            $lines[] = 'width '.Coordinate::stringFromColumnIndex($column).'='.$sheet->getColumnDimensionByColumn($column)->getWidth();
        }

        foreach ($sheet->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            $style = $sheet->getStyle($coordinate);

            $lines[] = implode('|', [
                $coordinate,
                $cell->getDataType(),
                json_encode($cell->getValue(), JSON_UNESCAPED_UNICODE),
                $style->getNumberFormat()->getFormatCode(),
                $style->getFont()->getBold() ? 'bold' : 'plain',
                $style->getFill()->getFillType(),
                $style->getFill()->getStartColor()->getRGB(),
            ]);
        }

        $spreadsheet->disconnectWorksheets();

        return implode("\n", $lines)."\n";
    }
}

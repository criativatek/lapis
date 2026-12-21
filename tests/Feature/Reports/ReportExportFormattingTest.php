<?php

namespace Tests\Feature\Reports;

use App\Services\Reporting\Export\DocxRenderer;
use App\Services\Reporting\Export\SectionTables;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * A composição no papel: alinhamento, legendas, fecho e rodapé. Os dados são
 * inventados e não passam pela base de dados.
 */
class ReportExportFormattingTest extends TestCase
{
    #[Test]
    public function only_numeric_columns_are_aligned_right_in_the_pdf(): void
    {
        $this->assertSame([1], SectionTables::numericColumns([
            'headers' => ['Data', 'Faltas', 'Disciplina e aula'],
            'rows' => [['21/09/2026', '1', 'Português: aula 11'], ['19/09/2026', '2', 'Português: aulas 9 e 10']],
        ]));

        $this->assertSame([1, 2, 3], SectionTables::numericColumns([
            'headers' => ['Domínio', 'Média', 'Positivas', 'Aula n.º'],
            'rows' => [['Escrita', '68,8%', '3 / 4', '11–12'], ['Oralidade', '—', '—', '13']],
        ]));

        // Duas colunas ficam à esquerda, e uma coluna só de «—» não é numérica.
        $this->assertSame([], SectionTables::numericColumns(['headers' => ['Aulas', 'N.º'], 'rows' => [['Previstas', '3']]]));
        $this->assertSame([], SectionTables::numericColumns([
            'headers' => ['A', 'B', 'C'],
            'rows' => [['x', '—', '10/09/2026']],
        ]));
    }

    #[Test]
    public function the_pdf_template_puts_the_caption_outside_the_table_and_reserves_room_for_the_page_number(): void
    {
        $html = View::make('reports.document', ['document' => $this->document()])->render();

        $this->assertStringContainsString('<div class="table-caption">Faltas por data</div>', $html);
        $this->assertStringNotContainsString('<caption>', $html);
        $this->assertStringContainsString('#footer { padding-right: 24mm; }', $html);
        $this->assertStringContainsString('<th class="">Disciplina e aula</th>', $html);
        $this->assertStringContainsString('<th class="n">Faltas</th>', $html);
        // Folga entre um número à direita e o texto da coluna seguinte.
        $this->assertStringContainsString('padding-right: 6mm;', $html);
    }

    #[Test]
    public function the_word_file_keeps_the_signature_with_the_end_of_the_last_table(): void
    {
        $bytes = app(DocxRenderer::class)->render($this->document());

        $path = tempnam(sys_get_temp_dir(), 'lapis-test-docx-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));

        $body = (string) $zip->getFromName('word/document.xml');
        $header = (string) $zip->getFromName('word/header1.xml');
        $footer = (string) $zip->getFromName('word/footer1.xml');
        $zip->close();
        unlink($path);

        preg_match_all('/<w:tr>.*?<\/w:tr>/s', $body, $rows);
        $kept = array_map(fn (string $row): bool => str_contains($row, '<w:keepNext'), $rows[0]);

        // Cabeçalho e as duas últimas linhas; a primeira linha pode separar-se.
        $this->assertSame([true, false, true, true], $kept);

        // O timbre não leva caixa e a numeração usa a única paragem de tabulação.
        $this->assertStringNotContainsString('<w:tblBorders>', $header);
        $this->assertSame(1, substr_count($footer, "\t"));
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return [
            'title' => 'Relatório individual',
            'subtitle' => '',
            'draft_note' => null,
            'notices' => [],
            'identity' => ['name' => 'Escola Inventada', 'header_lines' => [], 'footer_note' => null, 'logo' => null],
            'sections' => [[
                'heading' => 'Assiduidade',
                'blocks' => [],
                'tables' => [[
                    'caption' => 'Faltas por data',
                    'headers' => ['Data', 'Faltas', 'Disciplina e aula'],
                    'rows' => [['03/10', '1', 'a'], ['02/10', '1', 'b'], ['01/10', '1', 'c']],
                ]],
            ]],
            'meta' => ['status' => 'draft', 'author' => 'Docente Inventada', 'signature_caption' => 'Docente responsável', 'closing' => null],
        ];
    }
}

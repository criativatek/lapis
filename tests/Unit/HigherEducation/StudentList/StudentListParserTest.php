<?php

namespace Tests\Unit\HigherEducation\StudentList;

use App\Services\HigherEducation\StudentList\ColumnRole;
use App\Services\HigherEducation\StudentList\ListDelimiter;
use App\Services\HigherEducation\StudentList\StudentListParser;
use App\Services\HigherEducation\StudentList\StudentListTooLarge;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentListParserTest extends TestCase
{
    private StudentListParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new StudentListParser;
    }

    public function test_list_one_with_header_in_any_order_is_unambiguous(): void
    {
        $list = $this->parser->parse(FictitiousLists::listOne());

        $this->assertSame(ListDelimiter::Tab, $list->delimiter);
        $this->assertTrue($list->hasHeader);
        $this->assertSame([ColumnRole::Number, ColumnRole::Name, ColumnRole::Ignore], $list->columnRoles);
        $this->assertFalse($list->requiresColumnConfirmation);
        $this->assertCount(6, $list->rows);
        $this->assertSame(2, $list->rows[0]->lineNumber);
        $this->assertSame(['', 'Eva Modelo Rocha', ''], $list->rows[4]->cells);
    }

    public function test_swapped_columns_are_recognised_from_the_header(): void
    {
        $list = $this->parser->parse(FictitiousLists::listTwo());

        $this->assertSame([ColumnRole::Name, ColumnRole::Number, ColumnRole::Ignore], $list->columnRoles);
        $this->assertFalse($list->requiresColumnConfirmation);
        $this->assertSame('00456', $list->numberOf($list->rows[3]));
        $this->assertSame('Ivo Zero Inicial', $list->nameOf($list->rows[3]));
    }

    public function test_headerless_list_proposes_roles_but_always_requires_confirmation(): void
    {
        $list = $this->parser->parse(FictitiousLists::listThree());

        $this->assertFalse($list->hasHeader);
        $this->assertSame([ColumnRole::Name, ColumnRole::Number], $list->columnRoles);
        $this->assertTrue($list->requiresColumnConfirmation);
        $this->assertCount(3, $list->rows);
        $this->assertSame('000321', $list->numberOf($list->rows[1]));
    }

    public function test_confirmed_mapping_removes_the_confirmation_requirement(): void
    {
        $list = $this->parser->parse(FictitiousLists::listThree(), ['name', 'number']);

        $this->assertFalse($list->requiresColumnConfirmation);
        $this->assertSame([ColumnRole::Name, ColumnRole::Number], $list->columnRoles);
        $this->assertSame('C789', $list->numberOf($list->rows[0]));
    }

    public function test_confirmed_mapping_can_override_the_proposal(): void
    {
        $list = $this->parser->parse(FictitiousLists::listThree(), ['number', 'name']);

        $this->assertSame('Rui Sem Titulo', $list->numberOf($list->rows[0]));
        $this->assertSame('C789', $list->nameOf($list->rows[0]));
    }

    public function test_confirmed_mapping_is_validated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse(FictitiousLists::listThree(), ['name', 'name']);
    }

    public function test_confirmed_mapping_must_match_the_column_count(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse(FictitiousLists::listThree(), ['name']);
    }

    public function test_confirmed_mapping_rejects_unknown_roles(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse(FictitiousLists::listThree(), ['name', 'email']);
    }

    public function test_first_row_header_can_be_forced(): void
    {
        $list = $this->parser->parse("Aluno X\t12\nAna Fictícia\t13", null, true);

        $this->assertTrue($list->hasHeader);
        $this->assertCount(1, $list->rows);
    }

    #[DataProvider('delimiters')]
    public function test_detects_the_delimiter(string $text, ListDelimiter $expected): void
    {
        $list = $this->parser->parse($text);

        $this->assertSame($expected, $list->delimiter);
        $this->assertSame([ColumnRole::Number, ColumnRole::Name], $list->columnRoles);
        $this->assertSame('Ana Fictícia', $list->nameOf($list->rows[0]));
    }

    /** @return array<string, array{string, ListDelimiter}> */
    public static function delimiters(): array
    {
        return [
            'tab' => ["Número\tNome\n101\tAna Fictícia", ListDelimiter::Tab],
            'semicolon' => ["Número;Nome\n101;Ana Fictícia", ListDelimiter::Semicolon],
            'comma' => ["Número,Nome\n101,Ana Fictícia", ListDelimiter::Comma],
        ];
    }

    public function test_tab_wins_over_semicolon_and_comma(): void
    {
        $list = $this->parser->parse("Número\tNome\n101\tAna Fictícia;Sousa, Jr");

        $this->assertSame(ListDelimiter::Tab, $list->delimiter);
        $this->assertSame('Ana Fictícia;Sousa, Jr', $list->nameOf($list->rows[0]));
    }

    public function test_tab_wins_when_names_contain_commas(): void
    {
        $list = $this->parser->parse("Número\tNome\n101\tFictícia, Ana");

        $this->assertSame(ListDelimiter::Tab, $list->delimiter);
        $this->assertSame('Fictícia, Ana', $list->nameOf($list->rows[0]));
    }

    public function test_quoted_csv_fields_keep_commas_and_escaped_quotes(): void
    {
        $text = "Número,Nome\n101,\"Fictícia, Ana\"\n102,\"Maria \"\"Mimi\"\" Exemplo\"\n";
        $list = $this->parser->parse($text);

        $this->assertSame(ListDelimiter::Comma, $list->delimiter);
        $this->assertSame('Fictícia, Ana', $list->nameOf($list->rows[0]));
        $this->assertSame('Maria "Mimi" Exemplo', $list->nameOf($list->rows[1]));
        $this->assertCount(2, $list->rows);
    }

    public function test_quoted_field_with_embedded_newline_is_one_row(): void
    {
        $list = $this->parser->parse("Número;Nome\n101;\"Ana\nFictícia\"\n102;Bruno Exemplo");

        $this->assertCount(2, $list->rows);
        $this->assertSame('Ana Fictícia', $list->nameOf($list->rows[0]));
        $this->assertSame(4, $list->rows[1]->lineNumber, 'Linha física do texto colado.');
    }

    public function test_stray_quote_inside_a_field_is_literal(): void
    {
        $list = $this->parser->parse("Número;Nome\n101;Ana 5\" Fictícia\n102;Bruno");

        $this->assertSame('Ana 5" Fictícia', $list->nameOf($list->rows[0]));
        $this->assertCount(2, $list->rows);
    }

    public function test_utf8_bom_and_windows_line_endings(): void
    {
        $list = $this->parser->parse("\xEF\xBB\xBFNúmero\tNome\r\n101\tAna Fictícia\r\n\r\n102\tBruno Exemplo\r\n");

        $this->assertTrue($list->hasHeader);
        $this->assertSame([ColumnRole::Number, ColumnRole::Name], $list->columnRoles);
        $this->assertCount(2, $list->rows);
        $this->assertSame([2, 4], array_map(static fn ($row): int => $row->lineNumber, $list->rows));
    }

    public function test_blank_lines_are_dropped_and_cells_are_trimmed(): void
    {
        $list = $this->parser->parse("Número\tNome\n\n  101  \t  Ana Fictícia \n   \t   \n");

        $this->assertCount(1, $list->rows);
        $this->assertSame('101', $list->numberOf($list->rows[0]));
        $this->assertSame('Ana Fictícia', $list->nameOf($list->rows[0]));
    }

    public function test_non_breaking_spaces_are_trimmed(): void
    {
        $list = $this->parser->parse("Número\tNome\n\u{00A0}101\u{00A0}\tAna Fictícia\u{00A0}");

        $this->assertSame('101', $list->numberOf($list->rows[0]));
        $this->assertSame('Ana Fictícia', $list->nameOf($list->rows[0]));
    }

    public function test_empty_text_returns_an_empty_list(): void
    {
        $list = $this->parser->parse("  \n\r\n \t \n");

        $this->assertTrue($list->isEmpty());
        $this->assertFalse($list->requiresColumnConfirmation);
    }

    public function test_leading_zeros_and_alphanumerics_are_preserved(): void
    {
        $list = $this->parser->parse("Número\tNome\n012\tAna Fictícia\nA123\tBruno Exemplo");

        $this->assertSame('012', $list->numberOf($list->rows[0]));
        $this->assertSame('A123', $list->numberOf($list->rows[1]));
    }

    #[DataProvider('numberHeaders')]
    public function test_number_header_variants(string $header): void
    {
        $list = $this->parser->parse("Nome\t{$header}\nAna Fictícia\t101");

        $this->assertTrue($list->hasHeader, $header);
        $this->assertSame([ColumnRole::Name, ColumnRole::Number], $list->columnRoles, $header);
        $this->assertFalse($list->requiresColumnConfirmation, $header);
    }

    /** @return array<string, array{string}> */
    public static function numberHeaders(): array
    {
        $headers = ['Número', 'número', 'N.º', 'Nº', 'n.o', 'N.º de estudante', 'Número de estudante', 'Id', 'Identificador', 'Matrícula'];

        return array_combine($headers, array_map(static fn (string $header): array => [$header], $headers));
    }

    #[DataProvider('nameHeaders')]
    public function test_name_header_variants(string $header): void
    {
        $list = $this->parser->parse("{$header}\tNúmero\nAna Fictícia\t101");

        $this->assertSame([ColumnRole::Name, ColumnRole::Number], $list->columnRoles, $header);
        $this->assertFalse($list->requiresColumnConfirmation, $header);
    }

    /** @return array<string, array{string}> */
    public static function nameHeaders(): array
    {
        return ['Nome' => ['Nome'], 'Nome completo' => ['Nome completo'], 'Estudante' => ['Estudante'], 'NOME' => ['NOME']];
    }

    public function test_codigo_is_not_a_number_header(): void
    {
        $list = $this->parser->parse("Nome\tCódigo\nAna Fictícia\tUC101");

        $this->assertSame([ColumnRole::Name, ColumnRole::Ignore], $list->columnRoles);
        $this->assertTrue($list->requiresColumnConfirmation, 'Sem coluna de número reconhecida a confirmação é obrigatória.');
    }

    public function test_email_columns_are_always_ignored(): void
    {
        $withHeader = $this->parser->parse("Nome\tE-mail\tNúmero\nAna Fictícia\tana@exemplo.test\t101");
        $headerless = $this->parser->parse("Ana Fictícia\tana@exemplo.test\t2026101\nBruno Exemplo\tbruno@exemplo.test\t2026102");

        $this->assertSame([ColumnRole::Name, ColumnRole::Ignore, ColumnRole::Number], $withHeader->columnRoles);
        $this->assertSame([ColumnRole::Name, ColumnRole::Ignore, ColumnRole::Number], $headerless->columnRoles);
        $this->assertTrue($headerless->requiresColumnConfirmation);
    }

    public function test_duplicated_number_headers_are_ambiguous(): void
    {
        $list = $this->parser->parse("Nome\tNúmero\tId\nAna Fictícia\t101\t5551");

        $this->assertTrue($list->requiresColumnConfirmation);
    }

    public function test_list_without_separator_splits_number_and_name(): void
    {
        $list = $this->parser->parse("2026101 Ana Fictícia\nBruno Exemplo");

        $this->assertSame(ListDelimiter::None, $list->delimiter);
        $this->assertSame('2026101', $list->numberOf($list->rows[0]));
        $this->assertSame('Ana Fictícia', $list->nameOf($list->rows[0]));
        $this->assertSame('', $list->numberOf($list->rows[1]));
        $this->assertSame('Bruno Exemplo', $list->nameOf($list->rows[1]));
        $this->assertTrue($list->requiresColumnConfirmation);
    }

    public function test_legacy_windows_1252_text_is_converted(): void
    {
        $text = mb_convert_encoding("Número;Nome\n101;Ana Fictícia", 'Windows-1252', 'UTF-8');
        $list = $this->parser->parse($text);

        $this->assertSame('Ana Fictícia', $list->nameOf($list->rows[0]));
        $this->assertTrue($list->hasHeader);
    }

    public function test_exactly_500_data_rows_are_accepted_and_501_is_refused(): void
    {
        $this->assertCount(500, $this->parser->parse($this->generate(500))->rows);

        $this->expectException(StudentListTooLarge::class);
        $this->parser->parse($this->generate(501));
    }

    public function test_the_header_row_does_not_count_for_the_limit(): void
    {
        $withoutHeader = $this->parser->parse(implode("\n", array_map(static fn (int $i): string => "A{$i}0\tAluno Ficticio {$i}", range(1, 500))), ['number', 'name']);

        $this->assertCount(500, $withoutHeader->rows);
    }

    public function test_oversized_text_is_refused(): void
    {
        $this->expectException(StudentListTooLarge::class);
        $this->parser->parse(str_repeat('x', StudentListParser::MAX_BYTES + 1));
    }

    public function test_result_serialises_for_the_interface(): void
    {
        $array = $this->parser->parse(FictitiousLists::listThree())->toArray();

        $this->assertSame('tab', $array['delimiter']);
        $this->assertSame(['name', 'number'], $array['column_roles']);
        $this->assertTrue($array['requires_column_confirmation']);
        $this->assertSame(1, $array['rows'][0]['line_number']);
    }

    private function generate(int $count): string
    {
        $lines = ["Número\tNome"];
        for ($index = 1; $index <= $count; $index++) {
            $lines[] = sprintf("%d\tAluno Ficticio %d", 100000 + $index, $index);
        }

        return implode("\n", $lines);
    }
}

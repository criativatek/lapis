<?php

namespace Tests\Unit\HigherEducation\StudentList;

use App\Services\HigherEducation\StudentList\EnrolledStudent;
use App\Services\HigherEducation\StudentList\RowCategory;
use App\Services\HigherEducation\StudentList\StudentListClassifier;
use App\Services\HigherEducation\StudentList\StudentListParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentListScaleTest extends TestCase
{
    /** @return list<array{int}> */
    public static function sizes(): array
    {
        return [[10], [30], [60], [100], [200], [500]];
    }

    #[DataProvider('sizes')]
    public function test_generated_lists_classify_quickly_and_idempotently(int $size): void
    {
        $lines = ["Nome\tNúmero\tEmail"];
        for ($index = 1; $index <= $size; $index++) {
            $lines[] = sprintf("Aluno Ficticio %d Exemplo\t%d\taluno%d@exemplo.test", $index, 2026000 + $index, $index);
        }
        $text = implode("\n", $lines);

        $parser = new StudentListParser;
        $classifier = new StudentListClassifier;

        $start = hrtime(true);
        $list = $parser->parse($text);
        $first = $classifier->classify($list, [], []);
        $enrolled = array_map(static fn ($row): EnrolledStudent => new EnrolledStudent($row->name, $row->number), $first->rows);
        $second = $classifier->classify($list, $enrolled, []);
        $elapsedSeconds = (hrtime(true) - $start) / 1e9;

        $this->assertFalse($list->requiresColumnConfirmation);
        $this->assertCount($size, $list->rows);
        $this->assertSame($size, $first->toEnrollCount);
        $this->assertSame($size, $first->countsByCategory[RowCategory::New->value]);
        $this->assertSame(0, $second->toEnrollCount);
        $this->assertSame($size, $second->countsByCategory[RowCategory::AlreadyEnrolled->value]);
        $this->assertLessThan(5.0, $elapsedSeconds, "Lista de {$size} demorou {$elapsedSeconds}s.");
    }

    public function test_mixed_large_list_has_the_expected_counts(): void
    {
        $lines = ["Número\tNome"];
        for ($index = 1; $index <= 60; $index++) {
            $lines[] = sprintf("%d\tAluno Ficticio %d", 5000 + $index, $index);
        }
        $lines[] = "5001\tAluno Ficticio 1";       // repetição
        $lines[] = "5002\tAlguém Diferente";      // conflito com a linha 3 (ambas)
        $lines[] = "\t";                            // vazia: descartada
        $lines[] = "5999\t";                        // inválida
        $lines[] = "\tAluno Ficticio 7";            // possível duplicado

        $list = (new StudentListParser)->parse(implode("\n", $lines));
        $result = (new StudentListClassifier)->classify($list, [], []);

        $this->assertCount(64, $result->rows);
        $this->assertSame(59, $result->countsByCategory[RowCategory::New->value]);
        $this->assertSame(1, $result->countsByCategory[RowCategory::Repetition->value]);
        $this->assertSame(2, $result->countsByCategory[RowCategory::Conflict->value]);
        $this->assertSame(1, $result->countsByCategory[RowCategory::Invalid->value]);
        $this->assertSame(1, $result->countsByCategory[RowCategory::PossibleDuplicate->value]);
        $this->assertSame(59, $result->toEnrollCount);
        $this->assertSame(1, $result->pendingDecisionCount);
    }
}

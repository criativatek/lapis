<?php

namespace Tests\Unit\Students;

use App\Support\Students\StudentLikeness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StudentLikenessTest extends TestCase
{
    /** @return array<string, array{string, string, string|null}> */
    public static function names(): array
    {
        return [
            'o mesmo nome, com e sem acentos' => ['João  Antão', 'joao antao', StudentLikeness::SAME],
            'a partícula não conta' => ['Rita da Costa', 'Rita Costa', StudentLikeness::SAME],
            'primeiro e último nome' => ['Maria Silva', 'Maria João Santos Silva', StudentLikeness::SIMILAR],
            'só o primeiro nome' => ['Tomás', 'Tomás Pereira', StudentLikeness::SIMILAR],
            'apelido abreviado' => ['Maria S.', 'Maria Santos', StudentLikeness::SIMILAR],
            'iniciais com pontos' => ['M. J. S.', 'Maria João Silva', StudentLikeness::SIMILAR],
            'iniciais juntas' => ['MS', 'Maria João Silva', StudentLikeness::SIMILAR],
            'uma gralha' => ['Beatriz Moreira', 'Beatris Moreira', StudentLikeness::SIMILAR],
            'apelidos diferentes' => ['Maria Silva', 'Maria Costa', null],
            'primeiros nomes diferentes' => ['Rui Silva', 'Ana Silva', null],
            'nomes curtos parecidos' => ['Ana Dias', 'Ava Dias', null],
            'iniciais de outra pessoa' => ['R. S.', 'Maria Silva', null],
            'uma só letra' => ['M', 'J', null],
            'sem nome' => ['', 'Maria Silva', null],
        ];
    }

    #[DataProvider('names')]
    public function test_compares_names_in_both_directions(string $a, string $b, ?string $expected): void
    {
        $this->assertSame($expected, StudentLikeness::compare($a, $b));
        $this->assertSame($expected, StudentLikeness::compare($b, $a));
    }

    public function test_the_process_number_decides_over_the_name(): void
    {
        $this->assertSame(StudentLikeness::SAME, StudentLikeness::compare('M. S.', 'Outro Nome', '0123', ' 0123 '));
        $this->assertNull(StudentLikeness::compare('Maria Silva', 'Maria Silva', '0123', '123'));
        $this->assertSame(StudentLikeness::SAME, StudentLikeness::compare('Maria Silva', 'Maria Silva', '0123', null));
    }

    public function test_homonyms_with_different_birth_dates_are_two_people(): void
    {
        $this->assertNull(StudentLikeness::compare('Maria Silva', 'Maria Silva', null, null, '2014-01-01', '2014-01-02'));
        $this->assertSame(StudentLikeness::SAME, StudentLikeness::compare('Maria Silva', 'Maria Silva', null, null, '2014-01-01', null));
    }
}

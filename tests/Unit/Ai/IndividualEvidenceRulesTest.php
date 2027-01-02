<?php

namespace Tests\Unit\Ai;

use App\Models\InstrumentItem;
use App\Services\Progress\Ai\Results\BuildResultsEvidence;
use App\Services\Progress\Ai\Results\EvidenceSufficiency;
use App\Services\Progress\Ai\Results\LearningDesignation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

class IndividualEvidenceRulesTest extends TestCase
{
    /** @return array<string, array{list<array{string, bool|null}>, bool, string}> */
    public static function sufficiencyCases(): array
    {
        return [
            'um dia' => [[['2026-10-01', false], ['2026-10-01', false]], false, EvidenceSufficiency::LIMITED],
            'dois dias, mesmo lado' => [[['2026-10-01', true], ['2026-11-01', true]], false, EvidenceSufficiency::CONSISTENT],
            'dois dias, lados diferentes' => [[['2026-10-01', true], ['2026-11-01', false]], false, EvidenceSufficiency::TO_CONFIRM],
            'por avaliar' => [[['2026-10-01', false], ['2026-11-01', false]], true, EvidenceSufficiency::TO_CONFIRM],
            'sem nível' => [[['2026-10-01', null], ['2026-11-01', null]], false, EvidenceSufficiency::TO_CONFIRM],
        ];
    }

    /** @param  list<array{string, bool|null}>  $occasions */
    #[Test]
    #[DataProvider('sufficiencyCases')]
    public function sufficiency_counts_days_and_the_side_of_the_positive_level(array $occasions, bool $unmarked, string $level): void
    {
        $read = EvidenceSufficiency::of(array_map(fn (array $occasion): array => ['date' => $occasion[0], 'negative' => $occasion[1]], $occasions), $unmarked);

        $this->assertSame($level, $read['level']);
    }

    /** @return array<string, array{string, string|null, bool, string|null}> */
    public static function designations(): array
    {
        return [
            'conteúdo' => ['Equações do 1.º grau', null, false, 'Equações do 1.º grau'],
            'grupo com conteúdo' => ['Grupo II – A célula', null, false, 'Grupo II – A célula'],
            'igual ao código' => ['EX1', null, false, null],
            'igual ao grupo' => ['Leitura', 'Leitura', false, null],
            'item numerado' => ['Item 1', null, false, null],
            'grupo numerado' => ['Grupo III', null, false, null],
            'pergunta importada' => ['Qual é a capital de Portugal?', null, true, null],
            'substituída pelo professor' => ['Capitais europeias', null, true, 'Capitais europeias'],
            'pergunta escrita pelo professor' => ['O que é um polígono?', null, false, 'O que é um polígono?'],
            'total' => ['Resultado global', null, false, null],
        ];
    }

    #[Test]
    #[DataProvider('designations')]
    public function only_a_designation_of_content_is_read_as_a_learning(string $label, ?string $group, bool $imported, ?string $expected): void
    {
        $item = (new InstrumentItem)->forceFill(['code' => 'EX1', 'label' => $label]);

        $this->assertSame($expected, LearningDesignation::of($item, $group, $imported));
    }

    #[Test]
    public function above_the_ceiling_the_most_recent_elements_go_never_the_extremes(): void
    {
        $learnings = array_map(fn (int $number): array => [
            'key' => 'k'.$number,
            'name' => 'Conteúdo '.$number,
            'element' => 'e'.$number,
            'element_number' => $number,
            'element_title' => 'Elemento',
            'same_name_elsewhere' => false,
            'domain_ids' => [],
            // Lowest and highest values sit on the oldest elements.
            'value' => $number === 1 ? '0' : ($number === 2 ? '100' : '50'),
            'questions' => 1,
        ], range(1, 35));
        $facts = [];
        $references = [];
        $arguments = [&$facts, &$references, $learnings, [], [], [], null];

        [$sent, , $cuts] = (new ReflectionMethod(BuildResultsEvidence::class, 'addLearnings'))
            ->invokeArgs(app(BuildResultsEvidence::class), $arguments);

        $this->assertSame(array_map(fn (int $number): string => 'k'.$number, range(6, 35)), $sent);
        $this->assertCount(BuildResultsEvidence::MAX_LEARNINGS, $facts);
        $this->assertStringContainsString('as restantes ficam de fora', implode(' ', $cuts));
    }
}

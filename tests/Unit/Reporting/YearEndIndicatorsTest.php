<?php

namespace Tests\Unit\Reporting;

use App\Services\Reporting\Narrative\Absence;
use App\Services\Reporting\Narrative\Scope;
use App\Services\Reporting\Sections\YearEnd\YearEndWriting as Writing;
use App\Services\Reporting\YearEnd\YearEndIndicators;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * O indicador anual e a comparação entre domínios, sobre arrays sintéticos: nada se lê de uma base.
 */
class YearEndIndicatorsTest extends TestCase
{
    /** @param array<string, string|null> $domains nome → valor */
    private function student(int $id, ?string $value, array $domains = [], array $units = []): array
    {
        return [
            'enrollment_id' => $id,
            'value' => $value,
            'units' => $units,
            'domains' => array_map(fn (string $name, ?string $domainValue): array => ['name' => $name, 'value' => $domainValue], array_keys($domains), array_values($domains)),
        ];
    }

    #[Test]
    public function the_mean_is_arithmetic_over_the_students_with_a_value_and_missing_is_never_zero(): void
    {
        $result = YearEndIndicators::for([
            $this->student(1, '60.00'),
            $this->student(2, '70.25'),
            $this->student(3, null),
            $this->student(4, '80.00'),
        ], [], withoutReading: 2);

        $this->assertSame('70.0833333333', $result['mean']);
        $this->assertSame([3, 1, 2], [$result['considered'], $result['without_value'], $result['without_reading']]);
        $this->assertTrue($result['comparable']);
    }

    #[Test]
    public function a_student_counts_once_and_partial_results_are_students_with_a_unit_without_result(): void
    {
        $result = YearEndIndicators::for([
            $this->student(1, '50', units: [['value' => '50'], ['value' => null]]),
            $this->student(2, '70', units: [['value' => null], ['value' => null]]),
            $this->student(3, '90', units: [['value' => '90'], ['value' => '90']]),
        ], []);

        $this->assertSame(2, $result['partial']);
        $this->assertSame('70.0000000000', $result['mean']);
        $this->assertSame(3, $result['considered']);
    }

    #[Test]
    public function without_any_value_there_is_no_mean(): void
    {
        $result = YearEndIndicators::for([$this->student(1, null), $this->student(2, null)], []);

        $this->assertNull($result['mean']);
        $this->assertSame([0, 2], [$result['considered'], $result['without_value']]);
        $this->assertSame([], Writing::indicatorRows($result));
        $this->assertStringContainsString('não há média a apresentar', (string) Writing::indicatorSentence($result));
    }

    #[Test]
    public function values_outside_a_percentage_are_not_comparable_and_are_not_averaged(): void
    {
        foreach (['101', '-3', '4,5', 'Bom', '1e2'] as $value) {
            $result = YearEndIndicators::for([$this->student(1, '50'), $this->student(2, $value)], []);

            $this->assertFalse($result['comparable'], $value);
            $this->assertNull($result['mean'], $value);
            $this->assertStringContainsString('não é apresentada', (string) Writing::indicatorSentence($result));
        }
    }

    #[Test]
    public function domains_carry_their_own_mean_and_coverage(): void
    {
        $result = YearEndIndicators::for([
            $this->student(1, '60', ['A' => '80', 'B' => null]),
            $this->student(2, '60', ['A' => '60', 'B' => '50']),
            $this->student(3, '60', ['A' => null, 'B' => '70']),
        ], [['name' => 'A'], ['name' => 'B'], ['name' => 'C']]);

        $this->assertSame(['A', '70.0000000000', 2, 1], array_values(array_intersect_key($result['domains'][0], array_flip(['name', 'mean', 'with', 'without']))));
        $this->assertSame(['B', '60.0000000000', 2, 1], array_values(array_intersect_key($result['domains'][1], array_flip(['name', 'mean', 'with', 'without']))));
        $this->assertSame([null, 0, 3], [$result['domains'][2]['mean'], $result['domains'][2]['with'], $result['domains'][2]['without']]);
        $this->assertFalse($result['domains_same_students']);
    }

    #[Test]
    public function the_same_count_of_students_is_not_the_same_set_of_students(): void
    {
        $same = YearEndIndicators::for([
            $this->student(1, '60', ['A' => '80', 'B' => '60']),
            $this->student(2, '60', ['A' => '70', 'B' => '50']),
            $this->student(3, '60', ['A' => null, 'B' => null]),
        ], [['name' => 'A'], ['name' => 'B']]);

        $different = YearEndIndicators::for([
            $this->student(1, '60', ['A' => '80', 'B' => null]),
            $this->student(2, '60', ['A' => '70', 'B' => '50']),
            $this->student(3, '60', ['A' => null, 'B' => '70']),
        ], [['name' => 'A'], ['name' => 'B']]);

        $this->assertTrue($same['domains_same_students']);
        $this->assertSame([2, 2], [$different['domains'][0]['with'], $different['domains'][1]['with']]);
        $this->assertFalse($different['domains_same_students']);
    }

    #[Test]
    public function a_categorical_sentence_needs_the_same_students_and_a_unique_extreme(): void
    {
        $domains = fn (array $means, bool $same = true): array => [
            'domains_same_students' => $same,
            'domains' => array_map(fn (string $name, ?string $mean): array => ['name' => $name, 'mean' => $mean, 'with' => $mean === null ? 0 : 4, 'without' => 0], array_keys($means), array_values($means)),
        ];

        $this->assertStringContainsString('mais elevada é a de «A», com 80%; a mais baixa é a de «C», com 50%', (string) Writing::domainSentence($domains(['A' => '80', 'B' => '60', 'C' => '50'])));
        // Empate no máximo: só se diz o mínimo.
        $tied = (string) Writing::domainSentence($domains(['A' => '80', 'B' => '80', 'C' => '50']));
        $this->assertStringNotContainsString('mais elevada', $tied);
        $this->assertStringContainsString('mais baixa é a de «C»', $tied);
        // Todos iguais: nada.
        $this->assertNull(Writing::domainSentence($domains(['A' => '70', 'B' => '70'])));
        // Conjuntos diferentes: nenhuma ordem.
        $this->assertSame('Os domínios têm resultado para conjuntos diferentes de alunos; por isso não se estabelece uma ordem entre eles.', Writing::domainSentence($domains(['A' => '80', 'B' => '50'], same: false)));
        // Um só domínio: nada a comparar.
        $this->assertNull(Writing::domainSentence($domains(['A' => '80'])));
    }

    // ------------------------------------------------ alterações posteriores

    #[Test]
    public function the_later_change_wordings_follow_the_nature(): void
    {
        $atClosing = ['decision' => ['status' => 'proposed', 'level' => null, 'value' => null], 'proposal' => '3', 'level' => ['code' => '3', 'label' => 'Suficiente']];
        $current = ['status' => 'confirmed', 'level' => ['code' => '4', 'label' => 'Bom'], 'value' => '4'];
        $consulted = new DateTimeImmutable('2027-06-30');
        $wording = fn (string $nature, ?array $closing = null): string => Writing::studentLaterChange(['nature' => $nature, 'date' => '2027-06-23', 'at_closing' => $closing ?? $atClosing, 'current' => $current], 'level', $consulted);

        $this->assertStringContainsString('foi confirmada pelo professor a 23/06/2027: Bom.', $wording('confirmed'));
        $this->assertStringContainsString('foi confirmada pelo professor a 23/06/2027 com alteração da proposta (Suficiente → Bom).', $wording('confirmed_changed'));
        $decided = [...$atClosing, 'decision' => ['status' => 'confirmed', 'level' => ['code' => '3', 'label' => 'Suficiente'], 'value' => '3']];
        $this->assertStringContainsString('foi alterada pelo professor a 23/06/2027 (Suficiente → Bom).', $wording('changed', $decided));
        $this->assertStringContainsString('foi retificada a 23/06/2027 (Suficiente → Bom).', $wording('rectified'));

        $this->assertSame(['Confirmada', 'Confirmada com alteração da proposta', 'Alterada', 'Retificada'], array_map(Writing::laterChangeLabel(...), ['confirmed', 'confirmed_changed', 'changed', 'rectified']));
        $this->assertSame('Por confirmar (proposta: Suficiente)', Writing::laterAtClosing(['at_closing' => $atClosing], 'level'));
        $this->assertSame('Suficiente', Writing::laterAtClosing(['at_closing' => $decided], 'level'));
    }

    #[Test]
    public function the_class_counts_later_changes_per_nature_without_names(): void
    {
        $changes = array_map(fn (string $nature, string $name): array => ['nature' => $nature, 'name' => $name], ['confirmed', 'confirmed', 'confirmed_changed', 'changed', 'rectified', 'rectified'], ['Ana', 'Rui', 'Eva', 'Teo', 'Lia', 'Max']);

        $sentence = (string) Writing::classLaterChanges($changes, new DateTimeImmutable('2027-06-30'));

        $this->assertStringContainsString('Depois do encerramento, duas classificações foram confirmadas, uma classificação foi confirmada com alteração da proposta, uma classificação foi alterada e duas classificações foram retificadas;', $sentence);
        foreach (['Ana', 'Rui', 'Eva', 'Teo', 'Lia', 'Max'] as $name) {
            $this->assertStringNotContainsString($name, $sentence);
        }
    }

    // ------------------------------------------------------------ janelas

    #[Test]
    public function the_absence_sentences_name_the_window_they_are_given(): void
    {
        $this->assertSame('Não foram encontrados registos relativos ao período analisado.', Absence::noRecords());
        $this->assertSame('Não foram encontrados registos relativos ao ano letivo.', Absence::noRecords(window: Scope::ACADEMIC_YEAR));
        $this->assertSame('Não existem aulas lecionadas no 2.º Semestre.', Absence::noAttendance('2.º Semestre'));
        $this->assertSame('Não foram registadas intervenções no período analisado.', Absence::noInterventions());
        $this->assertStringContainsString('no ano letivo', Absence::noData('aulas', Scope::ACADEMIC_YEAR));
        $this->assertSame('1 aluno não tem ainda resultado apurado no 2.º Semestre, pelo que não entra nas médias apresentadas.', Absence::studentsWithoutResult(1, '2.º Semestre'));
    }
}

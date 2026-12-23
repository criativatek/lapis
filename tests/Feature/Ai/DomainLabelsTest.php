<?php

namespace Tests\Feature\Ai;

use App\Support\Privacy\DomainLabels;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A regra única dos nomes de domínio enviados à IA. Só nomes fictícios. */
class DomainLabelsTest extends TestCase
{
    #[Test]
    public function common_pedagogical_designations_travel_as_they_are(): void
    {
        $labels = DomainLabels::forNames(['Leitura', 'Escrita', 'Oralidade', 'Resolução de problemas', 'Cálculo mental']);

        foreach (['Leitura', 'Escrita', 'Oralidade', 'Resolução de problemas', 'Cálculo mental'] as $name) {
            $this->assertSame($name, $labels->label($name));
        }
    }

    #[Test]
    public function the_comparison_ignores_case_accents_and_spacing(): void
    {
        $labels = new DomainLabels;

        $this->assertSame('calculo mental', $labels->label('calculo   mental'));
        $this->assertSame('LEITURA', $labels->label('LEITURA'));
        $this->assertSame('educacao literaria', $labels->label('educacao literaria'));
    }

    #[Test]
    public function anything_else_becomes_a_numbered_neutral_reference_with_no_trace_of_why(): void
    {
        $labels = DomainLabels::forNames(['Dislexia – Rui', 'Leitura', 'Apoio psicopedagógico', 'Escrita criativa']);

        $this->assertSame('Domínio 1', $labels->label('Dislexia – Rui'));
        $this->assertSame('Leitura', $labels->label('Leitura'));
        $this->assertSame('Domínio 2', $labels->label('Apoio psicopedagógico'));
        // Um nome inócuo mas fora da lista é tratado como um sensível: não se distingue.
        $this->assertSame('Domínio 3', $labels->label('Escrita criativa'));
        // Estável dentro do pedido, e sem maiúsculas ou acentos a separar o mesmo nome.
        $this->assertSame('Domínio 4', $labels->label('Outro nome'));
        $this->assertSame('Domínio 1', $labels->label('Dislexia – Rui'));
    }

    #[Test]
    public function two_requests_differing_only_in_an_excluded_name_get_the_same_references(): void
    {
        $one = DomainLabels::forNames(['NEE – medidas adicionais', 'Leitura', 'Plano de acompanhamento']);
        $two = DomainLabels::forNames(['Tutoria', 'Leitura', 'Projeto']);

        foreach ([['NEE – medidas adicionais', 'Tutoria'], ['Plano de acompanhamento', 'Projeto']] as [$a, $b]) {
            $this->assertSame($one->label($a), $two->label($b));
        }
    }

    /**
     * The order of the domains in a request does not depend on their names: a
     * hidden name's alphabetical position would say something about it.
     */
    #[Test]
    public function the_stable_order_goes_by_id_and_ignores_the_names(): void
    {
        $rows = [
            ['domain_id' => 30, 'label' => 'Apoio psicopedagógico'],
            ['domain_id' => 10, 'label' => 'Zoologia'],
            ['label' => 'Sem identificador'],
            ['domain_id' => 20, 'label' => 'Música'],
        ];

        $this->assertSame([10, 20, 30, null], array_map(
            fn (array $row): ?int => $row['domain_id'] ?? null,
            DomainLabels::inStableOrder($rows),
        ));

        $renamed = $rows;
        $renamed[0]['label'] = 'Escrita criativa';

        $this->assertSame(
            array_map(fn (array $row): ?int => $row['domain_id'] ?? null, DomainLabels::inStableOrder($rows)),
            array_map(fn (array $row): ?int => $row['domain_id'] ?? null, DomainLabels::inStableOrder($renamed)),
        );
    }
}

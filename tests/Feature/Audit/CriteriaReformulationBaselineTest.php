<?php

namespace Tests\Feature\Audit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\CriteriaReformulationFixture;
use Tests\TestCase;

/**
 * AUDITORIA — linha de base: o cenário fictício e os números de partida.
 */
class CriteriaReformulationBaselineTest extends TestCase
{
    use CriteriaReformulationFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();
    }

    #[Test]
    public function s00_the_fixture_has_five_domains_five_tests_and_period_results(): void
    {
        $results = $this->periodResults();
        $elements = [];
        foreach ($this->tests as $title => $instrument) {
            $elements[$title] = $this->elementClassifications($instrument);
        }

        $this->record('S00-baseline', ['period' => $results, 'elements' => $elements, 'allocations' => $this->allocationsDump()]);

        $this->assertCount(4, $results);
        $this->assertCount(5, $results[1]['domains']);
        $this->assertNotNull($results[1]['global']);
        // O aluno 4 entrou depois do T1 e do T2: o elemento não lhe diz respeito (nunca zero).
        $this->assertNull($elements['T1'][4]);
        $this->assertNotNull($elements['T5'][4]);
    }
}

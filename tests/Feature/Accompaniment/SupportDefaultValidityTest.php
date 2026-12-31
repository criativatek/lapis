<?php

namespace Tests\Feature\Accompaniment;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A vigência proposta a um apoio NOVO. Sem ano letivo — quem só acompanha alunos, sem turmas —, o
 * apoio vale desde hoje: «sem limite» fazia o Diário pedir logo sessões das semanas anteriores à
 * adesão. Com ano letivo, a proposta de sempre (DefaultValidity::forYear).
 *
 * SÓ DADOS FICTÍCIOS.
 */
class SupportDefaultValidityTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    #[Test]
    public function without_a_school_year_a_new_support_starts_today(): void
    {
        $this->freezeToday('2027-01-01');
        $this->withoutVite();
        [$teacher, $organization] = $this->personalAccount('Professora Fictícia Sem Turmas');

        $this->actAs($teacher, $organization)->get('/acompanhamento/horarios')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('defaultValidity.starts_on', '2027-01-01')
                ->where('defaultValidity.ends_on', ''));
    }

    #[Test]
    public function with_a_school_year_the_proposal_is_the_years(): void
    {
        $this->freezeToday('2026-10-15');
        $this->withoutVite();
        [$teacher, $organization] = $this->personalAccount('Professora Fictícia Com Turma');
        $this->makeClass($organization, '7.º A', [$teacher->id => 'owner']);

        $this->actAs($teacher, $organization)->get('/acompanhamento/horarios')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('defaultValidity.starts_on', '2026-10-15')
                ->where('defaultValidity.ends_on', '2027-06-30'));
    }
}

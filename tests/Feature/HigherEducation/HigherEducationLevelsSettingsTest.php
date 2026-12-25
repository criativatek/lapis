<?php

namespace Tests\Feature\HigherEducation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/** Configurações › Níveis de ensino: só com a capacidade, e preserva o contexto de origem. */
class HigherEducationLevelsSettingsTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    #[Test]
    public function with_the_capability_the_page_opens_and_keeps_the_context_it_came_from(): void
    {
        $this->higherUnit(0);

        foreach (['higher' => true, 'school' => false] as $context => $active) {
            $this->heAct()->get('/settings/education-levels', ['X-Lapis-Context' => $context])->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('settings/EducationLevels')->where('higherEducation.active', $active));
        }
    }

    #[Test]
    public function without_the_capability_the_page_is_closed(): void
    {
        $this->withoutVite();
        [$teacher, $organization] = $this->personalAccount('Docente Fictícia Só Escola');
        $this->actAs($teacher, $organization);

        $this->get('/settings/education-levels')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable'));
    }
}

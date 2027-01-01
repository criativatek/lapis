<?php

namespace Tests\Feature\TeachingLevels;

use App\Models\TeachingLevels;
use App\Support\Navigation\HigherEducationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

class TeachingEntryTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private const SESSION = HigherEducationContext::LAST_CONTEXT_SESSION_KEY;

    private function prefer(?TeachingLevels $levels, bool $enabled = true): void
    {
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => $enabled]);
        $this->higherUnit(0);
        // Montar a UC deixou a sessão no superior: cada ensaio começa numa sessão nova.
        session()->forget(self::SESSION);
        $this->heTeacher->forceFill(['teaching_levels' => $levels])->save();
    }

    public function test_with_the_key_off_the_dashboard_is_the_school_one_whatever_is_stored(): void
    {
        $this->prefer(TeachingLevels::Higher, enabled: false);

        $this->heAct()->get('/dashboard')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('teachingLevels'));
        $this->assertNull($this->heTeacher->refresh()->last_teaching_context);
    }

    public function test_higher_only_enters_the_higher_dashboard_and_can_still_go_to_school(): void
    {
        $this->prefer(TeachingLevels::Higher);

        $this->heAct()->get('/dashboard')->assertRedirect(route('higher-education.index'));
        $this->heAct()->post('/academic-years/contexto/escola')->assertRedirect(route('dashboard'));
        $this->heAct()->get('/dashboard')->assertOk();
    }

    public function test_school_only_and_undefined_get_nothing_new(): void
    {
        foreach ([TeachingLevels::School, null] as $levels) {
            $this->prefer($levels);
            $this->heAct()->get('/dashboard')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('teachingLevels.switcher', false));
        }
    }

    public function test_both_is_asked_where_to_start_and_then_the_last_context_is_kept(): void
    {
        $this->prefer(TeachingLevels::Both);

        $this->heAct()->get('/dashboard')->assertRedirect(route('teaching-levels.start'));
        $this->heAct()->get('/primeiro-acesso/onde-comecar')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/TeachingStart'));
        // Ver o ecrã sem escolher não conta como escolha: volta a ser perguntado.
        $this->assertNull($this->heTeacher->refresh()->last_teaching_context);
        $this->heAct()->get('/dashboard')->assertRedirect(route('teaching-levels.start'));

        $this->heAct()->get('/superior')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('teachingLevels.switcher', true));
        $this->assertSame('higher', $this->heTeacher->refresh()->last_teaching_context);

        // Sessão nova (outro dia): entra no último contexto.
        session()->forget(self::SESSION);
        $this->heAct()->get('/dashboard')->assertRedirect(route('higher-education.index'));

        $this->heAct()->post('/academic-years/contexto/escola');
        $this->heAct()->get('/dashboard')->assertOk();
        $this->assertSame('school', $this->heTeacher->refresh()->last_teaching_context);
    }

    public function test_without_access_to_higher_education_nobody_is_redirected(): void
    {
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true]);
        [$teacher, $organization] = $this->personalAccount('Docente Fictícia Sem Acesso');
        $teacher->forceFill(['teaching_levels' => TeachingLevels::Higher])->save();
        $this->actAs($teacher, $organization);

        $this->get('/dashboard')->assertOk();
    }
}

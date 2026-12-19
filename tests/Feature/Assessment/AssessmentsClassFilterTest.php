<?php

namespace Tests\Feature\Assessment;

use App\Models\InstrumentStatus;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Dashboard\Concerns\BuildsDashboardFixtures;
use Tests\TestCase;

/**
 * O filtro de leitura por turma da lista de elementos (`?turma=<ulid>`), o destino dos cartões do Painel:
 * só restringe o que o professor já vê e nunca revela uma turma que ele não leciona. SÓ DADOS FICTÍCIOS.
 */
class AssessmentsClassFilterTest extends TestCase
{
    use BuildsDashboardFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDashboardFixtures();
    }

    /** @return list<string> */
    private function titles(string $query = ''): array
    {
        $titles = [];
        $this->asTeacher()->get('/assessments'.$query)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$titles): void {
            $titles = array_column($page->toArray()['props']['assessments'], 'title');
            sort($titles);
        });

        return $titles;
    }

    #[Test]
    public function the_filter_keeps_only_the_elements_of_one_class_the_teacher_teaches(): void
    {
        $other = $this->anotherClass('8.º B');
        $this->instrumentFor($this->schoolClass, 'Ficha do 7.º A', '2026-10-20', InstrumentStatus::InCorrection);
        $this->instrumentFor($other, 'Ficha do 8.º B', '2026-10-21', InstrumentStatus::Prepared);

        $this->assertSame(['Ficha do 7.º A', 'Ficha do 8.º B'], $this->titles());
        $this->assertSame(['Ficha do 7.º A'], $this->titles('?turma='.$this->schoolClass->ulid));
        $this->assertSame(['Ficha do 8.º B'], $this->titles('?turma='.$other->ulid));
        // Combina com o estado, como a ação «Corrigir» do cartão.
        $this->assertSame(['Ficha do 7.º A'], $this->titles('?turma='.$this->schoolClass->ulid.'&status=in_correction'));
        $this->assertSame([], $this->titles('?turma='.$other->ulid.'&status=in_correction'));
    }

    #[Test]
    public function the_filter_tells_the_page_which_class_it_is_and_ignores_what_the_teacher_does_not_teach(): void
    {
        $this->instrumentFor($this->schoolClass, 'Ficha do 7.º A', '2026-10-20', InstrumentStatus::InCorrection);
        $stranger = User::factory()->create();
        $foreign = $this->inTenant($stranger->personalOrganization(), fn () => SchoolClass::factory()->recycle($stranger->personalOrganization())->create(['label' => 'Turma alheia']));

        $this->asTeacher()->get('/assessments?turma='.$this->schoolClass->ulid)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.class', ['ulid' => $this->schoolClass->ulid, 'label' => '7.º A']));

        // Uma turma alheia, ou um valor que não é um identificador, não filtra nem revela nada.
        foreach ([$foreign->ulid, 'nao-e-um-ulid', str_repeat('0', 26)] as $value) {
            $this->asTeacher()->get('/assessments?turma='.$value)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.class', null)
                ->has('assessments', 1));
        }
    }
}

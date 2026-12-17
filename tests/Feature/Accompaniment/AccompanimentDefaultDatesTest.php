<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\SchoolClass;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * As datas que «Criar acompanhamento» propõe (0.283.0): do primeiro ao último dia do ano letivo
 * configurado — o da turma escolhida ou o do contexto —, editáveis, com o fim opcional.
 */
class AccompanimentDefaultDatesTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
    }

    #[Test]
    public function the_form_proposes_the_first_and_last_day_of_the_current_academic_year(): void
    {
        [$owner, $personal] = $this->personalAccount();
        $this->makeClass($personal, '7.º A', [$owner->id => 'owner']);

        $this->actAs($owner, $personal)->get('/acompanhamento/novo')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('defaultDates.starts_on', '2026-09-14')
                ->where('defaultDates.ends_on', '2027-06-30')
                ->where('defaultDates.label', '2026/2027')
                ->where('today', '2026-10-15'));
    }

    #[Test]
    public function choosing_a_class_proposes_the_dates_of_that_class_academic_year(): void
    {
        [$owner, $personal] = $this->personalAccount();
        $this->makeClass($personal, '7.º A', [$owner->id => 'owner']);

        $previous = $this->inTenant($personal, function () use ($personal, $owner): SchoolClass {
            $year = AcademicYear::factory()->recycle($personal)->create([
                'label' => '2025/2026', 'starts_on' => '2025-09-15', 'ends_on' => '2026-06-30',
            ]);
            $class = SchoolClass::factory()->recycle($personal)->create([
                'academic_year_id' => $year->getKey(),
                'subject_id' => Subject::factory()->recycle($personal)->create()->getKey(),
                'label' => '6.º A',
            ]);
            $class->teachers()->attach($owner->id, ['role' => 'owner']);

            return $class;
        });

        $this->actAs($owner, $personal)->get('/acompanhamento/novo?turma='.$previous->ulid)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('defaultDates.starts_on', '2025-09-15')
                ->where('defaultDates.ends_on', '2026-06-30')
                ->where('defaultDates.label', '2025/2026'));
    }

    #[Test]
    public function without_an_academic_year_nothing_is_proposed(): void
    {
        [$owner, $personal] = $this->personalAccount();

        $this->actAs($owner, $personal)->get('/acompanhamento/novo')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('defaultDates', null));
    }

    #[Test]
    public function the_proposed_dates_are_editable_and_the_end_may_be_left_empty(): void
    {
        [$owner, $personal] = $this->personalAccount();
        $class = $this->makeClass($personal, '7.º A', [$owner->id => 'owner']);
        $student = $this->enrolled($personal, $class, 'Aluno Fictício Datas', number: 3);

        $this->actAs($owner, $personal)->post('/acompanhamento', [
            'mode' => 'existing',
            'student' => $student->ulid,
            'responsibilities' => ['tutoring'],
            'starts_on' => '2026-09-14',
            'ends_on' => '',
        ])->assertRedirect('/acompanhamento/alunos');

        $accompaniment = $this->inTenant($personal, fn () => Accompaniment::query()->sole());

        $this->assertSame('2026-09-14', $accompaniment->starts_on->toDateString());
        $this->assertNull($accompaniment->ends_on);
    }
}

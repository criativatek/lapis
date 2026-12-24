<?php

namespace Tests\Feature\Classes;

use App\Models\ClassificationStatus;
use App\Models\InstrumentStatus;
use App\Services\Classes\ClassRightNow;
use App\Services\Dashboard\ItemState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Dashboard\Concerns\BuildsDashboardFixtures;
use Tests\TestCase;

/** «Agora nesta turma»: só o que é desta turma, só trabalho provado, sem nomes. */
class ClassRightNowTest extends TestCase
{
    use BuildsDashboardFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDashboardFixtures();
    }

    #[Test]
    public function it_reads_todays_lessons_and_pending_work_of_this_class_only_without_student_names(): void
    {
        $other = $this->anotherClass('9.º C');
        $ana = $this->enroll('Ana Costa');
        $this->lessonFor($this->schoolClass, '2026-10-26 08:30:00', 90);
        $this->lessonFor($this->schoolClass, '2026-10-23 10:00:00');
        $this->lessonFor($other, '2026-10-26 10:20:00', 90);
        $correction = $this->instrumentFor($this->schoolClass, 'Ficha de leitura', '2026-10-20', InstrumentStatus::InCorrection);
        $this->classificationFor($ana, ClassificationStatus::Proposed);

        $rightNow = $this->within(fn () => app(ClassRightNow::class)->for($this->schoolClass, $this->teacher));

        $this->assertSame([['08:30', ItemState::PENDING]], array_map(fn (array $lesson): array => [$lesson['start_time'], $lesson['state']], $rightNow['lessons']));
        // A aula de hoje está na lista; só a de sexta conta como «anterior sem sumário».
        $this->assertSame(1, $rightNow['summaries']['count']);
        $this->assertStringContainsString('week=2026-10-19', $rightNow['summaries']['href']);
        $this->assertSame([$correction->ulid], array_column($rightNow['corrections'], 'ulid'));
        $this->assertSame(1, $rightNow['corrections'][0]['pending_students']);
        $this->assertSame(1, $rightNow['classifications']['proposed']);
        $this->assertStringNotContainsString('Ana Costa', (string) json_encode($rightNow));
    }

    #[Test]
    public function the_class_page_carries_it_and_an_observer_gets_nothing(): void
    {
        $this->asTeacher()
            ->get("/classes/{$this->schoolClass->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rightNow.lessons', 0)->where('rightNow.summaries', null));

        $this->inTenant($this->organization, fn () => $this->schoolClass->teachers()->updateExistingPivot($this->teacher->id, ['role' => 'observer']));

        $this->assertNull($this->within(fn () => app(ClassRightNow::class)->for($this->schoolClass, $this->teacher)));
    }
}

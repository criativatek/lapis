<?php

namespace Tests\Feature\Dashboard;

use App\Models\Classification;
use App\Models\ClassificationStatus;
use App\Models\RectificationReason;
use App\Models\User;
use App\Services\Dashboard\DoneToday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Dashboard\Concerns\BuildsDashboardFixtures;
use Tests\TestCase;

class DoneTodayTest extends TestCase
{
    use BuildsDashboardFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDashboardFixtures();
    }

    #[Test]
    public function todays_facts_are_aggregated_per_lesson_and_per_class_and_ordered_from_the_most_recent(): void
    {
        $lesson = $this->lessonFor($this->schoolClass, '2026-10-26 08:30:00', 90, [
            'attendance_recorded_at' => '2026-10-26 10:05:00', 'attendance_recorded_by' => $this->teacher->id,
        ]);
        $this->summarise($lesson, 'Leitura do capítulo 3.', '2026-10-26 10:07:00');
        $this->summarise($this->lessonFor($this->schoolClass, '2026-10-23 10:00:00'), 'Sumário de sexta.', '2026-10-23 11:00:00');   // ontem não conta

        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Pires');
        $this->classificationFor($ana, ClassificationStatus::Confirmed, ['confirmed_by' => $this->teacher->id, 'confirmed_at' => '2026-10-26 17:40:00']);
        $this->classificationFor($rui, ClassificationStatus::Confirmed, ['confirmed_by' => $this->teacher->id, 'confirmed_at' => '2026-10-26 17:48:00']);

        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);
        $this->classificationFor($ana, ClassificationStatus::Confirmed, ['scope' => 'accumulated', 'confirmed_by' => $colleague->id, 'confirmed_at' => '2026-10-26 18:00:00']);

        $done = $this->within(fn () => app(DoneToday::class)->for($this->context()));

        $this->assertSame(
            [['17:48', 'classifications_confirmed', '2 classificações confirmadas — 7.º A', 2], ['10:07', 'lesson', 'Sumário e assiduidade — 7.º A', 1]],
            array_map(fn (array $item): array => [$item['time'], $item['kind'], $item['title'], $item['count']], $done),
        );
    }

    #[Test]
    public function a_rectification_is_told_as_one_with_its_own_time_and_never_as_a_publication(): void
    {
        [$ana, $rui, $eva] = [$this->enroll('Ana Costa'), $this->enroll('Rui Pires'), $this->enroll('Eva Lima')];
        $published = fn (string $at): array => ['confirmed_by' => $this->teacher->id, 'confirmed_at' => $at, 'published_at' => $at];

        // Publicada na semana passada e retificada hoje pela própria.
        $this->rectify($this->classificationFor($ana, ClassificationStatus::Published, $published('2026-10-20 10:00:00')), $this->teacher, '2026-10-26 12:15:00');
        // Retificada na sexta: já não é de hoje.
        $this->rectify($this->classificationFor($rui, ClassificationStatus::Published, $published('2026-10-20 10:00:00')), $this->teacher, '2026-10-23 12:15:00');

        $this->assertSame([['12:15', 'classifications_rectified', '1 classificação retificada — 7.º A', 1]], $this->lines());

        // Uma publicação a sério, no mesmo dia, fica na sua própria linha.
        $this->classificationFor($eva, ClassificationStatus::Published, $published('2026-10-26 15:00:00'));

        $this->assertSame([
            ['15:00', 'classifications_published', '1 classificação publicada — 7.º A', 1],
            ['12:15', 'classifications_rectified', '1 classificação retificada — 7.º A', 1],
        ], $this->lines());
    }

    #[Test]
    public function a_rectification_made_by_someone_else_is_not_the_teachers_work_of_the_day(): void
    {
        $responsible = User::factory()->create();
        $this->organization->members()->attach($responsible, ['joined_at' => now()]);
        $original = $this->classificationFor($this->enroll('Ana Costa'), ClassificationStatus::Published, [
            'confirmed_by' => $this->teacher->id, 'confirmed_at' => '2026-10-20 10:00:00', 'published_at' => '2026-10-20 10:00:00',
        ]);
        $this->rectify($original, $responsible, '2026-10-26 12:15:00');

        $this->assertSame([], $this->lines());
    }

    /** A cadeia tal como RectifyClassification a deixa: a anterior substituída, a nova já publicada. */
    private function rectify(Classification $original, User $by, string $at): void
    {
        $this->within(function () use ($original, $by, $at): void {
            $original->forceFill(['status' => ClassificationStatus::Superseded, 'superseded_by_id' => $original->id])->save();
            $new = (new Classification)->forceFill([
                ...$original->only(['organization_id', 'enrollment_id', 'academic_period_id', 'scope', 'assessment_profile_version_id', 'proposed_value']),
                'status' => ClassificationStatus::Published, 'final_value' => '4.000', 'override_reason' => 'Erro de lançamento',
                'overridden_by' => $by->id, 'overridden_at' => $at, 'confirmed_by' => $by->id, 'confirmed_at' => $at, 'published_at' => $at,
                'rectifies_id' => $original->id, 'rectification_reason' => RectificationReason::EntryError, 'rectified_by' => $by->id, 'rectified_at' => $at,
            ]);
            $new->save();
            $original->forceFill(['superseded_by_id' => $new->id])->save();
        });
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: int}> */
    private function lines(): array
    {
        return array_map(
            fn (array $item): array => [$item['time'], $item['kind'], $item['title'], $item['count']],
            $this->within(fn () => app(DoneToday::class)->for($this->context())),
        );
    }

    #[Test]
    public function nothing_is_listed_without_a_time_stamp_of_today(): void
    {
        $this->lessonFor($this->schoolClass, '2026-10-26 08:30:00', 90);

        $this->assertSame([], $this->within(fn () => app(DoneToday::class)->for($this->context())));
    }
}

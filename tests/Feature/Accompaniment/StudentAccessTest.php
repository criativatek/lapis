<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * O ponto único de relação com o aluno (E13): só duas origens — lecionar uma turma
 * dele, ou ter um acompanhamento vigente. Pertencer à organização, ou ser o seu
 * responsável, nunca é uma relação.
 */
class StudentAccessTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $observer;

    private User $member;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Fictícia');
        $this->observer = $this->plainUser('Observador Fictício');
        $this->member = $this->plainUser('Membro Fictício');
        $this->school = $this->institution($this->head, [$this->teacher, $this->observer, $this->member]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Acesso', number: 1);
    }

    private function relation(User $user): array
    {
        return $this->inTenant($this->school, function () use ($user): array {
            $relation = app(StudentAccess::class)->relation($user, $this->student);

            return [$relation->teaches, $relation->accompanies(), $relation->none()];
        });
    }

    #[Test]
    public function the_two_origins_and_nothing_else(): void
    {
        $this->assertSame([true, false, false], $this->relation($this->teacher));
        $this->assertSame([true, false, false], $this->relation($this->observer), 'Observers are class teachers for reading.');
        $this->assertSame([false, false, true], $this->relation($this->member));
        $this->assertSame([false, false, true], $this->relation($this->head), 'The responsible is not related by being the responsible.');

        $this->accompany($this->school, $this->student, $this->member, $this->head);

        $this->assertSame([false, true, false], $this->relation($this->member));
        $this->assertSame([false, false, true], $this->relation($this->head));
    }

    #[Test]
    public function a_student_who_left_the_class_is_still_read_by_its_teacher(): void
    {
        $left = $this->enrolled($this->school, $this->class, 'Aluno Que Saiu', status: 'left');

        $this->inTenant($this->school, function () use ($left): void {
            $this->assertTrue(app(StudentAccess::class)->teaches($this->teacher, $left));
        });
    }

    #[Test]
    public function the_dates_of_the_accompaniment_decide_and_nothing_is_cached(): void
    {
        $this->accompany($this->school, $this->student, $this->member, $this->head, ['starts_on' => '2026-10-16', 'ends_on' => '2026-10-18']);
        $access = app(StudentAccess::class);

        $on = function (string $day) use ($access): bool {
            $this->freezeToday($day);

            return $this->inTenant($this->school, fn (): bool => $access->currentAccompaniment($this->member, $this->student) !== null);
        };

        $this->assertFalse($on('2026-10-15'));
        $this->assertTrue($on('2026-10-16'));
        $this->assertTrue($on('2026-10-18'), 'The last day is still in force.');
        $this->assertFalse($on('2026-10-19'));
    }

    #[Test]
    public function the_policy_answers_404_not_403_to_whoever_is_not_related(): void
    {
        $this->inTenant($this->school, function (): void {
            $response = Gate::forUser($this->head)->inspect('viewAccompanied', $this->student);

            $this->assertTrue($response->denied());
            $this->assertSame(404, $response->status());
        });
    }

    #[Test]
    public function history_is_read_by_the_class_teachers_and_whoever_accompanies_today_never_by_having_accompanied(): void
    {
        $this->accompany($this->school, $this->student, $this->member, $this->head, ['ended_at' => now(), 'ends_on' => '2026-10-01']);
        $access = app(StudentAccess::class);

        $this->inTenant($this->school, function () use ($access): void {
            $this->assertFalse($access->mayReadAccompanimentHistory($this->member, $this->student), 'Having accompanied is not accompanying.');
            $this->assertFalse($access->mayReadAccompanimentHistory($this->head, $this->student), 'Being the head is not a relation with the student.');
            // Decisão de 2026-12-09: os professores da turma leem a história (só leitura).
            $this->assertTrue($access->mayReadAccompanimentHistory($this->teacher, $this->student));
        });
    }

    #[Test]
    public function the_accompaniment_never_reaches_the_photo(): void
    {
        $this->accompany($this->school, $this->student, $this->member, $this->head);

        $this->inTenant($this->school, function (): void {
            $this->assertFalse(Gate::forUser($this->member)->allows('viewPhoto', $this->student));
            $this->assertTrue(Gate::forUser($this->teacher)->allows('viewPhoto', $this->student));
        });
    }
}

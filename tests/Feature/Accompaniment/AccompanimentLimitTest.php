<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\PublishesPlanVersions;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * O limite de alunos do plano, com os acompanhamentos (E13, D3): cada aluno conta
 * UMA vez por organização, seja qual for o número de turmas ou de acompanhamentos
 * — um aluno com inscrição ativa OU acompanhamento vigente (ou ambos) é uma
 * unidade. Os limites comerciais não mudam; só o que se conta.
 */
class AccompanimentLimitTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use PublishesPlanVersions;
    use RefreshDatabase;

    private User $owner;

    private Organization $organization;

    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->owner, $this->organization] = $this->personalAccount();
        $this->class = $this->makeClass($this->organization, '7.º A', [$this->owner->id => 'owner']);
    }

    private function usage(): int
    {
        return app(Limits::class)->usageFor($this->organization->fresh(), LimitKey::ActiveStudents);
    }

    private function capAt(int $students): void
    {
        $this->contractNewLimitsFor($this->organization, 'base', ['active_students' => $students]);
    }

    #[Test]
    public function an_accompanied_student_with_no_class_counts_once(): void
    {
        $student = $this->unenrolled($this->organization);
        $this->accompany($this->organization, $student, $this->owner, $this->owner);

        $this->assertSame(1, $this->usage());
    }

    #[Test]
    public function a_student_with_a_class_and_an_accompaniment_still_counts_once(): void
    {
        $student = $this->enrolled($this->organization, $this->class, 'Aluno Duplo');
        $this->accompany($this->organization, $student, $this->owner, $this->owner);
        $this->accompany($this->organization, $student, $this->owner, $this->owner, ['responsibility' => AccompanimentResponsibility::Tutoring]);

        $other = $this->makeClass($this->organization, '8.º B', [$this->owner->id => 'owner']);
        $this->inTenant($this->organization, fn () => Enrollment::factory()->recycle($this->organization)->create([
            'class_id' => $other->id, 'student_id' => $student->id, 'status' => 'active',
        ]));

        $this->assertSame(1, $this->usage(), 'Duas turmas e dois acompanhamentos: um aluno.');
    }

    #[Test]
    public function an_ended_or_not_yet_started_accompaniment_does_not_count(): void
    {
        $ended = $this->unenrolled($this->organization);
        $this->accompany($this->organization, $ended, $this->owner, $this->owner, ['ended_at' => now(), 'ends_on' => '2026-10-01']);
        $future = $this->unenrolled($this->organization);
        $this->accompany($this->organization, $future, $this->owner, $this->owner, ['starts_on' => '2026-11-01']);
        $past = $this->unenrolled($this->organization);
        $this->accompany($this->organization, $past, $this->owner, $this->owner, ['ends_on' => '2026-10-10']);

        $this->assertSame(0, $this->usage());
    }

    #[Test]
    public function creating_a_new_student_in_an_accompaniment_is_blocked_at_the_limit(): void
    {
        $this->capAt(2);
        $this->enrolled($this->organization, $this->class, 'Aluno Um');
        $this->enrolled($this->organization, $this->class, 'Aluno Dois');

        $this->actAs($this->owner, $this->organization)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'tutoring',
        ])->assertSessionHasErrors('limit');

        $this->assertSame(0, $this->inTenant($this->organization, fn () => Accompaniment::count()));
    }

    #[Test]
    public function a_new_accompanied_student_takes_the_last_place_and_the_next_one_is_refused(): void
    {
        $this->capAt(2);
        $this->enrolled($this->organization, $this->class, 'Aluno Um');

        $this->actAs($this->owner, $this->organization)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'tutoring',
        ])->assertRedirect();

        $this->assertSame(2, $this->usage());

        $this->actAs($this->owner, $this->organization)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'tutoring',
        ])->assertSessionHasErrors('limit');
    }

    #[Test]
    public function accompanying_a_student_already_counted_needs_no_new_place(): void
    {
        $this->capAt(1);
        $student = $this->enrolled($this->organization, $this->class, 'Aluno Contado');

        $this->actAs($this->owner, $this->organization)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $student->ulid, 'responsibility' => 'tutoring',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, $this->usage());
    }

    #[Test]
    public function enrolling_an_accompanied_student_needs_no_new_place(): void
    {
        $this->capAt(1);
        $student = $this->unenrolled($this->organization);
        $this->accompany($this->organization, $student, $this->owner, $this->owner);

        $this->actAs($this->owner, $this->organization)->post("/classes/{$this->class->ulid}/existing-students", [
            'student_ulid' => $student->ulid,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->usage());
    }

    #[Test]
    public function an_organization_over_its_limit_keeps_every_accompaniment(): void
    {
        $this->capAt(1);
        foreach (range(1, 3) as $index) {
            $this->accompany($this->organization, $this->unenrolled($this->organization), $this->owner, $this->owner);
        }

        $this->assertSame(3, $this->usage());
        $this->assertSame(3, $this->inTenant($this->organization, fn () => Accompaniment::count()));
    }

    #[Test]
    public function institution_assignment_of_a_student_already_counted_is_not_blocked_at_the_limit(): void
    {
        $head = $this->plainUser('Responsável Fictício');
        $professional = $this->plainUser('Profissional Fictício');
        $school = $this->institution($head, [$professional]);
        $this->contractNewLimitsFor($school, 'institutional', ['active_students' => 1]);
        $class = $this->makeClass($school, '9.º C', [$head->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno da Escola');

        $this->actAs($head, $school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $student->ulid, 'professional_id' => $professional->id, 'responsibility' => 'tutoring',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, app(Limits::class)->usageFor($school->fresh(), LimitKey::ActiveStudents));
    }
}

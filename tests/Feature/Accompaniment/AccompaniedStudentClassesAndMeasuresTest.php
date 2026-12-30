<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentEnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Na ficha do aluno acompanhado: as medidas registadas nas turmas (só leitura, só das turmas que quem
 * lê leciona) e «Adicionar a uma turma» (o mesmo gesto de «Adicionar aluno existente»).
 * SÓ DADOS FICTÍCIOS.
 */
class AccompaniedStudentClassesAndMeasuresTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $professional;

    private Organization $school;

    private SchoolClass $colleagueClass;

    private SchoolClass $readableClass;

    private SchoolClass $writableClass;

    private SchoolClass $observedClass;

    private Student $student;

    private Accompaniment $mine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Titular Fictícia');
        $this->professional = $this->plainUser('Profissional de Apoio Fictícia');
        $this->school = $this->institution($this->head, [$this->teacher, $this->professional]);

        $this->colleagueClass = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->readableClass = $this->makeClass($this->school, '7.º B', [$this->teacher->id => 'owner', $this->professional->id => 'co_teacher']);
        $this->writableClass = $this->makeClass($this->school, '8.º C', [$this->professional->id => 'owner']);
        $this->observedClass = $this->makeClass($this->school, '9.º D', [$this->teacher->id => 'owner', $this->professional->id => 'observer']);

        $this->student = $this->enrolled($this->school, $this->colleagueClass, 'Aluno Fictício Misto', number: 3);
        $this->enrolled($this->school, $this->readableClass, 'Colega Fictício', number: 1);
        $this->inTenant($this->school, function (): void {
            app(StudentEnrollmentService::class)->enrollExisting($this->readableClass, $this->student, '2026-09-14');
        });

        $this->measureFor($this->school, $this->colleagueClass, $this->student, $this->teacher);
        $this->measureFor($this->school, $this->readableClass, $this->student, $this->teacher);

        $this->mine = $this->accompany($this->school, $this->student, $this->professional, $this->head);
    }

    #[Test]
    public function class_measures_keep_every_class_with_the_link_only_where_the_viewer_may_open_it(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $rows = collect($page->toArray()['props']['classMeasures'])->keyBy('class_ulid');

                $this->assertEqualsCanonicalizing([$this->colleagueClass->ulid, $this->readableClass->ulid], $rows->keys()->all());
                $this->assertFalse($rows[$this->colleagueClass->ulid]['can_open'], 'Turma de colega: visível, sem ligação.');
                $this->assertSame('7.º A', $rows[$this->colleagueClass->ulid]['class_label']);
                $this->assertNotEmpty($rows[$this->colleagueClass->ulid]['measures']);
                $this->assertArrayNotHasKey('detail', $rows[$this->colleagueClass->ulid], 'O pormenor só é de quem leciona a turma.');
                $this->assertTrue($rows[$this->readableClass->ulid]['can_open']);
                $this->assertArrayHasKey('detail', $rows[$this->readableClass->ulid]);
            });
    }

    #[Test]
    public function without_the_classes_module_nothing_is_offered_to_enrol_in(): void
    {
        $this->overrideModule($this->school, 'classes', false);

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $this->assertSame([], $page->toArray()['props']['enrollableClasses']);
            });
    }

    #[Test]
    public function the_enrollable_classes_are_those_the_viewer_writes_in_without_an_active_enrollment(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(function (Assert $page): void {
                $ulids = collect($page->toArray()['props']['enrollableClasses'])->pluck('ulid')->all();

                $this->assertEqualsCanonicalizing([$this->writableClass->ulid], $ulids, 'Só a turma onde escreve e o aluno ainda não está.');
            });
    }

    #[Test]
    public function the_student_is_added_to_a_class_once_and_a_second_attempt_is_refused(): void
    {
        $url = "/classes/{$this->writableClass->ulid}/existing-students";
        $show = "/acompanhamento/alunos/{$this->student->ulid}";

        $this->actAs($this->professional, $this->school)->from($show)->post($url, ['student_ulid' => $this->student->ulid])
            ->assertRedirect($show)
            ->assertSessionHasNoErrors();

        $this->inTenant($this->school, fn () => $this->assertSame(1, $this->student->enrollments()->where('class_id', $this->writableClass->id)->count()));

        $this->actAs($this->professional, $this->school)->from($show)->post($url, ['student_ulid' => $this->student->ulid])
            ->assertSessionHasErrors('student_ulid');

        $this->inTenant($this->school, fn () => $this->assertSame(1, $this->student->enrollments()->where('class_id', $this->writableClass->id)->count()));

        $this->actAs($this->professional, $this->school)->get($show)
            ->assertInertia(function (Assert $page): void {
                $this->assertSame([], $page->toArray()['props']['enrollableClasses']);
            });
    }

    #[Test]
    public function a_class_the_viewer_does_not_write_in_refuses_the_enrolment(): void
    {
        $this->actAs($this->professional, $this->school)
            ->post("/classes/{$this->observedClass->ulid}/existing-students", ['student_ulid' => $this->student->ulid])
            ->assertForbidden();

        $this->inTenant($this->school, fn () => $this->assertSame(0, $this->student->enrollments()->where('class_id', $this->observedClass->id)->count()));
    }

    /**
     * Sessão de suporte técnico: quem dá suporte não inscreve o aluno numa turma — a
     * inscrição mostrá-lo-ia aos professores dela, e quem o acompanha. Fora da sessão, inscreve.
     */
    #[Test]
    public function a_support_session_does_not_enrol_the_student_in_a_class(): void
    {
        $url = "/classes/{$this->writableClass->ulid}/existing-students";
        $enrolled = fn (): int => $this->inTenant($this->school, fn (): int => $this->student->enrollments()->where('class_id', $this->writableClass->id)->count());

        $this->actAs($this->professional, $this->school)
            ->withSession(['impersonator_id' => $this->head->id])
            ->post($url, ['student_ulid' => $this->student->ulid])
            ->assertForbidden();
        $this->assertSame(0, $enrolled());

        $this->flushSession();
        $this->actAs($this->professional, $this->school)->post($url, ['student_ulid' => $this->student->ulid])->assertRedirect();
        $this->assertSame(1, $enrolled());
    }
}

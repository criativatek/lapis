<?php

namespace Tests\Feature\Students;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Corrigir o nome, no painel «Alunos», de um aluno ACOMPANHADO sem turma: a mesma regra que já o
 * permite a partir do acompanhamento (StudentPolicy::editIdentification), e a de sempre pela turma.
 * SÓ DADOS FICTÍCIOS.
 */
class StudentDirectoryAccompaniedIdentificationTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private function accompaniedWithoutClass(): array
    {
        $this->freezeToday();
        [$owner, $personal] = $this->personalAccount();
        $student = $this->unenrolled($personal, 'Aluno Fictício Sem Turma');
        $this->accompany($personal, $student, $owner, $owner);

        return [$owner, $personal, $student];
    }

    #[Test]
    public function the_owner_who_accompanies_a_student_without_class_edits_the_name_from_the_directory(): void
    {
        [$owner, $personal, $student] = $this->accompaniedWithoutClass();

        $this->actAs($owner, $personal)->get('/students')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('students.data.0.can_edit_identification', true));

        $this->actAs($owner, $personal)->get('/students?view=class')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('groups.0.kind', 'accompanied')
                ->where('groups.0.students.0.can_edit_identification', true));

        $this->actAs($owner, $personal)->get("/students/{$student->ulid}/identificacao")->assertOk();

        $this->actAs($owner, $personal)->put("/students/{$student->ulid}/identificacao", ['name' => 'Aluno Fictício Corrigido'])
            ->assertRedirect('/students');

        $this->assertSame('Aluno Fictício Corrigido', $this->inTenant($personal, fn () => Student::query()->findOrFail($student->id)->fresh()->identity->display_name));
    }

    #[Test]
    public function a_professional_who_only_accompanies_in_an_institution_cannot_edit_from_the_directory(): void
    {
        $this->freezeToday();
        $head = $this->plainUser('Responsável Fictício');
        $professional = $this->plainUser('Profissional Fictícia');
        $school = $this->institution($head, [$professional]);
        $student = $this->unenrolled($school, 'Aluno Fictício Institucional');
        $this->accompany($school, $student, $professional, $head);

        $this->actAs($professional, $school)->get("/students/{$student->ulid}/identificacao")->assertNotFound();
        $this->actAs($professional, $school)->put("/students/{$student->ulid}/identificacao", ['name' => 'Outro Nome'])->assertNotFound();
    }

    #[Test]
    public function someone_who_does_not_accompany_the_student_gets_a_404(): void
    {
        [, , $student] = $this->accompaniedWithoutClass();
        [$stranger, $strangerOrganization] = $this->personalAccount('Outra Professora');

        $this->actAs($stranger, $strangerOrganization)->get("/students/{$student->ulid}/identificacao")->assertNotFound();
    }
}

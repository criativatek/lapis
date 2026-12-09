<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Corrigir a identificação de um aluno criado num acompanhamento (E13, D4).
 */
class AccompanimentIdentificationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $organization;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        [$this->owner, $this->organization] = $this->personalAccount();
        $this->student = $this->unenrolled($this->organization, 'Nome Fictício Inicial');
        $this->accompany($this->organization, $this->student, $this->owner, $this->owner);
    }

    private function saveIdentification(array $data)
    {
        return $this->actAs($this->owner, $this->organization)->put("/acompanhamento/alunos/{$this->student->ulid}/identificacao", $data);
    }

    private function identity(): ?StudentIdentity
    {
        return StudentIdentity::withoutGlobalScope('organization')->where('student_id', $this->student->id)->first();
    }

    #[Test]
    public function the_edit_page_opens_and_the_student_page_links_to_it(): void
    {
        $this->actAs($this->owner, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}/identificacao")
            ->assertOk()->assertInertia(fn ($page) => $page->component('accompaniment/Identification')->where('student.kind', 'name'));
        $this->actAs($this->owner, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page->where('canEditIdentification', true));
    }

    #[Test]
    public function name_to_initials_and_back_updates_the_text_and_the_blind_index(): void
    {
        $before = $this->identity()->display_name_index;

        $this->saveIdentification(['kind' => 'initials', 'text' => 'A. B.'])->assertRedirect();

        $this->assertSame('A. B.', $this->identity()->display_name);
        $this->assertNotSame($before, $this->identity()->display_name_index);
    }

    #[Test]
    public function changing_to_pseudonym_only_removes_the_stored_identity_and_its_index(): void
    {
        $this->saveIdentification(['kind' => 'pseudonym', 'text' => 'ignorado'])->assertRedirect();

        $this->assertNull($this->identity());
        $this->assertSame($this->student->pseudonym_code, $this->inTenant($this->organization, fn () => Student::query()->findOrFail($this->student->id)->load('identity')->identificationLabel()));
        $this->assertSame(0, DB::table('student_identities')->where('student_id', $this->student->id)->count());
    }

    #[Test]
    public function from_pseudonym_only_a_name_can_be_added(): void
    {
        $this->saveIdentification(['kind' => 'pseudonym'])->assertRedirect();
        $this->saveIdentification(['kind' => 'name', 'text' => 'Novo Nome Fictício'])->assertRedirect();

        $this->assertSame('Novo Nome Fictício', $this->identity()->display_name);
    }

    #[Test]
    public function initials_or_name_without_text_are_refused(): void
    {
        $this->saveIdentification(['kind' => 'name', 'text' => '  '])->assertSessionHasErrors('text');

        $this->assertSame('Nome Fictício Inicial', $this->identity()->display_name);
    }

    #[Test]
    public function the_audit_names_nobody(): void
    {
        $this->saveIdentification(['kind' => 'initials', 'text' => 'SEGREDO-NA-AUDITORIA'])->assertRedirect();

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.student_identification_updated')->sole();
        $this->assertSame(['kind' => 'initials'], $event->properties);
        $this->assertStringNotContainsString('SEGREDO', (string) $event->summary.json_encode($event->properties));
        $this->assertStringNotContainsString('Nome Fictício', (string) $event->summary.json_encode($event->properties));
    }

    #[Test]
    public function a_student_with_enrolments_is_edited_where_students_are_edited_today(): void
    {
        $class = $this->makeClass($this->organization, '7.º A', [$this->owner->id => 'owner']);
        $enrolled = $this->enrolled($this->organization, $class, 'Aluno Com Turma');
        $this->accompany($this->organization, $enrolled, $this->owner, $this->owner);

        $this->actAs($this->owner, $this->organization)->get("/acompanhamento/alunos/{$enrolled->ulid}/identificacao")->assertForbidden();
        $this->actAs($this->owner, $this->organization)->put("/acompanhamento/alunos/{$enrolled->ulid}/identificacao", ['kind' => 'pseudonym'])->assertForbidden();
        $this->actAs($this->owner, $this->organization)->get("/acompanhamento/alunos/{$enrolled->ulid}")
            ->assertInertia(fn ($page) => $page->where('canEditIdentification', false));
    }

    #[Test]
    public function an_ended_accompaniment_or_somebody_else_gets_404(): void
    {
        $stranger = $this->plainUser('Colega Sem Relação');
        $this->organization->members()->attach($stranger->id, ['joined_at' => now()]);

        $this->actAs($stranger, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}/identificacao")->assertNotFound();
        $this->actAs($stranger, $this->organization)->put("/acompanhamento/alunos/{$this->student->ulid}/identificacao", ['kind' => 'pseudonym'])->assertNotFound();

        Accompaniment::query()->withoutGlobalScopes()->update(['ended_at' => now(), 'ends_on' => '2026-10-01']);
        $this->saveIdentification(['kind' => 'pseudonym'])->assertNotFound();
    }

    #[Test]
    public function in_an_institution_the_identification_is_not_the_accompanying_professionals_to_change(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $member = $this->plainUser('Profissional Fictícia');
        $school = $this->institution($head, [$member]);
        $student = $this->unenrolled($school, 'Aluno da Escola');
        $this->accompany($school, $student, $member, $head);

        $this->actAs($member, $school)->get("/acompanhamento/alunos/{$student->ulid}/identificacao")->assertNotFound();
        $this->actAs($member, $school)->get("/acompanhamento/alunos/{$student->ulid}")
            ->assertInertia(fn ($page) => $page->where('canEditIdentification', false));
    }
}

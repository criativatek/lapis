<?php

namespace Tests\Feature\Accompaniment;

use App\Http\Controllers\AccompanimentController;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Criar, editar e terminar acompanhamentos (E13, incremento C) — nos dois
 * contextos: numa conta pessoal (o próprio, com um aluno seu ou um aluno novo,
 * sem turma) e numa instituição (o responsável atribui; o profissional não).
 */
class AccompanimentCreationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->class = $this->makeClass($this->personal, '7.º A', [$this->owner->id => 'owner']);
        $this->student = $this->enrolled($this->personal, $this->class, 'Aluno Fictício Pessoal', number: 2);
    }

    // ------------------------------------------------------------ conta pessoal

    #[Test]
    public function a_personal_user_accompanies_a_student_of_their_own_class(): void
    {
        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'existing',
            'student' => $this->student->ulid,
            'responsibility' => 'tutoring',
            'starts_on' => '2026-10-15',
            'purpose' => 'Apoiar a organização do estudo.',
            'shared_note' => 'Funciona melhor com instruções curtas.',
        ])->assertRedirect('/acompanhamento/alunos');

        $accompaniment = $this->inTenant($this->personal, fn () => Accompaniment::query()->sole());

        $this->assertSame($this->owner->id, $accompaniment->user_id);
        $this->assertSame($this->owner->id, $accompaniment->assigned_by);
        $this->assertSame($this->student->id, $accompaniment->student_id);
        $this->assertSame('Funciona melhor com instruções curtas.', $accompaniment->shared_note);
    }

    #[Test]
    public function the_texts_are_stored_encrypted_at_rest(): void
    {
        $this->accompany($this->personal, $this->student, $this->owner, $this->owner, [
            'purpose' => 'FINALIDADE-EM-CLARO', 'shared_note' => 'NOTA-EM-CLARO',
        ]);

        $raw = DB::table('accompaniments')->first();

        $this->assertStringNotContainsString('FINALIDADE-EM-CLARO', (string) $raw->purpose);
        $this->assertStringNotContainsString('NOTA-EM-CLARO', (string) $raw->shared_note);
    }

    #[Test]
    public function the_owner_of_a_personal_account_accompanies_any_student_of_the_account_but_a_member_does_not(): void
    {
        $stranger = $this->plainUser('Outra Professora');
        $this->personal->members()->attach($stranger->id, ['joined_at' => now()]);
        $otherClass = $this->makeClass($this->personal, '8.º B', [$stranger->id => 'owner']);
        $foreign = $this->enrolled($this->personal, $otherClass, 'Aluno de Outra Turma');

        // Quem não é o dono da conta só acompanha alunos de turmas que leciona.
        $this->inTenant($this->personal, function () use ($stranger, $foreign): void {
            $this->assertTrue(Gate::forUser($stranger)->allows('accompany', Student::query()->findOrFail($foreign->id)));
            $this->assertTrue(Gate::forUser($stranger)->denies('accompany', Student::query()->findOrFail($this->student->id)));
        });

        // O dono da conta pessoal acompanha qualquer aluno da sua conta, com ou sem turma dele.
        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $foreign->ulid, 'responsibility' => 'tutoring',
        ])->assertRedirect();

        $this->assertSame(1, $this->inTenant($this->personal, fn () => Accompaniment::count()));
    }

    #[Test]
    public function a_student_can_be_created_directly_with_no_enrolment_class_subject_or_profile(): void
    {
        $before = $this->inTenant($this->personal, fn () => [SchoolClass::count(), Enrollment::count()]);

        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'direct_support',
        ])->assertRedirect();

        $this->inTenant($this->personal, function () use ($before): void {
            $accompaniment = Accompaniment::query()->sole();
            $student = $accompaniment->student;

            $this->assertStringStartsWith('ALU-', $student->pseudonym_code);
            $this->assertSame(0, $student->enrollments()->count());
            // Pseudonym only: no identity row at all, and still a valid student everywhere.
            $this->assertNull($student->identity);
            $this->assertSame($student->pseudonym_code, $student->identificationLabel());
            $this->assertSame($before, [SchoolClass::count(), Enrollment::count()]);
        });
    }

    #[Test]
    public function initials_are_held_as_the_identification_and_the_name_is_never_required(): void
    {
        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'initials', 'identification_text' => 'A. B.', 'responsibility' => 'direct_support',
        ])->assertRedirect();

        $this->inTenant($this->personal, function (): void {
            $student = Accompaniment::query()->sole()->student->load('identity');

            $this->assertSame('A. B.', $student->identity->display_name);
            $this->assertSame('A. B.', $student->identificationLabel());
            // The blind index follows the text, like for any identity.
            $this->assertNotNull($student->identity->display_name_index);
        });
    }

    #[Test]
    public function initials_or_name_chosen_without_text_are_refused(): void
    {
        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'name', 'identification_text' => '   ', 'responsibility' => 'direct_support',
        ])->assertSessionHasErrors('identification_text');

        $this->assertSame(0, $this->inTenant($this->personal, fn () => Student::query()->count()) - 1);
    }

    #[Test]
    public function the_created_student_appears_in_the_directory_by_its_identification(): void
    {
        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'initials', 'identification_text' => 'C. D.', 'responsibility' => 'direct_support',
        ]);

        $this->actAs($this->owner, $this->personal)->get('/students')
            ->assertInertia(fn ($page) => $page
                ->has('students.data', 2)
                ->where('students.data', fn ($rows) => collect($rows)->contains(
                    fn ($row) => $row['name'] === 'C. D.' && $row['origins'] === ['accompaniment'] && $row['enrollments'] === [],
                )));
    }

    #[Test]
    public function a_second_accompaniment_of_the_same_student_is_refused_whatever_the_responsibility(): void
    {
        $payload = ['mode' => 'existing', 'student' => $this->student->ulid, 'responsibility' => 'tutoring'];

        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', $payload)->assertRedirect();
        $existing = $this->inTenant($this->personal, fn () => Accompaniment::query()->sole());

        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', $payload)->assertSessionHasErrors('student');
        // Outra responsabilidade já não pede outro acompanhamento (docs/domain-model.md §10.11):
        // acrescenta-se ao que existe, e a recusa diz qual é.
        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', ['responsibility' => 'consultation'] + $payload)
            ->assertSessionHasErrors(['student', 'existing_accompaniment' => $existing->ulid]);

        $this->assertSame(1, $this->inTenant($this->personal, fn () => Accompaniment::count()));
    }

    #[Test]
    public function successive_accompaniments_of_the_same_student_are_allowed_after_one_ends(): void
    {
        $first = $this->accompany($this->personal, $this->student, $this->owner, $this->owner, ['responsibility' => AccompanimentResponsibility::Tutoring]);

        $this->actAs($this->owner, $this->personal)->post("/acompanhamento/{$first->ulid}/terminar")->assertRedirect();

        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $this->student->ulid, 'responsibility' => 'tutoring',
        ])->assertRedirect();

        $this->assertSame(2, $this->inTenant($this->personal, fn () => Accompaniment::count()));
    }

    #[Test]
    public function ending_closes_the_accompaniment_and_keeps_the_history(): void
    {
        $accompaniment = $this->accompany($this->personal, $this->student, $this->owner, $this->owner);

        $this->actAs($this->owner, $this->personal)->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertRedirect();

        $fresh = $this->inTenant($this->personal, fn () => Accompaniment::query()->findOrFail($accompaniment->id));

        $this->assertNotNull($fresh->ended_at);
        $this->assertSame($this->owner->id, $fresh->ended_by);
        $this->assertSame('2026-10-15', $fresh->ends_on->toDateString());
        // Never hard-deleted — and it is listed among the ended ones.
        $this->actAs($this->owner, $this->personal)->get('/acompanhamento/alunos?estado=terminados')
            ->assertInertia(fn ($page) => $page->has('accompaniments', 1)->where('accompaniments.0.state', 'ended')->where('accompaniments.0.student_ulid', null));
    }

    #[Test]
    public function an_ended_accompaniment_shows_only_the_pseudonym_when_the_user_no_longer_reaches_the_student(): void
    {
        $created = $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'name', 'identification_text' => 'Nome Fictício Livre', 'responsibility' => 'direct_support',
        ]);
        $created->assertRedirect();
        $accompaniment = $this->inTenant($this->personal, fn () => Accompaniment::query()->latest('id')->firstOrFail());

        $this->actAs($this->owner, $this->personal)->post("/acompanhamento/{$accompaniment->ulid}/terminar");

        $json = $this->propsJson($this->actAs($this->owner, $this->personal)->get('/acompanhamento/alunos?estado=terminados'));

        $this->assertStringNotContainsString('Nome Fictício Livre', $json);
        $this->assertStringContainsString($accompaniment->student->pseudonym_code, $json);
    }

    #[Test]
    public function the_purpose_and_shared_note_are_edited_only_by_who_accompanies(): void
    {
        $accompaniment = $this->accompany($this->personal, $this->student, $this->owner, $this->owner);

        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/{$accompaniment->ulid}", [
            'purpose' => 'Nova finalidade.', 'shared_note' => 'Nova nota.',
        ])->assertRedirect('/acompanhamento/alunos');

        $fresh = $this->inTenant($this->personal, fn () => Accompaniment::query()->findOrFail($accompaniment->id));
        $this->assertSame('Nova finalidade.', $fresh->purpose);
        $this->assertSame('Nova nota.', $fresh->shared_note);

        // The texts are bounded.
        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/{$accompaniment->ulid}", [
            'purpose' => str_repeat('a', 1001),
        ])->assertSessionHasErrors('purpose');
    }

    #[Test]
    public function an_ended_accompaniment_cannot_be_edited(): void
    {
        $accompaniment = $this->accompany($this->personal, $this->student, $this->owner, $this->owner, ['ended_at' => now(), 'ends_on' => '2026-10-01']);

        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/{$accompaniment->ulid}", ['purpose' => 'x'])->assertNotFound();
    }

    #[Test]
    public function the_impersonating_support_session_cannot_create_end_or_edit(): void
    {
        $accompaniment = $this->accompany($this->personal, $this->student, $this->owner, $this->owner);

        $this->actAs($this->owner, $this->personal)->withSession(['impersonator_id' => 999])
            ->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertForbidden();
        $this->actAs($this->owner, $this->personal)->withSession(['impersonator_id' => 999])
            ->post('/acompanhamento', ['mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'tutoring'])->assertForbidden();
    }

    #[Test]
    public function the_own_list_is_bounded_and_says_so(): void
    {
        foreach (range(1, AccompanimentController::MAX_ROWS + 3) as $ignored) {
            $this->accompany($this->personal, $this->unenrolled($this->personal), $this->owner, $this->owner);
        }

        $this->actAs($this->owner, $this->personal)->get('/acompanhamento/alunos')
            ->assertInertia(fn ($page) => $page->has('accompaniments', AccompanimentController::MAX_ROWS)->where('truncated', true));
    }

    #[Test]
    public function the_keys_cannot_be_mass_assigned_from_request_input(): void
    {
        $other = $this->plainUser('Outra Pessoa');
        foreach (['user_id', 'assigned_by', 'student_id', 'organization_id', 'ended_by', 'ended_at'] as $key) {
            try {
                (new Accompaniment)->fill([$key => $other->id]);
                $this->fail("{$key} é atribuível em massa.");
            } catch (MassAssignmentException) {
                $this->addToAssertionCount(1);
            }
        }

        // E a criação pelo pedido ignora chaves forjadas no corpo.
        $this->actAs($this->owner, $this->personal)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $this->student->ulid, 'responsibility' => 'tutoring',
            'user_id' => $other->id, 'assigned_by' => $other->id, 'organization_id' => 999, 'professional_id' => $other->id,
        ])->assertRedirect();

        $row = $this->inTenant($this->personal, fn () => Accompaniment::query()->sole());
        $this->assertSame($this->owner->id, $row->user_id);
        $this->assertSame($this->owner->id, $row->assigned_by);
        $this->assertSame($this->personal->id, $row->organization_id);
    }

    // ------------------------------------------------------------- instituição

    /**
     * @return array{User, User, User, Organization, SchoolClass, Student}
     */
    private function school(): array
    {
        $head = $this->plainUser('Responsável da Escola');
        $teacher = $this->plainUser('Professor Titular');
        $professional = $this->plainUser('Profissional de Apoio');
        $school = $this->institution($head, [$teacher, $professional]);
        $class = $this->makeClass($school, '9.º C', [$teacher->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício da Escola', number: 7);

        return [$head, $teacher, $professional, $school, $class, $student];
    }

    #[Test]
    public function the_create_page_says_whether_the_personal_account_has_students_of_its_own(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount('Professora Fictícia Sem Alunos');
        [$other, $otherOrganization] = $this->personalAccount('Outra Professora Fictícia');
        // Um aluno de OUTRA conta não conta: só a organização atual.
        $this->unenrolled($otherOrganization, 'Aluno Fictício da Outra Conta');

        $this->actAs($owner, $organization)->get('/acompanhamento/novo')->assertOk()
            ->assertInertia(fn ($page) => $page->where('hasOwnStudents', false)->has('classes', 0));

        // Um aluno sem turma, da própria conta (o caso típico da Educação Especial e Inclusão).
        $this->unenrolled($organization, 'Aluno Fictício Sem Turma');
        $this->actAs($owner, $organization)->get('/acompanhamento/novo')->assertOk()
            ->assertInertia(fn ($page) => $page->where('hasOwnStudents', true)->has('classes', 0));
        $this->actAs($other, $otherOrganization)->get('/acompanhamento/novo')->assertOk()
            ->assertInertia(fn ($page) => $page->where('hasOwnStudents', true));
    }

    #[Test]
    public function the_institution_create_page_never_offers_own_students(): void
    {
        [$head, , , $school] = $this->school();

        $this->actAs($head, $school)->get('/acompanhamento/novo')->assertOk()
            ->assertInertia(fn ($page) => $page->where('hasOwnStudents', false));
    }

    #[Test]
    public function the_responsible_assigns_a_student_of_a_colleagues_class_to_a_member(): void
    {
        [$head, , $professional, $school, $class, $student] = $this->school();

        // The picker: classes of the organization, then the roster of one.
        $this->actAs($head, $school)->get("/acompanhamento/novo?turma={$class->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('mode', 'institution')
                ->has('classes', 1)
                ->has('students', 1)
                ->where('students.0.identification', 'Aluno Fictício da Escola')
                ->where('canCreateStudent', false)
                ->has('members', 3));

        $this->actAs($head, $school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $student->ulid, 'professional_id' => $professional->id,
            'responsibility' => 'direct_support', 'starts_on' => '2026-10-15',
            // The assigner does not write the content: it is the professional's.
            'purpose' => 'ESCRITO-PELO-RESPONSAVEL', 'shared_note' => 'ESCRITA-PELO-RESPONSAVEL',
        ])->assertRedirect();

        $accompaniment = $this->inTenant($school, fn () => Accompaniment::query()->sole());

        $this->assertSame($professional->id, $accompaniment->user_id);
        $this->assertSame($head->id, $accompaniment->assigned_by);
        $this->assertNull($accompaniment->purpose);
        $this->assertNull($accompaniment->shared_note);
    }

    #[Test]
    public function the_responsible_finds_a_student_by_the_exact_pseudonym_only(): void
    {
        [$head, , , $school, , $student] = $this->school();

        $this->actAs($head, $school)->get('/acompanhamento/novo?codigo='.$student->pseudonym_code)
            ->assertInertia(fn ($page) => $page->has('students', 1)->where('students.0.pseudonym', $student->pseudonym_code));

        // A prefix finds nobody: this is an exact identifier, not a search.
        $this->actAs($head, $school)->get('/acompanhamento/novo?codigo='.substr($student->pseudonym_code, 0, 6))
            ->assertInertia(fn ($page) => $page->has('students', 0));
    }

    #[Test]
    public function a_member_who_is_not_the_responsible_cannot_assign_or_open_the_picker(): void
    {
        [, $teacher, $professional, $school, , $student] = $this->school();

        foreach ([$teacher, $professional] as $member) {
            $this->actAs($member, $school)->get('/acompanhamento/novo')->assertForbidden();
            $this->actAs($member, $school)->post('/acompanhamento', [
                'mode' => 'existing', 'student' => $student->ulid, 'professional_id' => $member->id, 'responsibility' => 'tutoring',
            ])->assertForbidden();
        }

        $this->assertSame(0, $this->inTenant($school, fn () => Accompaniment::count()));
    }

    #[Test]
    public function an_assignment_to_somebody_who_is_not_a_member_is_refused(): void
    {
        [$head, , , $school, , $student] = $this->school();
        $outsider = $this->plainUser('Pessoa de Fora');

        $this->actAs($head, $school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $student->ulid, 'professional_id' => $outsider->id, 'responsibility' => 'tutoring',
        ])->assertSessionHasErrors('professional_id');
    }

    #[Test]
    public function a_student_cannot_be_created_directly_in_an_institution(): void
    {
        [$head, , $professional, $school] = $this->school();

        $this->actAs($head, $school)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'professional_id' => $professional->id, 'responsibility' => 'tutoring',
        ])->assertForbidden();
    }

    #[Test]
    public function a_forged_or_foreign_student_ulid_is_a_404_for_the_responsible(): void
    {
        [$head, , $professional, $school] = $this->school();

        $this->actAs($head, $school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => Str::upper((string) Str::ulid()), 'professional_id' => $professional->id, 'responsibility' => 'tutoring',
        ])->assertNotFound();

        // A student of ANOTHER organization is just as unknown here.
        $foreign = $this->student;
        $this->actAs($head, $school)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $foreign->ulid, 'professional_id' => $professional->id, 'responsibility' => 'tutoring',
        ])->assertNotFound();
    }

    #[Test]
    public function the_responsible_ends_an_assignment_and_it_stays_in_the_history(): void
    {
        [$head, , $professional, $school, , $student] = $this->school();
        $accompaniment = $this->accompany($school, $student, $professional, $head);

        $this->actAs($head, $school)->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertRedirect();

        $this->actAs($head, $school)->get('/acompanhamento/organizacao?estado=terminados')
            ->assertInertia(fn ($page) => $page->has('accompaniments.data', 1)->where('accompaniments.data.0.ended', true));
        $this->actAs($head, $school)->get('/acompanhamento/organizacao')
            ->assertInertia(fn ($page) => $page->has('accompaniments.data', 0));
    }

    #[Test]
    public function the_organization_list_is_not_open_to_members_who_do_not_manage_it(): void
    {
        [, $teacher, , $school] = $this->school();

        $this->actAs($teacher, $school)->get('/acompanhamento/organizacao')->assertForbidden();
    }

    #[Test]
    public function the_professional_does_not_see_the_organization_tab_or_the_new_button(): void
    {
        [, , $professional, $school, , $student] = $this->school();
        $this->accompany($school, $student, $professional, $professional);

        $this->actAs($professional, $school)->get('/acompanhamento/alunos')
            ->assertInertia(fn ($page) => $page->where('canCreate', false)->where('area.organization', false));
    }

    #[Test]
    public function leaving_the_organization_ends_the_accompaniments_without_deleting_them(): void
    {
        [$head, , $professional, $school, , $student] = $this->school();
        $accompaniment = $this->accompany($school, $student, $professional, $head, ['purpose' => 'FINALIDADE-QUE-FICA']);

        $this->actAs($professional, $school)->post('/organizations/leave')->assertRedirect();

        $fresh = $this->inTenant($school, fn () => Accompaniment::query()->findOrFail($accompaniment->id));
        $this->assertNotNull($fresh->ended_at);
        $this->assertSame($professional->id, $fresh->user_id, 'A autoria fica.');
        $this->assertSame('FINALIDADE-QUE-FICA', $fresh->purpose);
        $this->assertSame(1, AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.ended')->where('subject_id', $accompaniment->id)->count());
    }

    #[Test]
    public function removing_a_member_ends_their_accompaniments_with_the_removing_owner_as_causer(): void
    {
        [$head, , $professional, $school, , $student] = $this->school();
        $accompaniment = $this->accompany($school, $student, $professional, $head);

        $this->actAs($head, $school)->delete('/team/members', ['member' => $professional->id])->assertRedirect();

        $fresh = $this->inTenant($school, fn () => Accompaniment::query()->findOrFail($accompaniment->id));
        $this->assertNotNull($fresh->ended_at);
        $this->assertSame($head->id, $fresh->ended_by);

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.ended')->sole();
        $this->assertSame($head->id, $event->causer_id);
        $this->assertSame('member_removed', $event->properties['reason']);

        // And access ended with it.
        $this->assertSame(0, $this->inTenant($school, fn () => Accompaniment::query()->current()->count()));
    }
}

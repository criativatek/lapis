<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Support\Accompaniment\StartMoveGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Alterar a responsabilidade, o início e o fim previsto depois de criado (E13): o
 * titular numa conta pessoal; quem atribui numa instituição — o profissional só edita os
 * dois textos, e quem atribui continua sem os ler.
 */
class AccompanimentTermsTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $professional;

    private User $teacher;

    private Organization $school;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->head = $this->plainUser('Responsável Fictícia');
        $this->professional = $this->plainUser('Profissional Fictícia');
        $this->teacher = $this->plainUser('Professora Fictícia');
        $this->school = $this->institution($this->head, [$this->professional, $this->teacher]);
        $class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $class, 'Aluno Fictício', number: 1);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->professional, $this->head, [
            'purpose' => 'FINALIDADE-QUE-O-RESPONSAVEL-NAO-LE', 'shared_note' => 'NOTA-QUE-O-RESPONSAVEL-NAO-LE',
        ]);
    }

    private function terms(User $user, Organization $organization, Accompaniment $accompaniment, array $data)
    {
        return $this->actAs($user, $organization)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", $data + [
            'responsibility' => 'direct_support', 'starts_on' => '2026-09-14', 'ends_on' => null,
        ]);
    }

    private function fresh(): Accompaniment
    {
        return $this->inTenant($this->school, fn () => Accompaniment::query()->findOrFail($this->accompaniment->id));
    }

    // ------------------------------------------------------------- matriz de papéis

    #[Test]
    public function the_responsible_changes_responsibility_and_dates_without_ever_reading_the_texts(): void
    {
        $page = $this->actAs($this->head, $this->school)->get("/acompanhamento/{$this->accompaniment->ulid}/condicoes");
        $page->assertOk()->assertInertia(fn ($p) => $p->component('accompaniment/Terms')->where('accompaniment.responsibilities', ['direct_support']));
        $json = $this->propsJson($page);
        $this->assertStringNotContainsString('FINALIDADE-QUE-O-RESPONSAVEL-NAO-LE', $json);
        $this->assertStringNotContainsString('NOTA-QUE-O-RESPONSAVEL-NAO-LE', $json);

        $this->terms($this->head, $this->school, $this->accompaniment, [
            'responsibility' => 'tutoring', 'starts_on' => '2026-09-20', 'ends_on' => '2027-06-30',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $this->fresh();
        $this->assertSame('tutoring', $fresh->responsibility->value);
        $this->assertSame('2026-09-20', $fresh->starts_on->toDateString());
        $this->assertSame('2027-06-30', $fresh->ends_on->toDateString());
        $this->assertSame('FINALIDADE-QUE-O-RESPONSAVEL-NAO-LE', $fresh->purpose, 'O texto não se toca.');
    }

    #[Test]
    public function the_accompanying_professional_in_an_institution_cannot_change_terms_but_still_edits_the_texts(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/{$this->accompaniment->ulid}/condicoes")->assertNotFound();
        $this->terms($this->professional, $this->school, $this->accompaniment, ['responsibility' => 'tutoring'])->assertNotFound();
        $this->assertSame('direct_support', $this->fresh()->responsibility->value);

        $this->actAs($this->professional, $this->school)->put("/acompanhamento/{$this->accompaniment->ulid}", ['purpose' => 'Nova', 'shared_note' => 'Nota'])->assertRedirect();
        $this->assertSame('Nova', $this->fresh()->purpose);
    }

    #[Test]
    public function a_class_teacher_or_an_unrelated_member_gets_404(): void
    {
        foreach ([$this->teacher] as $user) {
            $this->actAs($user, $this->school)->get("/acompanhamento/{$this->accompaniment->ulid}/condicoes")->assertNotFound();
            $this->terms($user, $this->school, $this->accompaniment, [])->assertNotFound();
        }
    }

    #[Test]
    public function in_a_personal_organization_the_holder_changes_the_terms(): void
    {
        [$owner, $organization] = $this->personalAccount();
        $student = $this->unenrolled($organization);
        $accompaniment = $this->accompany($organization, $student, $owner, $owner);

        $this->terms($owner, $organization, $accompaniment, ['responsibility' => 'consultation', 'starts_on' => '2026-09-01'])->assertRedirect();

        $this->assertSame('consultation', $this->inTenant($organization, fn () => Accompaniment::query()->findOrFail($accompaniment->id))->responsibility->value);
    }

    #[Test]
    public function an_ended_accompaniment_cannot_be_changed(): void
    {
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar");

        $this->terms($this->head, $this->school, $this->accompaniment, ['responsibility' => 'tutoring'])->assertNotFound();
    }

    // ----------------------------------------------------------------------- regras

    #[Test]
    public function an_end_date_in_the_past_is_the_same_act_as_ending_and_is_audited_as_ended(): void
    {
        $this->terms($this->head, $this->school, $this->accompaniment, ['ends_on' => '2026-10-01'])->assertRedirect();

        $fresh = $this->fresh();
        $this->assertNotNull($fresh->ended_at);
        $this->assertSame($this->head->id, $fresh->ended_by);
        $this->assertSame('2026-10-01', $fresh->ends_on->toDateString());

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.ended')->sole();
        $this->assertSame('end_date_in_the_past', $event->properties['reason']);

        // And access went with it, on the next request.
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();
    }

    #[Test]
    public function shortening_the_validity_withdraws_access_on_the_next_request(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();

        $this->terms($this->head, $this->school, $this->accompaniment, ['ends_on' => '2026-10-16'])->assertRedirect();
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();

        $this->freezeToday('2026-10-17');
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();
    }

    #[Test]
    public function the_end_cannot_precede_the_start(): void
    {
        $this->terms($this->head, $this->school, $this->accompaniment, ['starts_on' => '2026-10-10', 'ends_on' => '2026-10-01'])->assertSessionHasErrors('ends_on');
        $this->assertSame('2026-09-14', $this->fresh()->starts_on->toDateString());
    }

    #[Test]
    public function moving_the_start_later_asks_the_guards_the_next_increment_plugs_in(): void
    {
        StartMoveGuard::register(fn (Accompaniment $a, Carbon $newStart): ?string => $newStart->greaterThan(Carbon::parse('2026-09-30'))
            ? 'Há sessões deste aluno antes do novo início.'
            : null);

        try {
            $this->terms($this->head, $this->school, $this->accompaniment, ['starts_on' => '2026-10-05'])
                ->assertSessionHasErrors(['starts_on' => 'Há sessões deste aluno antes do novo início.']);
            $this->assertSame('2026-09-14', $this->fresh()->starts_on->toDateString());

            // Earlier is never asked, and a later start the guard allows goes through.
            $this->terms($this->head, $this->school, $this->accompaniment, ['starts_on' => '2026-09-01'])->assertSessionHasNoErrors();
            $this->terms($this->head, $this->school, $this->accompaniment, ['starts_on' => '2026-09-20'])->assertSessionHasNoErrors();
        } finally {
            StartMoveGuard::flush();
        }
    }

    #[Test]
    public function changing_to_an_identical_simultaneous_accompaniment_is_refused(): void
    {
        $this->accompany($this->school, $this->student, $this->professional, $this->head, ['responsibility' => AccompanimentResponsibility::Tutoring]);

        $this->terms($this->head, $this->school, $this->accompaniment, ['responsibility' => 'tutoring'])->assertSessionHasErrors('responsibilities');
    }

    #[Test]
    public function every_change_is_audited_without_text_or_names(): void
    {
        $this->terms($this->head, $this->school, $this->accompaniment, ['responsibility' => 'tutoring', 'starts_on' => '2026-09-20'])->assertRedirect();
        // No change at all: no event.
        $this->terms($this->head, $this->school, $this->accompaniment, ['responsibility' => 'tutoring', 'starts_on' => '2026-09-20'])->assertRedirect();

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.terms_updated')->sole();
        $this->assertSame($this->head->id, $event->causer_id);
        $this->assertEqualsCanonicalizing(['responsibility', 'responsibilities', 'starts_on'], $event->properties['fields']);
        $this->assertSame(['direct_support'], $event->properties['responsibilities_before']);
        $this->assertSame(['tutoring'], $event->properties['responsibilities_after']);

        $dump = (string) $event->summary.json_encode($event->properties);
        foreach (['FINALIDADE', 'NOTA-QUE', 'Aluno Fictício'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    #[Test]
    public function the_impersonating_support_session_cannot_change_terms(): void
    {
        $this->actAs($this->head, $this->school)->withSession(['impersonator_id' => 999])
            ->put("/acompanhamento/{$this->accompaniment->ulid}/condicoes", ['responsibility' => 'tutoring', 'starts_on' => '2026-09-14'])->assertForbidden();
    }
}

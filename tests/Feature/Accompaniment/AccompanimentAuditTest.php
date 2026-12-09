<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A auditoria do acompanhamento (E13): criar, atualizar e terminar, e UM evento
 * proporcionado de acesso por utilizador, aluno e dia. Nunca texto nem nomes.
 */
class AccompanimentAuditTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $organization;

    private SchoolClass $class;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->owner, $this->organization] = $this->personalAccount();
        $this->class = $this->makeClass($this->organization, '7.º A', [$this->owner->id => 'owner']);
        $this->student = $this->enrolled($this->organization, $this->class, 'Aluno Fictício Auditoria');
    }

    /**
     * @return Collection<int, AuditEvent>
     */
    private function events(string $event)
    {
        return $this->inTenant($this->organization, fn () => AuditEvent::query()->where('event', $event)->get());
    }

    #[Test]
    public function creating_updating_and_ending_are_audited_without_any_text_or_name(): void
    {
        $this->actAs($this->owner, $this->organization)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $this->student->ulid, 'responsibility' => 'tutoring',
            'purpose' => 'FINALIDADE-NA-AUDITORIA', 'shared_note' => 'NOTA-NA-AUDITORIA',
        ])->assertRedirect();

        $accompaniment = $this->inTenant($this->organization, fn () => Accompaniment::query()->sole());

        $this->actAs($this->owner, $this->organization)->put("/acompanhamento/{$accompaniment->ulid}", [
            'purpose' => 'OUTRA-FINALIDADE-NA-AUDITORIA', 'shared_note' => 'NOTA-NA-AUDITORIA',
        ])->assertRedirect();
        $this->actAs($this->owner, $this->organization)->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertRedirect();

        $this->assertCount(1, $this->events('accompaniment.created'));
        $this->assertCount(1, $this->events('accompaniment.updated'));
        $this->assertCount(1, $this->events('accompaniment.ended'));
        $this->assertSame(['purpose'], $this->events('accompaniment.updated')->first()->properties['fields']);

        foreach (AuditEvent::withoutGlobalScopes()->where('event', 'like', 'accompaniment.%')->get() as $event) {
            $dump = (string) $event->summary.json_encode($event->properties);

            foreach (['FINALIDADE-NA-AUDITORIA', 'NOTA-NA-AUDITORIA', 'Aluno Fictício Auditoria'] as $secret) {
                $this->assertStringNotContainsString($secret, $dump);
            }

            $this->assertSame($this->owner->id, $event->causer_id);
        }
    }

    #[Test]
    public function opening_an_accompanied_students_page_is_audited_once_per_user_student_and_day(): void
    {
        $this->accompany($this->organization, $this->student, $this->owner, $this->owner);

        foreach (range(1, 3) as $ignored) {
            $this->actAs($this->owner, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();
        }

        $this->assertCount(1, $this->events('accompaniment.student_opened'));

        $event = $this->events('accompaniment.student_opened')->first();
        $this->assertSame($this->owner->id, $event->causer_id);
        $this->assertSame($this->student->ulid, $event->subject_ulid);
        $this->assertNull($event->properties);

        // The next day, one more.
        $this->freezeToday('2026-10-16');
        $this->actAs($this->owner, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();

        $this->assertCount(2, $this->events('accompaniment.student_opened'));
    }

    #[Test]
    public function opening_through_the_own_class_is_not_an_accompaniment_access(): void
    {
        $enrollment = $this->inTenant($this->organization, fn () => $this->student->enrollments()->firstOrFail());

        $this->actAs($this->owner, $this->organization)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")->assertOk();

        $this->assertCount(0, $this->events('accompaniment.student_opened'));
    }

    #[Test]
    public function a_refused_opening_records_nothing(): void
    {
        $stranger = $this->plainUser('Sem Relação');
        $this->organization->members()->attach($stranger->id, ['joined_at' => now()]);

        $this->actAs($stranger, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();

        $this->assertCount(0, $this->events('accompaniment.student_opened'));
    }

    #[Test]
    public function the_audit_events_have_a_readable_label_in_the_activity_page(): void
    {
        $labels = (string) file_get_contents(base_path('resources/js/lib/auditEventLabels.ts'));

        foreach (['accompaniment.created', 'accompaniment.updated', 'accompaniment.ended', 'accompaniment.student_opened'] as $event) {
            $this->assertStringContainsString("'{$event}'", $labels);
        }
    }
}

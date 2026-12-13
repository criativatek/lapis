<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicYear;
use App\Models\ClassNotebookEntry;
use App\Models\Lesson;
use App\Models\LessonNotHeldCause;
use App\Models\LessonReminder;
use App\Models\LessonSequence;
use App\Models\LessonStatus;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\TimetableActivity;
use App\Models\User;
use App\Services\Lessons\LessonReminders;
use App\Support\Lessons\LessonOutcomeDetails;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * AS QUATRO CATEGORIAS DE INFORMAÇÃO, APLICADAS À TURMA (product-direction §2.1, ponto 6;
 * docs/domain-model.md §12.5): o que o SUBSTITUTO de uma turma não recebe.
 *
 * A substituição dá ao substituto o que é DA TURMA — o que qualquer professor dela lê. O que é
 * pessoal de cada professor continua a ser só dele, e nenhuma substituição o transfere. Um
 * teste por tipo de dado, com o titular como autor e o substituto a pedir.
 *
 * Os relatórios seguem a regra de `ReportPolicy` (decisão de 2026-12-12): o rascunho é só do
 * autor; quem leciona a turma — o substituto incluído — lê os finalizados, e só o autor os altera.
 */
class ClassSubstitutionPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'TEXTO-SO-DO-TITULAR-7Q2';

    private Organization $organization;

    private User $titular;

    private User $substitute;

    private SchoolClass $class;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio fixa-se ANTES de criar dados.
        $this->travelTo(Carbon::parse('2027-01-11 10:00:00', 'Europe/Lisbon'));

        $owner = User::factory()->withoutOrganization()->create();
        $this->organization = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $this->organization->members()->attach($owner, ['joined_at' => now()]);
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::now(),
        ]);

        $this->titular = User::factory()->create(['name' => 'Teresa Titular']);
        $this->substitute = User::factory()->create(['name' => 'Sílvio Substituto']);
        foreach ([$this->titular, $this->substitute] as $member) {
            $this->organization->members()->attach($member, ['joined_at' => now()]);
        }

        [$this->class, $this->lesson] = $this->inTenant(function (): array {
            $year = AcademicYear::factory()->recycle($this->organization)->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30']);
            $class = SchoolClass::factory()->recycle($this->organization)->create(['status' => 'active', 'academic_year_id' => $year->id]);
            $class->teachers()->attach($this->titular, ['role' => 'owner']);
            $lesson = Lesson::create([
                'class_id' => $class->id, 'starts_at' => '2027-01-08 09:00:00', 'ends_at' => '2027-01-08 09:50:00',
                'status' => LessonStatus::Preparation, 'created_by' => $this->titular->id,
            ]);

            return [$class, $lesson];
        });

        // A substituição faz-se pelo caminho real: a rota do responsável.
        $this->actingAs($owner)->withSession(['organization_id' => $this->organization->id])
            ->post("/classes/substitutions/{$this->class->ulid}", ['member' => $this->substitute->id])
            ->assertSessionHasNoErrors();
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->organization->id]);
    }

    #[Test]
    public function the_substitute_teaches_the_class_which_is_what_makes_the_rest_meaningful(): void
    {
        $this->as($this->substitute)->get("/classes/{$this->class->ulid}")->assertOk();
        $this->inTenant(fn () => $this->assertTrue($this->substitute->can('update', $this->class)));
    }

    #[Test]
    public function the_titulars_personal_lesson_reminders_do_not_pass(): void
    {
        $this->inTenant(fn () => LessonReminder::create(['lesson_id' => $this->lesson->id, 'user_id' => $this->titular->id, 'body' => self::SECRET]));

        $this->assertSame(self::SECRET, app(LessonReminders::class)->for($this->lesson, $this->titular));
        $this->assertNull(app(LessonReminders::class)->for($this->lesson, $this->substitute));
        $this->assertSame([], app(LessonReminders::class)->forMany([$this->lesson->id], $this->substitute));

        // A aula é da turma e abre-se ao substituto; o lembrete do titular não vem com ela.
        $this->as($this->titular)->get("/lessons/{$this->lesson->ulid}")->assertOk()->assertSee(self::SECRET);
        $this->as($this->substitute)->get("/lessons/{$this->lesson->ulid}")->assertOk()->assertDontSee(self::SECRET);
    }

    #[Test]
    public function the_titulars_class_notebook_does_not_pass(): void
    {
        $entry = $this->inTenant(fn (): ClassNotebookEntry => ClassNotebookEntry::create([
            'class_id' => $this->class->id, 'author_id' => $this->titular->id, 'title' => 'Nota', 'body' => self::SECRET,
        ]));

        $this->as($this->titular)->get("/classes/{$this->class->ulid}/notebook")->assertOk()->assertSee(self::SECRET);
        $this->as($this->substitute)->get("/classes/{$this->class->ulid}/notebook")->assertOk()->assertDontSee(self::SECRET);

        $this->inTenant(function () use ($entry): void {
            foreach (['view', 'update', 'delete'] as $ability) {
                $this->assertFalse($this->substitute->can($ability, $entry), $ability);
            }
        });
        $this->as($this->substitute)->put("/classes/{$this->class->ulid}/notebook/{$entry->ulid}", ['title' => 'x', 'body' => 'y', 'lock_version' => 1])
            ->assertStatus(404);
    }

    #[Test]
    public function the_titulars_lesson_sequences_do_not_pass(): void
    {
        $sequence = $this->inTenant(fn (): LessonSequence => LessonSequence::create([
            'user_id' => $this->titular->id,
            'subject_id' => $this->class->subject_id ?? Subject::factory()->recycle($this->organization)->create()->id,
            'academic_year_id' => $this->class->academic_year_id,
            'name' => self::SECRET,
        ]));

        $this->as($this->titular)->get('/lessons/sequences')->assertOk()->assertSee(self::SECRET);
        $this->as($this->substitute)->get('/lessons/sequences')->assertOk()->assertDontSee(self::SECRET);

        $this->inTenant(function () use ($sequence): void {
            foreach (['view', 'update', 'delete'] as $ability) {
                $this->assertFalse($this->substitute->can($ability, $sequence), $ability);
            }
        });
    }

    #[Test]
    public function the_titulars_other_activities_do_not_pass_even_when_they_mention_the_class(): void
    {
        $activity = $this->inTenant(fn (): TimetableActivity => TimetableActivity::create([
            'user_id' => $this->titular->id, 'kind' => 'meeting', 'title' => self::SECRET, 'class_id' => $this->class->id,
            'day_of_week' => 4, 'starts_at' => '15:00', 'ends_at' => '16:00', 'starts_on' => '2026-10-15',
        ]));

        $this->as($this->titular)->get('/timetable')->assertOk()->assertSee(self::SECRET);
        $this->as($this->substitute)->get('/timetable')->assertOk()->assertDontSee(self::SECRET);

        $this->inTenant(function () use ($activity): void {
            $this->assertFalse($this->substitute->can('update', $activity));
            $this->assertFalse($this->substitute->can('delete', $activity));
        });
    }

    #[Test]
    public function the_reason_of_a_lesson_the_titular_did_not_hold_stays_with_the_titular(): void
    {
        // A causa de uma aula não realizada (greve, motivo da ausência) é reservada a quem a registou.
        $this->lesson->forceFill([
            'outcome_cause' => LessonNotHeldCause::cases()[0],
            'outcome_cause_note' => self::SECRET,
            'outcome_recorded_by' => $this->titular->id,
            'outcome_recorded_at' => now(),
        ]);

        $this->assertTrue(LessonOutcomeDetails::mayReadReason($this->lesson, $this->titular));
        $this->assertFalse(LessonOutcomeDetails::mayReadReason($this->lesson, $this->substitute));

        $forSubstitute = LessonOutcomeDetails::for($this->lesson, $this->substitute);
        $this->assertTrue($forSubstitute['outcome_reason_reserved']);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($forSubstitute));
    }

    #[Test]
    public function the_substitute_reads_the_finished_class_reports_and_never_the_titulars_draft(): void
    {
        // A regra de `ReportPolicy`, que a substituição não altera: o rascunho é só do autor;
        // finalizado, lê-o quem leciona a turma. Só o autor edita, finaliza ou elimina.
        $draft = $this->inTenant(fn (): Report => Report::factory()->recycle($this->organization)->create([
            'class_id' => $this->class->id,
            'created_by' => $this->titular->id,
        ]));
        $this->assertTrue($draft->isDraft());

        $finished = $this->inTenant(fn (): Report => Report::factory()->recycle($this->organization)->finalized()->create([
            'class_id' => $this->class->id,
            'created_by' => $this->titular->id,
        ]));

        $this->inTenant(function () use ($draft, $finished): void {
            $this->assertFalse($this->substitute->can('view', $draft));
            $this->assertFalse($this->substitute->can('export', $draft));
            $this->assertFalse($this->substitute->can('derive', $draft));
            $this->assertTrue($this->substitute->can('view', $finished));
            $this->assertTrue($this->substitute->can('export', $finished));

            foreach (['update', 'finalize', 'delete'] as $ability) {
                $this->assertFalse($this->substitute->can($ability, $draft), $ability);
                $this->assertTrue($this->titular->can($ability, $draft), $ability);
            }
        });
    }
}

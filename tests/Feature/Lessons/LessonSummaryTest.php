<?php

namespace Tests\Feature\Lessons;

use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Lesson;
use App\Models\LessonNotHeldCause;
use App\Models\LessonOutcome;
use App\Models\LessonReminder;
use App\Models\LessonStatus;
use App\Models\LessonSummary;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LessonSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->subscribeToPro($this->organization);
    }

    #[Test]
    public function saving_content_auto_derives_prepared_but_never_taught(): void
    {
        $lesson = $this->lessonFor($this->teacher);

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => 'Introdução aos números racionais.',
        ])->assertRedirect();

        $this->inTenant($this->organization, function () use ($lesson): void {
            $this->assertSame(LessonStatus::Prepared, $lesson->refresh()->status);
            $this->assertSame('Introdução aos números racionais.', $lesson->summary?->content);
            $this->assertNull($lesson->summary->reviewed_at);
            $this->assertNull($lesson->summary->reviewed_by);
            $this->assertDatabaseHas('audit_events', [
                'event' => 'lesson.prepared',
                'subject_id' => $lesson->id,
            ]);
        });
    }

    #[Test]
    public function saving_again_while_prepared_is_idempotent_and_round_trips_the_summary(): void
    {
        $lesson = $this->lessonFor($this->teacher);

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => 'Primeira versão.',
        ])->assertRedirect();
        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => 'Versão final do sumário.',
        ])->assertRedirect();

        $this->asTeacher()->get("/lessons/{$lesson->ulid}")
            ->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page
                ->component('lessons/Show')
                ->where('lesson.ulid', $lesson->ulid)
                ->where('lesson.summary.content', 'Versão final do sumário.'));

        $this->assertDatabaseCount('lesson_summaries', 1);
        // One event for the first save (Preparation -> Prepared,
        // lesson.prepared) and one for the second, same-status save — the
        // gap `lesson.summary_saved` exists to close (0.145.1 «Minha
        // atividade»): a second "guardar" used to leave no trace at all.
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseHas('audit_events', [
            'event' => 'lesson.summary_saved',
            'subject_id' => $lesson->id,
        ]);
    }

    #[Test]
    public function optional_details_save_and_round_trip_independently(): void
    {
        $values = [
            'private_notes' => 'Observação privada.',
            'resources' => 'https://example.test/recurso',
            'homework' => 'Resolver os exercícios 1 e 2.',
        ];

        foreach ($values as $field => $value) {
            $lesson = $this->lessonFor($this->teacher);
            $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
                'summary_version' => $this->summaryVersion($lesson),
                'content' => 'Conteúdo obrigatório.',
                $field => "  {$value}  ",
            ])->assertRedirect();

            $this->asTeacher()->get("/lessons/{$lesson->ulid}")
                ->assertOk()
                ->assertInertia(fn (Assert $page): Assert => $page
                    // O lembrete pessoal já não é um campo do sumário (issue #76).
                    ->where($field === 'private_notes' ? 'lesson.personal_reminder' : "lesson.summary.{$field}", $value));
        }
    }

    #[Test]
    public function blank_or_absent_optional_details_are_saved_as_null(): void
    {
        $lesson = $this->lessonFor($this->teacher);

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => 'Conteúdo obrigatório.',
            'private_notes' => '   ',
            'resources' => '',
        ])->assertRedirect();

        $this->inTenant($this->organization, function () use ($lesson): void {
            $summary = $lesson->summary()->sole();
            $this->assertSame(0, LessonReminder::query()->where('lesson_id', $lesson->id)->count());
            $this->assertNull($summary->resources);
            $this->assertNull($summary->homework);
        });
    }

    #[Test]
    public function saving_content_while_already_taught_never_changes_the_status(): void
    {
        $lesson = $this->lessonFor($this->teacher, attributes: ['status' => LessonStatus::Taught]);

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => str_repeat('Conteúdo abundante. ', 100),
        ])->assertRedirect();

        $this->inTenant($this->organization, fn () => $this->assertSame(
            LessonStatus::Taught,
            $lesson->refresh()->status,
        ));
    }

    /**
     * A CAIXA VAZIA NUMA AULA AINDA NÃO LECIONADA É «LIMPAR» (0.194.2). O
     * professor que apaga o texto e carrega em «Guardar» quer a aula sem
     * sumário; a recusa «O campo content é obrigatório» obrigava-o a ir ao
     * botão «Limpar sumário» — ou a eliminar a aula.
     */
    #[Test]
    public function saving_an_empty_box_on_an_open_lesson_clears_the_summary_and_keeps_the_lesson(): void
    {
        $lesson = $this->lessonFor($this->teacher);

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => 'Sumário errado.',
        ])->assertRedirect();

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => '   ',
        ])->assertSessionHasNoErrors()->assertRedirect()->assertSessionHas('success', 'Sumário limpo. A aula foi mantida.');

        $this->assertDatabaseCount('lesson_summaries', 0);
        $this->inTenant($this->organization, function () use ($lesson): void {
            $this->assertSame(LessonStatus::Preparation, $lesson->refresh()->status);
            $this->assertDatabaseHas('audit_events', [
                'event' => 'lesson.summary_cleared',
                'subject_id' => $lesson->id,
            ]);
        });
    }

    #[Test]
    public function saving_an_empty_box_on_a_lesson_without_summary_writes_nothing_and_is_not_an_error(): void
    {
        $lesson = $this->lessonFor($this->teacher);
        $version = $this->summaryVersion($lesson);

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $version,
            'content' => '',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseCount('lesson_summaries', 0);
        $this->assertSame($version, $this->summaryVersion($lesson));
        $this->assertSame(0, AuditEvent::withoutGlobalScopes()->where('event', 'lesson.summary_cleared')->count());
    }

    #[Test]
    public function saving_an_empty_box_keeps_the_notes_resources_and_homework_that_come_with_it(): void
    {
        $lesson = $this->lessonFor($this->teacher);

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => 'Sumário errado.',
            'private_notes' => 'Levar o material.',
        ])->assertRedirect();

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => '',
            'private_notes' => 'Levar o material.',
            'homework' => 'Exercícios 1 a 3.',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->inTenant($this->organization, function () use ($lesson): void {
            $summary = $lesson->refresh()->summary()->sole();
            $this->assertSame('', $summary->content);
            $this->assertSame('Levar o material.', LessonReminder::query()->where('lesson_id', $lesson->id)->sole()->body);
            $this->assertSame('Exercícios 1 a 3.', $summary->homework);
            $this->assertSame(LessonStatus::Preparation, $lesson->status);
        });

        $this->asTeacher()->get("/lessons/{$lesson->ulid}")
            ->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('lesson.can_clear_summary', false)
                ->where('lesson.summary.content', ''));
    }

    #[Test]
    public function a_taught_lesson_still_requires_the_summary_and_says_so_in_plain_words(): void
    {
        $lesson = $this->lessonFor($this->teacher, attributes: ['status' => LessonStatus::Taught]);
        $this->inTenant($this->organization, fn () => LessonSummary::create(['lesson_id' => $lesson->id, 'content' => 'Registo da aula.']));

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => '   ',
        ])->assertSessionHasErrors(['content' => 'Escreve o sumário desta aula.']);

        $this->inTenant($this->organization, fn () => $this->assertSame('Registo da aula.', $lesson->refresh()->summary?->content));
    }

    #[Test]
    public function a_summary_larger_than_the_safe_text_column_limit_is_rejected(): void
    {
        $lesson = $this->lessonFor($this->teacher);

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => str_repeat('á', 16001),
        ])->assertSessionHasErrors('content');

        $this->assertDatabaseCount('lesson_summaries', 0);
    }

    #[Test]
    public function a_teacher_not_assigned_to_the_class_is_forbidden(): void
    {
        $lesson = $this->lessonFor($this->teacher);
        $unassignedTeacher = User::factory()->create();
        $this->organization->members()->attach($unassignedTeacher, ['joined_at' => now()]);

        $this->actingAs($unassignedTeacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->put("/lessons/{$lesson->ulid}/summary", ['content' => 'Não autorizado.', 'summary_version' => $this->summaryVersion($lesson)])
            ->assertForbidden();

        $this->assertDatabaseCount('lesson_summaries', 0);
    }

    #[Test]
    public function a_lesson_from_another_organization_is_not_resolved(): void
    {
        $otherTeacher = User::factory()->create();
        $otherOrganization = $otherTeacher->personalOrganization();
        $otherLesson = $this->lessonFor($otherTeacher, $otherOrganization);

        $this->asTeacher()
            ->put("/lessons/{$otherLesson->ulid}/summary", ['content' => 'Tenant errado.', 'summary_version' => $this->summaryVersion($otherLesson)])
            ->assertNotFound();

        $this->assertDatabaseCount('lesson_summaries', 0);
    }

    #[Test]
    public function impersonation_blocks_saving_a_summary(): void
    {
        $lesson = $this->lessonFor($this->teacher);

        $this->actingAs($this->teacher)
            ->withSession([
                'organization_id' => $this->organization->id,
                'impersonator_id' => 999,
            ])
            ->put("/lessons/{$lesson->ulid}/summary", ['content' => 'Bloqueado.', 'summary_version' => $this->summaryVersion($lesson)])
            ->assertForbidden();

        $this->assertDatabaseCount('lesson_summaries', 0);
    }

    #[Test]
    public function editing_a_taught_lesson_marks_the_summary_reviewed_and_audits_without_its_text(): void
    {
        $lesson = $this->lessonFor($this->teacher, attributes: ['status' => LessonStatus::Taught]);
        $this->inTenant($this->organization, fn (): LessonSummary => LessonSummary::create([
            'lesson_id' => $lesson->id,
            'content' => 'Texto anterior confidencial.',
            'resources' => 'Recurso anterior confidencial.',
            'homework' => 'TPC anterior confidencial.',
        ]));
        $this->inTenant($this->organization, fn () => LessonReminder::create(['lesson_id' => $lesson->id, 'user_id' => $this->teacher->id, 'body' => 'Nota anterior confidencial.']));
        Carbon::setTestNow('2026-10-08 12:30:00');

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => 'Texto revisto que não pode constar na auditoria.',
            'private_notes' => 'Nota revista confidencial.',
            'resources' => 'Recurso revisto confidencial.',
            'homework' => 'TPC revisto confidencial.',
        ])->assertRedirect();

        $this->inTenant($this->organization, function () use ($lesson): void {
            $summary = $lesson->summary()->sole();
            $auditEvent = AuditEvent::query()->where('event', 'lesson.summary_reviewed')->sole();

            $this->assertSame('2026-10-08 12:30:00', $summary->reviewed_at?->format('Y-m-d H:i:s'));
            $this->assertSame($this->teacher->id, $summary->reviewed_by);
            $this->assertSame($lesson->id, $auditEvent->subject_id);
            $this->assertSame($this->teacher->id, $auditEvent->causer_id);
            $this->assertSameJsonPayload([
                'lesson_status' => LessonStatus::Taught->value,
                'summary_id' => $summary->id,
            ], $auditEvent->properties);

            $serializedAudit = json_encode([
                'summary' => $auditEvent->summary,
                'properties' => $auditEvent->properties,
            ], JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('Texto anterior confidencial.', $serializedAudit);
            $this->assertStringNotContainsString('Texto revisto que não pode constar na auditoria.', $serializedAudit);
            $this->assertStringNotContainsString('Nota anterior confidencial.', $serializedAudit);
            $this->assertStringNotContainsString('Nota revista confidencial.', $serializedAudit);
            $this->assertStringNotContainsString('Recurso anterior confidencial.', $serializedAudit);
            $this->assertStringNotContainsString('Recurso revisto confidencial.', $serializedAudit);
            $this->assertStringNotContainsString('TPC anterior confidencial.', $serializedAudit);
            $this->assertStringNotContainsString('TPC revisto confidencial.', $serializedAudit);
        });
    }

    private function summaryVersion(Lesson $lesson): int
    {
        return (int) Lesson::withoutGlobalScopes()->whereKey($lesson->getKey())->value('summary_version');
    }

    private function asTeacher(): self
    {
        return $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lessonFor(
        User $teacher,
        ?Organization $organization = null,
        array $attributes = [],
    ): Lesson {
        $organization ??= $this->organization;

        return $this->inTenant($organization, function () use ($attributes, $organization, $teacher): Lesson {
            $schoolClass = SchoolClass::factory()
                ->recycle($organization)
                ->create([
                    'academic_year_id' => AcademicYear::factory()
                        ->recycle($organization)
                        ->create(['starts_on' => '2026-09-01', 'ends_on' => '2027-06-30'])
                        ->id,
                ]);
            $schoolClass->teachers()->attach($teacher, ['role' => 'owner']);

            return Lesson::create(array_merge([
                'class_id' => $schoolClass->id,
                'starts_at' => '2026-10-08 09:30:00',
                'ends_at' => '2026-10-08 10:20:00',
                'status' => LessonStatus::Preparation,
                'created_by' => $teacher->id,
            ], $attributes));
        });
    }

    private function subscribeToPro(Organization $organization): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::query()->where('key', 'pro')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();
    }

    private function inTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    #[Test]
    public function a_lesson_that_was_not_held_refuses_a_summary_and_says_why(): void
    {
        $lesson = $this->lessonFor($this->teacher);
        $this->inTenant($this->organization, fn () => Lesson::query()->whereKey($lesson->id)->update([
            'outcome' => LessonOutcome::NotHeld->value,
            'outcome_cause' => LessonNotHeldCause::WeatherClosure->value,
            'outcome_recorded_at' => now(),
            'outcome_recorded_by' => $this->teacher->id,
        ]));

        $this->asTeacher()->put("/lessons/{$lesson->ulid}/summary", [
            'summary_version' => $this->summaryVersion($lesson),
            'content' => 'Conclusão da correção dos testes.',
        ])->assertSessionHasErrors('content');

        $this->inTenant($this->organization, function () use ($lesson): void {
            $this->assertNull($lesson->refresh()->summary);
            $this->assertSame(LessonStatus::Preparation, $lesson->status);
        });
    }
}

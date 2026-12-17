<?php

namespace Tests\Feature\Classes;

use App\Models\ClassGroup;
use App\Models\ClassNotebookEntry;
use App\Models\Instrument;
use App\Models\Lesson;
use App\Models\LessonReminder;
use App\Models\LessonSequence;
use App\Models\LessonStatus;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\User;
use App\Policies\SchoolClassPolicy;
use App\Services\Dashboard\DashboardContextFactory;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Assessment\RectificationAccess;
use App\Support\Classes\ClassAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesSignedSelfAssessmentLinks;

/**
 * O que continua a funcionar quando uma turma só se consulta (product-direction
 * §9.1 e §9.2): as páginas, as exportações, o histórico, o que é estritamente
 * pessoal, a reativação — e as recusas que ficam de fora da matriz por terem
 * corpo próprio (a turma vem no pedido, não no caminho).
 */
class ClassWriteAccessConsultationTest extends ClassAccessTestCase
{
    use UsesSignedSelfAssessmentLinks;

    /**
     * As páginas de consulta de uma turma, por nome de rota: o observador abre-as
     * todas, e uma turma arquivada também.
     *
     * @return list<array{0: string, 1: list<mixed>}>
     */
    private function readPages(): array
    {
        return $this->asTenant(function (): array {
            $class = $this->class;
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            $instrument = $class->instruments()->orderBy('id')->firstOrFail();
            $enrollment = $class->enrollments()->orderBy('class_number')->firstOrFail();
            $lesson = Lesson::create([
                'class_id' => $class->id,
                'starts_at' => '2026-12-17 09:30:00',
                'ends_at' => '2026-12-17 10:20:00',
                'status' => LessonStatus::Preparation,
                'created_by' => $this->teacher->id,
            ]);

            return [
                ['classes.show', [$class]],
                ['instruments.show', [$instrument]],
                ['instruments.grid', [$instrument]],
                ['instruments.results', [$instrument]],
                ['instruments.comments', [$instrument]],
                ['results.show', [$class]],
                ['results.statistics', [$class]],
                ['results.summary', [$class]],
                ['evaluation-sheets.show', [$class]],
                ['evaluation-sheets.history', [$class]],
                ['classifications.show', [$class]],
                ['interventions.show', [$class]],
                ['records.show', [$class]],
                ['classes.characterisation.show', [$class]],
                ['self-assessments.show', [$class]],
                ['student-progress.class', [$class]],
                ['lessons.show', [$lesson]],
                ['classes.notebook.index', [$class]],
                // As exportações autorizadas.
                ['evaluation-sheets.xlsx', [$class, $period->ulid]],
                ['evaluation-sheets.csv', [$class, $period->ulid]],
                ['results.summary.xlsx', [$class]],
                ['instruments.grid-document', [$instrument]],
                ['classifications.show', [$class, $period->ulid]],
                ['student-progress.student', [$class, $enrollment]],
            ];
        });
    }

    #[Test]
    public function an_observer_reads_every_consultation_page_of_the_class(): void
    {
        foreach ($this->readPages() as [$name, $params]) {
            $status = $this->as($this->observer)->get(route($name, $params, false))->getStatusCode();

            $this->assertContains($status, [200, 302], "«{$name}» devia abrir para o observador, devolveu {$status}.");
        }
    }

    #[Test]
    public function an_archived_class_keeps_consultation_exports_and_history_open(): void
    {
        $pages = $this->readPages();
        $this->archive();

        foreach ($pages as [$name, $params]) {
            $status = $this->as($this->teacher)->get(route($name, $params, false))->getStatusCode();

            $this->assertContains($status, [200, 302], "«{$name}» devia abrir numa turma arquivada, devolveu {$status}.");
        }
    }

    #[Test]
    public function the_edit_forms_are_for_who_may_write(): void
    {
        $instrument = $this->asTenant(fn () => $this->class->instruments()->orderBy('id')->firstOrFail());

        foreach ([
            route('instruments.edit', [$instrument], false),
            route('instruments.create', [$this->class], false),
            route('classes.edit', [$this->class], false),
        ] as $uri) {
            $this->assertSame(403, $this->as($this->observer)->get($uri)->getStatusCode(), $uri);
        }

        // O coprofessor abre-os todos.
        $this->as($this->coTeacher)->get(route('instruments.edit', [$instrument], false))->assertOk();
    }

    #[Test]
    public function the_shared_class_props_tell_the_page_what_the_viewer_may_do(): void
    {
        $this->as($this->observer)->get(route('classes.show', [$this->class], false))->assertInertia(fn ($page) => $page
            ->where('classAccess.observer', true)
            ->where('classAccess.archived', false)
            ->where('classAccess.canUpdate', false)
            ->where('classAccess.canManageRoster', false)
            ->where('classAccess.canAssess', false)
            ->where('classAccess.canRestore', false));

        $this->as($this->teacher)->get(route('classes.show', [$this->class], false))->assertInertia(fn ($page) => $page
            ->where('classAccess.observer', false)
            ->where('classAccess.canUpdate', true)
            ->where('classAccess.canManageRoster', true)
            ->where('classAccess.canAssess', true));

        $this->archive();

        $this->as($this->teacher)->get(route('classes.show', [$this->class], false))->assertInertia(fn ($page) => $page
            ->where('classAccess.archived', true)
            ->where('classAccess.canUpdate', false)
            ->where('classAccess.canManageRoster', false)
            ->where('classAccess.canAssess', false)
            ->where('classAccess.canWriteRecords', false)
            ->where('classAccess.canRestore', true));

        // Quem observa uma turma arquivada vê a faixa, mas não o botão de reativar.
        $this->as($this->observer)->get(route('classes.show', [$this->class], false))->assertInertia(fn ($page) => $page
            ->where('classAccess.archived', true)
            ->where('classAccess.canRestore', false));
    }

    #[Test]
    public function reactivating_is_an_express_act_and_after_it_the_same_writes_pass(): void
    {
        $this->archive();
        $payload = ['name' => 'Aluno Novo', 'enrolled_on' => now()->toDateString()];

        $this->as($this->teacher)->postJson(route('classes.students.store', [$this->class], false), $payload)->assertForbidden();

        // Um observador não reativa, nem a interface nem o servidor.
        $this->as($this->observer)->delete(route('classes.restore', [$this->class], false))->assertForbidden();
        $this->assertTrue($this->asTenant(fn (): bool => $this->class->fresh()->isArchived()));

        // O titular reativa e as escritas voltam a passar.
        $this->as($this->teacher)->delete(route('classes.restore', [$this->class], false))->assertRedirect();
        $this->assertFalse($this->asTenant(fn (): bool => $this->class->fresh()->isArchived()));

        $this->as($this->teacher)->postJson(route('classes.students.store', [$this->class], false), $payload)->assertRedirect();
    }

    #[Test]
    public function a_co_teacher_may_archive_and_restore_but_an_observer_may_not(): void
    {
        $this->as($this->observer)->post(route('classes.archive', [$this->class], false))->assertForbidden();
        $this->assertFalse($this->asTenant(fn (): bool => $this->class->fresh()->isArchived()));

        $this->as($this->coTeacher)->post(route('classes.archive', [$this->class], false))->assertRedirect();
        $this->assertTrue($this->asTenant(fn (): bool => $this->class->fresh()->isArchived()));

        $this->as($this->coTeacher)->delete(route('classes.restore', [$this->class], false))->assertRedirect();
        $this->assertFalse($this->asTenant(fn (): bool => $this->class->fresh()->isArchived()));
    }

    #[Test]
    public function exports_that_write_nothing_stay_open_to_observers_and_archived_classes(): void
    {
        $period = $this->asTenant(fn () => $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $grid = UploadedFile::fake()->create('inovar.xls', 10, 'application/vnd.ms-excel');

        foreach ([$this->observer, $this->teacher] as $user) {
            if ($user === $this->teacher) {
                $this->archive();
            }

            foreach ([
                ['exports.inovar.store', [$this->class, $period->ulid]],
                ['evaluation-sheets.inovar.store', [$this->class, $period]],
            ] as [$name, $params]) {
                $status = $this->as($user)->post(route($name, $params, false), ['template' => $grid], ['Accept' => 'application/json'])->getStatusCode();

                $this->assertNotSame(403, $status, "«{$name}» é uma pré-visualização: continua aberta a quem consulta.");
            }
        }
    }

    // ----------------------------------------------------- o que é estritamente pessoal

    #[Test]
    public function an_observer_writes_the_personal_notebook_even_on_an_archived_class(): void
    {
        $url = route('classes.notebook.store', [$this->class], false);

        $this->as($this->observer)->post($url, ['title' => 'Do observador', 'body' => 'Notas de quem consulta.'])->assertRedirect();

        $this->archive();

        $this->as($this->observer)->post($url, ['title' => 'Já arquivada', 'body' => 'Continua a poder.'])->assertRedirect();

        $this->assertSame(2, ClassNotebookEntry::withoutGlobalScopes()->where('author_id', $this->observer->id)->count());
    }

    #[Test]
    public function an_observer_saves_the_personal_lesson_reminder_but_never_the_shared_summary(): void
    {
        $lesson = $this->asTenant(fn (): Lesson => Lesson::create([
            'class_id' => $this->class->id,
            'starts_at' => '2026-12-17 09:30:00',
            'ends_at' => '2026-12-17 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $this->teacher->id,
        ]));

        $this->as($this->observer)->put(route('lessons.reminder.update', [$lesson], false), ['private_notes' => 'Levar o projetor.'])->assertRedirect();

        $reminder = LessonReminder::withoutGlobalScopes()->sole();
        $this->assertSame([$this->observer->id, 'Levar o projetor.'], [$reminder->user_id, $reminder->body]);

        // O lembrete sozinho não toca no sumário, no estado nem na versão.
        $fresh = Lesson::withoutGlobalScopes()->findOrFail($lesson->id);
        $this->assertSame(LessonStatus::Preparation, $fresh->status);
        $this->assertSame(0, $fresh->summary_version);
        $this->assertNull($fresh->summary()->first());

        // O sumário é da turma.
        $this->as($this->observer)->putJson(route('lessons.summary.update', [$lesson], false), [
            'content' => 'Sumário do observador.', 'summary_version' => 0,
        ])->assertForbidden();
        $this->assertNull(Lesson::withoutGlobalScopes()->findOrFail($lesson->id)->summary()->first());

        // E o do colega continua só do colega: limpar o do observador não toca no do titular.
        $this->as($this->teacher)->put(route('lessons.reminder.update', [$lesson], false), ['private_notes' => 'Do titular.'])->assertRedirect();
        $this->as($this->observer)->put(route('lessons.reminder.update', [$lesson], false), ['private_notes' => ''])->assertRedirect();
        $this->assertSame(['Do titular.'], LessonReminder::withoutGlobalScopes()->pluck('body')->all());
    }

    #[Test]
    public function a_reminder_is_personal_on_an_archived_class_too(): void
    {
        $lesson = $this->asTenant(fn (): Lesson => Lesson::create([
            'class_id' => $this->class->id,
            'starts_at' => '2026-12-17 09:30:00',
            'ends_at' => '2026-12-17 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $this->teacher->id,
        ]));
        $this->archive();

        $this->as($this->teacher)->put(route('lessons.reminder.update', [$lesson], false), ['private_notes' => 'Para o ano que vem.'])->assertRedirect();

        $this->assertSame('Para o ano que vem.', LessonReminder::withoutGlobalScopes()->sole()->body);
    }

    // ----------------------------------------------------- a ligação pública do aluno

    private function signedUrl(): string
    {
        [$period, $enrollment] = $this->asTenant(fn (): array => [
            $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail(),
            $this->class->enrollments()->orderBy('class_number')->firstOrFail(),
        ]);

        return URL::temporarySignedRoute('self-assessments.public.edit', now()->addDays(7), [
            'classUlid' => $this->class->ulid,
            'periodUlid' => $period->ulid,
            'enrollmentUlid' => $enrollment->ulid,
        ]);
    }

    #[Test]
    public function the_public_self_assessment_accepts_answers_on_an_active_class_and_refuses_them_on_an_archived_one(): void
    {
        $url = $this->signedUrl();

        $this->submitThroughSignedLink($url, ['answers' => [], 'texts' => []])->assertRedirect();

        $this->archive();

        // Numa turma arquivada o aluno não lê nem grava (0.285.0).
        $this->get($url)->assertNotFound();
        $this->submitThroughSignedLink($url, ['answers' => [], 'texts' => []])->assertNotFound();
    }

    // ------------------------------------------------- as escritas com a turma no corpo

    #[Test]
    public function the_writes_that_carry_the_class_in_the_body_refuse_the_observer(): void
    {
        $class = $this->class;
        $before = $this->snapshot();

        $this->as($this->observer)->postJson(route('lesson-slots.store', [], false), [
            'class_id' => $class->id, 'day_of_week' => 2, 'starts_at' => '09:00', 'ends_at' => '09:50',
        ])->assertForbidden();

        $this->as($this->observer)->postJson(route('lessons.insert', [], false), [
            'class_id' => $class->id, 'starts_at' => '2026-12-18 09:00:00',
        ])->assertForbidden();

        $enrollment = $this->asTenant(fn () => $class->enrollments()->orderBy('class_number')->firstOrFail());
        $period = $this->asTenant(fn () => $class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $this->as($this->observer)->postJson(route('records.followup.confirm', [], false), [
            'class' => $class->ulid,
            'student' => $enrollment->ulid,
            'category' => 'homework_not_done',
            'period' => $period->ulid,
            'occurrences' => [],
        ])->assertForbidden();

        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function observed_classes_are_not_touched_by_the_batch_or_the_week_materialisation(): void
    {
        $lesson = $this->asTenant(function (): Lesson {
            RecurringLessonSlot::create(['class_id' => $this->class->id, 'day_of_week' => 4, 'starts_at' => '09:30', 'ends_at' => '10:20']);

            return Lesson::create([
                'class_id' => $this->class->id,
                'starts_at' => '2026-12-10 09:30:00',
                'ends_at' => '2026-12-10 10:20:00',
                'status' => LessonStatus::Preparation,
                'created_by' => $this->teacher->id,
            ]);
        });
        $before = $this->snapshot();

        // O lote de «lecionadas» não marca uma aula que o utilizador só observa.
        $this->as($this->observer)->postJson(route('lessons.batch-taught', [], false), ['mode' => 'selection', 'ulids' => [$lesson->ulid]]);
        // A semana de quem só observa não gera as aulas da turma.
        $this->as($this->observer)->post(route('lessons.materialize-week', [], false), ['from' => '2026-12-14', 'to' => '2026-12-20']);

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(LessonStatus::Preparation, Lesson::withoutGlobalScopes()->findOrFail($lesson->id)->status);
    }

    // ----------------------------------------------------------------- as políticas

    #[Test]
    public function the_policies_say_the_same_thing_the_routes_do(): void
    {
        $lesson = $this->asTenant(fn (): Lesson => Lesson::create([
            'class_id' => $this->class->id,
            'starts_at' => '2026-12-17 09:30:00',
            'ends_at' => '2026-12-17 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $this->teacher->id,
        ]));
        $slot = $this->asTenant(fn (): RecurringLessonSlot => RecurringLessonSlot::create(['class_id' => $this->class->id, 'day_of_week' => 4, 'starts_at' => '09:30', 'ends_at' => '10:20']));
        $group = $this->asTenant(fn (): ClassGroup => ClassGroup::create(['class_id' => $this->class->id, 'label' => 'T1', 'position' => 1]));

        $can = fn ($user, string $ability, mixed $arguments): bool => $this->asTenant(fn (): bool => Gate::forUser($user)->allows($ability, $arguments));

        foreach ([[$this->observer, false], [$this->coTeacher, true], [$this->teacher, true]] as [$user, $writes]) {
            $this->assertTrue($can($user, 'view', $this->class), 'toda a gente que leciona consulta');
            $this->assertSame($writes, $can($user, 'update', $this->class), 'update');
            $this->assertSame($writes, $can($user, 'archive', $this->class), 'archive');
            $this->assertSame($writes, $can($user, 'restore', $this->class), 'restore');
            $this->assertSame($writes, $can($user, 'manageRoster', $this->class), 'manageRoster');
            $this->assertSame($writes, $can($user, 'assess', $this->class), 'assess');
            $this->assertSame($writes, $can($user, 'writeRecords', $this->class), 'writeRecords');
            $this->assertSame($writes, $can($user, 'manageAssessmentMoments', $this->class), 'manageAssessmentMoments');
            $this->assertSame($writes, $can($user, 'create', [Lesson::class, $this->class]), 'Lesson create');
            $this->assertSame($writes, $can($user, 'update', $lesson), 'Lesson update');
            $this->assertSame($writes, $can($user, 'delete', $lesson), 'Lesson delete');
            $this->assertTrue($can($user, 'view', $lesson), 'Lesson view');
            $this->assertSame($writes, $can($user, 'create', [ClassGroup::class, $this->class]), 'ClassGroup create');
            $this->assertSame($writes, $can($user, 'update', $group), 'ClassGroup update');
            $this->assertTrue($can($user, 'viewAny', [ClassGroup::class, $this->class]), 'ClassGroup viewAny');
            $this->assertSame($writes, $can($user, 'create', [RecurringLessonSlot::class, $this->class]), 'Slot create');
            $this->assertSame($writes, $can($user, 'update', $slot), 'Slot update');
        }

        // Só o titular elimina; nada disto mudou.
        $this->assertTrue($can($this->teacher, 'delete', $this->class));
        $this->assertFalse($can($this->coTeacher, 'delete', $this->class));
        $this->assertFalse($can($this->observer, 'delete', $this->class));
    }

    #[Test]
    public function an_archived_class_refuses_roster_assessment_and_exceptions_but_not_consultation(): void
    {
        $this->archive();
        $can = fn ($user, string $ability): bool => $this->asTenant(fn (): bool => Gate::forUser($user)->allows($ability, $this->class));

        foreach (['manageRoster', 'assess', 'writeRecords', 'manageAssessmentMoments', 'grantEnrollmentExceptions', 'applyProfileVersion'] as $ability) {
            $this->assertFalse($can($this->teacher, $ability), "{$ability} numa turma arquivada");
        }

        // Só se consulta, e reativa-se: a edição da turma, as aulas, os grupos e o horário também recusam.
        $lesson = $this->asTenant(fn (): Lesson => Lesson::create([
            'class_id' => $this->class->id,
            'starts_at' => '2026-12-17 09:30:00',
            'ends_at' => '2026-12-17 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $this->teacher->id,
        ]));
        $group = $this->asTenant(fn (): ClassGroup => ClassGroup::create(['class_id' => $this->class->id, 'label' => 'T1', 'position' => 1]));
        $slot = $this->asTenant(fn (): RecurringLessonSlot => RecurringLessonSlot::create(['class_id' => $this->class->id, 'day_of_week' => 4, 'starts_at' => '09:30', 'ends_at' => '10:20']));
        $canOn = fn (string $ability, mixed $arguments): bool => $this->asTenant(fn (): bool => Gate::forUser($this->teacher)->allows($ability, $arguments));

        $this->assertFalse($can($this->teacher, 'update'), 'update numa turma arquivada');
        foreach ([['update', $lesson], ['delete', $lesson], ['recordOutcome', $lesson], ['create', [Lesson::class, $this->class]],
            ['update', $group], ['delete', $group], ['create', [ClassGroup::class, $this->class]],
            ['update', $slot], ['delete', $slot], ['create', [RecurringLessonSlot::class, $this->class]]] as [$ability, $arguments]) {
            $this->assertFalse($canOn($ability, $arguments), "{$ability} numa turma arquivada");
        }

        foreach (['view', 'restore', 'archive', 'discardPending', 'viewEnrollmentExceptions'] as $ability) {
            $this->assertTrue($can($this->teacher, $ability), "{$ability} numa turma arquivada");
        }
        $this->assertTrue($canOn('view', $lesson));
        $this->assertTrue($canOn('viewAny', [ClassGroup::class, $this->class]));
    }

    #[Test]
    public function an_observer_never_counts_as_a_teacher_for_rectification(): void
    {
        $period = $this->asTenant(fn () => $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $organization = $this->teacher->personalOrganization();

        $teaches = fn ($user): bool => $this->asTenant(fn (): bool => RectificationAccess::context($user, $organization, $this->class, $period)->teaches);

        $this->assertTrue($teaches($this->teacher));
        $this->assertTrue($teaches($this->coTeacher));
        $this->assertFalse($teaches($this->observer));
    }

    #[Test]
    public function a_scope_for_writers_leaves_observers_out(): void
    {
        $this->assertSame(1, $this->asTenant(fn (): int => SchoolClass::query()->taughtBy($this->observer)->count()));
        $this->assertSame(0, $this->asTenant(fn (): int => SchoolClass::query()->writtenBy($this->observer)->count()));
        $this->assertSame(1, $this->asTenant(fn (): int => SchoolClass::query()->writtenBy($this->coTeacher)->count()));
    }

    // ----------------------------------------------------------- o restauro de uma cópia

    #[Test]
    public function a_backup_restore_never_writes_into_a_class_the_user_only_observes(): void
    {
        $organization = $this->teacher->personalOrganization();
        $row = $this->asTenant(fn (): array => [
            'ulid' => $this->class->ulid,
            'label' => $this->class->label,
            'status' => $this->class->status->value,
            'is_support_class' => false,
            'academic_year' => $this->class->academicYear->label,
            'subject' => $this->class->subject->name,
            'assessment_profile_version_ulid' => null,
        ]);

        $planFor = fn ($user): array => $this->asTenant(fn (): array => app(BuildImportPlan::class)->build(['classes' => [$row]], $organization, $user, []));

        // Quem leciona a turma (titular, coprofessor) restaura para ela; quem só a observa, nunca.
        $this->assertSame('existing', $planFor($this->teacher)['rows']['classes'][0]['classification'] ?? null);
        $this->assertSame('existing', $planFor($this->coTeacher)['rows']['classes'][0]['classification'] ?? null);

        $observed = $planFor($this->observer)['rows']['classes'][0] ?? [];
        $this->assertSame('invalid', $observed['classification'] ?? null);
        $this->assertStringContainsString('observa', (string) ($observed['reason'] ?? ''));
    }

    #[Test]
    public function the_access_summary_the_page_receives_equals_what_the_gate_answers(): void
    {
        $abilities = fn ($user): ?array => $this->asTenant(fn (): ?array => ClassAccess::for($user, $this->class));
        $allows = fn ($user, string $ability): bool => $this->asTenant(fn (): bool => Gate::forUser($user)->allows($ability, $this->class));

        foreach ([false, true] as $archived) {
            if ($archived) {
                $this->archive();
            }

            foreach ([$this->teacher, $this->coTeacher, $this->observer] as $user) {
                $summary = $abilities($user);

                $this->assertSame($allows($user, 'update'), $summary['canUpdate']);
                $this->assertSame($allows($user, 'manageRoster'), $summary['canManageRoster']);
                $this->assertSame($allows($user, 'assess'), $summary['canAssess']);
                $this->assertSame($allows($user, 'writeRecords'), $summary['canWriteRecords']);
                $this->assertSame($allows($user, 'restore'), $summary['canRestore']);
                $this->assertSame($archived, $summary['archived']);
            }
        }

        // Quem não leciona a turma não recebe nada.
        $this->assertNull($abilities(User::factory()->create()));
    }

    // ------------------------------------ consultar nunca escreve (nenhum GET grava)

    /** @return list<array{0: string, 1: list<mixed>}> as páginas da autoavaliação, além das de readPages(). */
    private function selfAssessmentPages(): array
    {
        return $this->asTenant(function (): array {
            $period = $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            $enrollment = $this->class->enrollments()->orderBy('class_number')->firstOrFail();

            return [
                ['self-assessments.show', [$this->class]],
                ['self-assessments.show', [$this->class, $period->ulid]],
                ['self-assessments.links', [$this->class, $period->ulid]],
                ['self-assessments.edit', [$this->class, $period->ulid, $enrollment]],
            ];
        });
    }

    #[Test]
    public function opening_any_consultation_page_never_writes_for_an_observer_or_on_an_archived_class(): void
    {
        $pages = array_merge($this->readPages(), $this->selfAssessmentPages());

        foreach ([[$this->observer, false], [$this->teacher, true]] as [$viewer, $archive]) {
            if ($archive) {
                $this->archive();
            }

            foreach ($pages as [$name, $params]) {
                $before = $this->snapshot();
                $status = $this->as($viewer)->get(route($name, $params, false))->getStatusCode();

                $this->assertLessThan(500, $status, "«{$name}» falhou ({$status}).");
                $this->assertSame($before, $this->snapshot(), "«{$name}» gravou ao ser aberta por quem só consulta.");
            }
        }
    }

    #[Test]
    public function the_self_assessment_template_is_still_born_for_who_may_assess(): void
    {
        $templates = fn (): int => DB::table('self_assessment_templates')->count();
        $this->assertSame(0, $templates());

        $this->as($this->teacher)->get(route('self-assessments.show', [$this->class], false))->assertOk();

        $this->assertSame(1, $templates());
    }

    #[Test]
    public function the_public_self_assessment_link_does_not_write_on_an_archived_class(): void
    {
        $this->archive();
        $before = $this->snapshot();

        $this->get($this->signedUrl())->assertNotFound();

        $this->assertSame($before, $this->snapshot());
    }

    // ------------------------------- turma arquivada: as escritas com a turma no corpo

    #[Test]
    public function an_archived_class_refuses_the_writes_that_carry_the_class_in_the_body(): void
    {
        $class = $this->class;
        $enrollment = $this->asTenant(fn () => $class->enrollments()->orderBy('class_number')->firstOrFail());
        $period = $this->asTenant(fn () => $class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $lesson = $this->asTenant(fn (): Lesson => Lesson::create([
            'class_id' => $class->id,
            'starts_at' => '2026-12-17 09:30:00',
            'ends_at' => '2026-12-17 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $this->teacher->id,
        ]));
        $this->archive();
        $before = $this->snapshot();

        $writes = [
            ['lesson-slots.store', ['class_id' => $class->id, 'day_of_week' => 2, 'starts_at' => '09:00', 'ends_at' => '09:50']],
            ['lessons.insert', ['class_id' => $class->id, 'starts_at' => '2026-12-18 09:00:00']],
            ['lessons.batch-taught', ['mode' => 'selection', 'ulids' => [$lesson->ulid]]],
            ['lessons.materialize-week', ['from' => '2026-12-14', 'to' => '2026-12-20']],
            ['timetable-imports.confirm', ['rows' => [['class_id' => $class->id, 'day_of_week' => 2, 'starts_at' => '09:00', 'ends_at' => '09:50', 'include' => true]]]],
            ['records.followup.confirm', ['class' => $class->ulid, 'student' => $enrollment->ulid, 'category' => 'homework_not_done', 'period' => $period->ulid, 'occurrences' => []]],
        ];

        foreach ($writes as [$name, $payload]) {
            $response = $this->as($this->teacher)->postJson(route($name, [], false), $payload);

            $this->assertLessThan(500, $response->getStatusCode(), "«{$name}» falhou numa turma arquivada.");
            $this->assertSame($before, $this->snapshot(), "«{$name}» escreveu numa turma arquivada.");
        }

        foreach (['lesson-slots.store', 'lessons.insert', 'records.followup.confirm', 'timetable-imports.confirm'] as $name) {
            $payload = collect($writes)->firstWhere(0, $name)[1];
            $response = $this->as($this->teacher)->postJson(route($name, [], false), $payload);

            $response->assertForbidden();
        }

        $this->assertSame(LessonStatus::Preparation, Lesson::withoutGlobalScopes()->findOrFail($lesson->id)->status);
    }

    #[Test]
    public function an_archived_class_refuses_a_sequence_and_a_calendar_regularisation(): void
    {
        $lesson = $this->asTenant(fn (): Lesson => Lesson::create([
            'class_id' => $this->class->id,
            'starts_at' => '2026-12-25 09:30:00',
            'ends_at' => '2026-12-25 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $this->teacher->id,
        ]));
        $sequence = $this->asTenant(function (): LessonSequence {
            $sequence = LessonSequence::create([
                'user_id' => $this->teacher->id,
                'subject_id' => $this->class->subject_id,
                'academic_year_id' => $this->class->academic_year_id,
                'name' => 'Sequência',
            ]);
            $sequence->items()->create(['position' => 1, 'summary' => 'Funções afins.']);

            return $sequence;
        });
        $this->archive();
        $before = $this->snapshot();

        $this->as($this->teacher)->postJson(route('lessons.sequences.apply', [$sequence], false), ['class_id' => $this->class->id, 'from' => now()->toDateString(), 'summary' => true, 'plan_token' => str_repeat('a', 64)]);
        $this->as($this->teacher)->postJson(route('lessons.calendar-conflicts.regularize', [], false), ['plan_token' => str_repeat('a', 64)]);

        $this->assertSame($before, $this->snapshot());
        $this->assertNotNull(Lesson::withoutGlobalScopes()->find($lesson->id));
    }

    #[Test]
    public function the_lesson_pages_of_an_archived_class_open_but_offer_no_write(): void
    {
        $lesson = $this->asTenant(fn (): Lesson => Lesson::create([
            'class_id' => $this->class->id,
            'starts_at' => '2026-12-17 09:30:00',
            'ends_at' => '2026-12-17 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $this->teacher->id,
        ]));

        $this->as($this->teacher)->get(route('lessons.show', [$lesson], false))->assertInertia(fn ($page) => $page->where('lesson.can_update', true));

        $this->archive();

        $this->as($this->teacher)->get(route('lessons.show', [$lesson], false))->assertOk()->assertInertia(fn ($page) => $page
            ->where('lesson.can_update', false)
            ->where('lesson.can_delete', false)
            ->where('lesson.can_clear_summary', false)
            ->where('lesson.can_record_outcome', false));
    }

    #[Test]
    public function the_abilities_for_many_classes_equal_the_abilities_for_each_one(): void
    {
        // Uma segunda turma, do mesmo professor, onde ele é observador; e uma onde não leciona.
        [$observed, $foreign] = $this->asTenant(function (): array {
            $observed = SchoolClass::factory()->recycle($this->teacher->personalOrganization())->create([
                'academic_year_id' => $this->class->academic_year_id,
                'subject_id' => $this->class->subject_id,
                'label' => '9.º Z',
            ]);
            $observed->teachers()->attach($this->teacher, ['role' => 'observer']);
            $foreign = SchoolClass::factory()->recycle($this->teacher->personalOrganization())->create([
                'academic_year_id' => $this->class->academic_year_id,
                'subject_id' => $this->class->subject_id,
                'label' => '9.º Y',
            ]);

            return [$observed, $foreign];
        });
        $policy = app(SchoolClassPolicy::class);

        foreach ([false, true] as $archived) {
            if ($archived) {
                $this->archive();
                $this->asTenant(fn () => $observed->forceFill(['archived_at' => now()])->save());
            }

            foreach ([$this->teacher, $this->coTeacher, $this->observer] as $user) {
                $classes = $this->asTenant(fn () => SchoolClass::query()->whereKey([$this->class->getKey(), $observed->getKey(), $foreign->getKey()])->get());

                $many = $this->asTenant(fn (): array => $policy->abilitiesForMany($user, $classes));

                $this->assertCount(3, $many);

                foreach ($classes as $class) {
                    $this->assertSame(
                        $this->asTenant(fn (): ?array => $policy->abilitiesFor($user, $class)),
                        $many[$class->getKey()],
                        "{$class->label} / {$user->name} / ".($archived ? 'arquivada' : 'ativa'),
                    );
                }
            }
        }

        $this->assertSame([], $policy->abilitiesForMany($this->teacher, []));
    }

    // --------------------------------------------- rotas sem parâmetro de turma, por HTTP

    #[Test]
    public function an_observer_cannot_apply_a_sequence_to_a_class_they_observe(): void
    {
        $make = fn ($owner): LessonSequence => $this->asTenant(function () use ($owner): LessonSequence {
            $sequence = LessonSequence::create([
                'user_id' => $owner->id,
                'subject_id' => $this->class->subject_id,
                'academic_year_id' => $this->class->academic_year_id,
                'name' => 'Sequência de '.$owner->id,
            ]);
            $sequence->items()->create(['position' => 1, 'summary' => 'Funções afins.']);

            return $sequence;
        });
        $payload = ['class_id' => $this->class->id, 'from' => now()->toDateString(), 'summary' => true, 'plan_token' => str_repeat('a', 64)];

        $observersSequence = $make($this->observer);
        $coTeachersSequence = $make($this->coTeacher);

        $before = $this->snapshot();
        $this->as($this->observer)->postJson(route('lessons.sequences.apply', [$observersSequence], false), $payload)->assertForbidden();
        $this->assertSame($before, $this->snapshot());

        // O coprofessor passa a autorização (a recusa, se houver, é do plano e não do papel).
        $status = $this->as($this->coTeacher)->postJson(route('lessons.sequences.apply', [$coTeachersSequence], false), $payload)->getStatusCode();
        $this->assertNotContains($status, [401, 403]);
    }

    #[Test]
    public function an_observer_cannot_confirm_a_timetable_import_for_a_class_they_observe(): void
    {
        $payload = ['rows' => [['class_id' => $this->class->id, 'day_of_week' => 2, 'starts_at' => '09:00', 'ends_at' => '09:50', 'include' => true]]];

        $before = $this->snapshot();
        $this->as($this->observer)->postJson(route('timetable-imports.confirm', [], false), $payload)->assertForbidden();
        $this->assertSame($before, $this->snapshot());

        $this->assertNotContains($this->as($this->coTeacher)->postJson(route('timetable-imports.confirm', [], false), $payload)->getStatusCode(), [401, 403]);
    }

    #[Test]
    public function the_calendar_regularisation_never_reaches_a_class_the_user_only_observes(): void
    {
        $lesson = $this->asTenant(fn (): Lesson => Lesson::create([
            'class_id' => $this->class->id,
            'starts_at' => '2026-12-25 09:30:00',
            'ends_at' => '2026-12-25 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $this->teacher->id,
        ]));
        $before = $this->snapshot();

        // Nem a lista de conflitos nem a execução enxergam a turma do observador.
        $index = $this->as($this->observer)->getJson(route('lessons.calendar-conflicts.index', [], false));
        $this->assertLessThan(500, $index->getStatusCode());
        $this->assertSame([], $index->json('classes') ?? []);

        $this->as($this->observer)->postJson(route('lessons.calendar-conflicts.regularize', [], false), ['plan_token' => str_repeat('a', 64)]);

        $this->assertSame($before, $this->snapshot());
        $this->assertNotNull(Lesson::withoutGlobalScopes()->find($lesson->id));
    }

    #[Test]
    public function the_assessments_list_does_not_offer_to_continue_a_draft_the_viewer_cannot_edit(): void
    {
        $this->asTenant(fn () => Instrument::factory()->recycle($this->teacher->personalOrganization())->create([
            'class_id' => $this->class->id,
            'academic_period_id' => $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail()->id,
            'title' => 'Rascunho fictício',
            'status' => 'draft',
        ]));

        $rowFor = function ($user): array {
            $row = [];
            $this->as($user)->get('/assessments')->assertInertia(function ($page) use (&$row): void {
                $row = collect($page->toArray()['props']['assessments'])->firstWhere('title', 'Rascunho fictício');
            });

            return $row;
        };

        $titular = $rowFor($this->teacher);
        $this->assertTrue($titular['can_edit']);
        $this->assertNotNull($titular['action_label']);

        $observer = $rowFor($this->observer);
        $this->assertFalse($observer['can_edit']);
        $this->assertNull($observer['action_label']);

        $this->archive();
        $this->assertNull($rowFor($this->teacher)['action_label']);
    }

    // ------------------------------------- o que não se oferece a quem não o pode fazer

    #[Test]
    public function the_class_lists_and_pages_say_who_may_edit(): void
    {
        $rows = function ($user, string $route): array {
            $rows = [];
            $this->as($user)->get(route($route, [], false))->assertInertia(function ($page) use (&$rows): void {
                $rows = $page->toArray()['props']['classes'];
            });

            return $rows;
        };

        $this->assertTrue($rows($this->teacher, 'classes.index')[0]['can_update']);
        $this->assertFalse($rows($this->observer, 'classes.index')[0]['can_update']);

        $this->archive();
        $this->assertTrue($rows($this->teacher, 'classes.archived')[0]['can_update']);
        $this->assertFalse($rows($this->observer, 'classes.archived')[0]['can_update']);
    }

    #[Test]
    public function the_assessment_page_offers_to_edit_only_where_it_can_be_done(): void
    {
        $instrument = $this->asTenant(fn () => $this->class->instruments()->where('status', '!=', 'draft')->orderBy('id')->firstOrFail());
        $flag = function ($user) use ($instrument): bool {
            $value = null;
            $this->as($user)->get(route('assessments.show', [$instrument], false))->assertInertia(function ($page) use (&$value): void {
                $value = $page->toArray()['props']['instrument']['can_edit'];
            });

            return $value;
        };

        $this->assertTrue($flag($this->teacher));
        $this->assertFalse($flag($this->observer));
        $this->archive();
        $this->assertFalse($flag($this->teacher));
    }

    #[Test]
    public function the_correction_import_picker_only_offers_classes_the_user_may_assess(): void
    {
        $offered = function ($user): array {
            $ulids = [];
            $this->as($user)->get(route('correction-imports.create', [], false))->assertInertia(function ($page) use (&$ulids): void {
                $ulids = array_column($page->toArray()['props']['classes'], 'ulid');
            });

            return $ulids;
        };

        $this->assertContains($this->class->ulid, $offered($this->teacher));
        $this->assertNotContains($this->class->ulid, $offered($this->observer));

        $this->archive();
        $this->assertNotContains($this->class->ulid, $offered($this->teacher));
    }

    #[Test]
    public function the_insert_lesson_picker_only_offers_classes_open_for_new_lessons(): void
    {
        $this->world();

        $offered = function ($user): array {
            $ulids = [];
            $this->as($user)->get(route('lessons.index', [], false))->assertInertia(function ($page) use (&$ulids): void {
                $ulids = array_column($page->toArray()['props']['insertableClasses'], 'ulid');
            });

            return $ulids;
        };

        $this->assertContains($this->class->ulid, $offered($this->teacher));
        $this->assertNotContains($this->class->ulid, $offered($this->observer));

        $this->archive();
        $this->assertNotContains($this->class->ulid, $offered($this->teacher));
    }

    #[Test]
    public function the_dashboard_pending_work_only_counts_classes_the_user_writes(): void
    {
        $writable = fn ($user): array => $this->asTenant(fn (): array => app(DashboardContextFactory::class)
            ->for($user, CarbonImmutable::parse('2026-12-15 10:00:00'))->writableClassIds());

        $this->assertSame([$this->class->id], $writable($this->teacher));
        $this->assertSame([$this->class->id], $writable($this->coTeacher));
        $this->assertSame([], $writable($this->observer));
    }
}

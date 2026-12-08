<?php

namespace Tests\Feature\Lessons;

use App\Models\Lesson;
use App\Models\LessonPlan;
use App\Models\LessonReminder;
use App\Models\LessonStatus;
use App\Models\LessonSummary;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Lessons\LessonReminders;
use App\Services\Lessons\ShiftLessonPlanning;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Tests\Feature\Lessons\Concerns\BuildsLessonFixtures;
use Tests\TestCase;

/**
 * Issue #76 — «Lembretes pessoais das aulas»: um lembrete POR PROFESSOR e POR
 * AULA, privado do titular. Antes era `lesson_summaries.private_notes`, uma
 * coluna partilhada que qualquer professor da turma recebia e podia substituir.
 *
 * Os textos-sentinela procuram-se na RESPOSTA INTEIRA (a página Inertia vai
 * serializada no HTML), não numa chave: o que se prova é que o texto de um
 * professor não chega a outro em NENHUM campo de NENHUMA resposta.
 */
class LessonPersonalRemindersTest extends TestCase
{
    use BuildsLessonFixtures, RefreshDatabase;

    private const MINE = 'LEMBRETE-ALFA-7731';

    private const THEIRS = 'LEMBRETE-BETA-9042';

    private User $coTeacher;

    private User $observer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-09-15 10:00:00', 'Europe/Lisbon'));
        $this->bootLessonFixtures();

        $this->coTeacher = $this->memberOfClass('co_teacher');
        $this->observer = $this->memberOfClass('observer');
    }

    // ------------------------------------------------------ 1. conta pessoal

    #[Test]
    public function a_teacher_saves_rereads_and_clears_their_reminder_without_creating_a_summary(): void
    {
        $lesson = $this->makeLesson();

        $this->save($this->teacher, $lesson, ['content' => '', 'private_notes' => self::MINE])->assertSessionHasNoErrors();

        // Um lembrete sozinho não cria linha de sumário nem prepara a aula.
        $this->assertSame(0, LessonSummary::withoutGlobalScopes()->count());
        $this->assertSame(LessonStatus::Preparation, Lesson::withoutGlobalScopes()->findOrFail($lesson->id)->status);
        $reminder = LessonReminder::withoutGlobalScopes()->sole();
        $this->assertSame([$this->teacher->id, self::MINE], [$reminder->user_id, $reminder->body]);

        $this->open($this->teacher, $lesson)->assertInertia(fn ($page) => $page
            ->where('lesson.personal_reminder', self::MINE)
            ->where('lesson.status', 'preparation')
            ->where('lesson.summary', null)
            ->missing('lesson.summary.private_notes'));

        // Reescrever substitui; vazio ou só espaços apaga.
        $this->save($this->teacher, $lesson, ['content' => '', 'private_notes' => 'Novo texto.']);
        $this->assertSame('Novo texto.', LessonReminder::withoutGlobalScopes()->sole()->body);

        $this->save($this->teacher, $lesson, ['content' => '', 'private_notes' => '   ']);
        $this->assertSame(0, LessonReminder::withoutGlobalScopes()->count());
        $this->open($this->teacher, $lesson)->assertInertia(fn ($page) => $page->where('lesson.personal_reminder', null));
    }

    #[Test]
    public function saving_the_reminder_does_not_bump_the_summary_version_of_a_colleague(): void
    {
        $lesson = $this->makeLesson();
        $this->save($this->teacher, $lesson, ['content' => 'Plano.']);
        $version = $this->summaryVersion($lesson);

        $this->save($this->coTeacher, $lesson, ['content' => 'Plano.', 'private_notes' => self::THEIRS], $version);

        $this->assertSame($version + 1, $this->summaryVersion($lesson), 'O guardar do sumário sobe uma vez; o lembrete, por si, não sobe nada.');
        $this->inTenant($this->organization, function () use ($lesson): void {
            $reminders = app(LessonReminders::class);
            $reminders->save($lesson, $this->teacher, self::MINE);
        });
        $this->assertSame($version + 1, $this->summaryVersion($lesson));
    }

    // ------------------------------------------------ 2. dois professores

    #[Test]
    public function two_teachers_have_independent_reminders_and_nobody_receives_the_others(): void
    {
        $previous = $this->makeLesson(['starts_at' => '2026-10-06 09:30:00']);
        $lesson = $this->makeLesson(['starts_at' => '2026-10-08 09:30:00']);

        $this->save($this->teacher, $previous, ['content' => 'Plano de terça.', 'private_notes' => self::MINE]);
        $this->save($this->coTeacher, $previous, ['content' => 'Plano de terça.', 'private_notes' => self::THEIRS]);
        $this->save($this->teacher, $lesson, ['content' => '', 'private_notes' => self::MINE.' hoje']);
        $this->save($this->coTeacher, $lesson, ['content' => '', 'private_notes' => self::THEIRS.' hoje']);

        // Gravar o formulário de um não mexe no do outro.
        $this->assertSame(
            [self::MINE.' hoje', self::THEIRS.' hoje'],
            LessonReminder::withoutGlobalScopes()->where('lesson_id', $lesson->id)->orderBy('user_id')->pluck('body')->all(),
        );

        foreach ([[$this->teacher, self::MINE, self::THEIRS], [$this->coTeacher, self::THEIRS, self::MINE]] as [$viewer, $own, $other]) {
            $page = $this->open($viewer, $lesson)->assertOk();
            $this->assertStringContainsString($own.' hoje', $page->getContent(), 'O próprio vê o seu.');
            $this->assertStringNotContainsString($other, $page->getContent(), 'Nunca o do outro, em campo nenhum.');

            // «Basear no sumário anterior»: só o do próprio, nessa aula anterior.
            $base = $this->actingAsMember($viewer)->get("/lessons/{$lesson->ulid}/previous-summary")->assertOk();
            $this->assertSame($own, $base->json('private_notes'));
            $this->assertStringNotContainsString($other, $base->getContent());

            // O contexto «Aula anterior» nunca leva lembretes de ninguém.
            $context = $this->actingAsMember($viewer)->get("/lessons/{$lesson->ulid}/preparation-context")->assertOk();
            $this->assertStringNotContainsString(self::MINE, $context->getContent());
            $this->assertStringNotContainsString(self::THEIRS, $context->getContent());
        }
    }

    #[Test]
    public function an_observer_receives_no_reminders_and_cannot_touch_anyone_elses(): void
    {
        $lesson = $this->makeLesson();
        $this->save($this->teacher, $lesson, ['content' => '', 'private_notes' => self::MINE]);
        $this->save($this->coTeacher, $lesson, ['content' => '', 'private_notes' => self::THEIRS]);

        $page = $this->open($this->observer, $lesson)->assertOk();
        $this->assertStringNotContainsString(self::MINE, $page->getContent());
        $this->assertStringNotContainsString(self::THEIRS, $page->getContent());
        $this->assertNull($this->personalReminderOf($page));

        // O sumário é da turma: um observador não o grava (product-direction §9.1)...
        $this->save($this->observer, $lesson, ['content' => '', 'private_notes' => 'Do observador.'])->assertForbidden();
        $this->assertSame(2, LessonReminder::withoutGlobalScopes()->count());

        // ...mas o lembrete é pessoal, e a rota própria grava SÓ o dele.
        $this->actingAsMember($this->observer)->put("/lessons/{$lesson->ulid}/reminder", ['private_notes' => 'Do observador.'])->assertSessionHasNoErrors();
        $this->assertSame(3, LessonReminder::withoutGlobalScopes()->count());
        $this->assertSame(
            [self::MINE, self::THEIRS],
            LessonReminder::withoutGlobalScopes()->whereIn('user_id', [$this->teacher->id, $this->coTeacher->id])->orderBy('user_id')->pluck('body')->all(),
        );
    }

    #[Test]
    public function saving_without_the_reminder_key_leaves_every_reminder_untouched(): void
    {
        $lesson = $this->makeLesson();
        $this->save($this->teacher, $lesson, ['content' => '', 'private_notes' => self::MINE]);

        // O PATCH só do texto (o editor da semana) não manda a chave.
        $this->actingAsMember($this->teacher)->patch("/lessons/{$lesson->ulid}/summary/content", [
            'content' => 'Só o texto.',
            'summary_version' => $this->summaryVersion($lesson),
        ])->assertSessionHasNoErrors();

        $this->assertSame(self::MINE, LessonReminder::withoutGlobalScopes()->sole()->body);
    }

    #[Test]
    public function the_organization_owner_who_does_not_teach_the_class_has_no_access(): void
    {
        // Outra turma da mesma organização, de outro professor: o dono da
        // organização (o `teacher` do cenário) não a leciona.
        $otherClass = $this->inTenant($this->organization, function (): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create(['academic_year_id' => $this->schoolClass->academic_year_id]);
            $class->teachers()->attach($this->coTeacher, ['role' => 'owner']);

            return $class;
        });
        $lesson = $this->makeLesson(['class_id' => $otherClass->id]);
        $this->save($this->coTeacher, $lesson, ['content' => '', 'private_notes' => self::THEIRS]);

        $this->actingAsMember($this->teacher)->get("/lessons/{$lesson->ulid}")->assertForbidden();
        $this->actingAsMember($this->teacher)->get("/lessons/{$lesson->ulid}/previous-summary")->assertForbidden();
        $this->actingAsMember($this->teacher)->put("/lessons/{$lesson->ulid}/summary", [
            'content' => '', 'private_notes' => 'Intrusão.', 'summary_version' => $this->summaryVersion($lesson),
        ])->assertForbidden();

        $this->assertSame(self::THEIRS, LessonReminder::withoutGlobalScopes()->sole()->body);
    }

    // ----------------------------------------------- 3. outra organização

    #[Test]
    public function a_lesson_of_another_organization_is_not_reachable(): void
    {
        $stranger = User::factory()->create();
        $foreign = $stranger->personalOrganization();
        $foreignClass = $this->inTenant($foreign, function () use ($foreign, $stranger): SchoolClass {
            $class = SchoolClass::factory()->recycle($foreign)->create();
            $class->teachers()->attach($stranger, ['role' => 'owner']);

            return $class;
        });
        $foreignLesson = $this->inTenant($foreign, fn (): Lesson => Lesson::create([
            'class_id' => $foreignClass->id,
            'starts_at' => '2026-10-08 09:30:00',
            'ends_at' => '2026-10-08 10:20:00',
            'status' => LessonStatus::Preparation,
            'created_by' => $stranger->id,
        ]));
        $this->inTenant($foreign, fn () => LessonReminder::create(['lesson_id' => $foreignLesson->id, 'user_id' => $stranger->id, 'body' => self::THEIRS]));

        $this->actingAsMember($this->teacher)->get("/lessons/{$foreignLesson->ulid}")->assertNotFound();
        $this->actingAsMember($this->teacher)->put("/lessons/{$foreignLesson->ulid}/summary", [
            'content' => '', 'private_notes' => 'Intrusão.', 'summary_version' => 0,
        ])->assertNotFound();
    }

    // ----------------------------------------------------- 4. reatribuição

    #[Test]
    public function reassigning_the_class_never_transfers_a_reminder(): void
    {
        $lesson = $this->makeLesson();
        $this->save($this->teacher, $lesson, ['content' => '', 'private_notes' => self::MINE]);
        $row = LessonReminder::withoutGlobalScopes()->sole();

        // O professor A sai da turma e entra B como responsável.
        $newcomer = User::factory()->create();
        $this->organization->members()->attach($newcomer, ['joined_at' => now()]);
        $this->inTenant($this->organization, function () use ($newcomer): void {
            $this->schoolClass->teachers()->detach($this->teacher);
            $this->schoolClass->teachers()->attach($newcomer, ['role' => 'owner']);
        });

        $page = $this->open($newcomer, $lesson)->assertOk();
        $this->assertStringNotContainsString(self::MINE, $page->getContent());
        $this->assertNull($this->personalReminderOf($page));

        // A linha de A mantém-se intacta, com o seu titular.
        $kept = LessonReminder::withoutGlobalScopes()->sole();
        $this->assertSame([$row->id, $this->teacher->id, self::MINE], [$kept->id, $kept->user_id, $kept->body]);

        // Quem volta reencontra o seu.
        $this->inTenant($this->organization, fn () => $this->schoolClass->teachers()->attach($this->teacher, ['role' => 'co_teacher']));
        $this->assertSame(self::MINE, $this->personalReminderOf($this->open($this->teacher, $lesson)));
    }

    // -------------------------------------------------------- 5. continuidade

    #[Test]
    public function a_closed_occurrence_hands_every_teachers_reminder_down_with_their_owner(): void
    {
        $first = $this->makeLesson(['starts_at' => '2026-10-08 09:30:00']);
        $second = $this->makeLesson(['starts_at' => '2026-10-15 09:30:00']);
        $this->save($this->teacher, $first, ['content' => 'Plano.', 'private_notes' => self::MINE]);
        $this->save($this->coTeacher, $first, ['content' => 'Plano.', 'private_notes' => self::THEIRS]);

        $this->actingAsMember($this->teacher)
            ->post("/lessons/{$first->ulid}/outcome", ['outcome' => 'teacher_absent', 'reason' => 'training'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, LessonReminder::withoutGlobalScopes()->where('lesson_id', $first->id)->count());
        $this->assertSame(
            [[$this->teacher->id, self::MINE], [$this->coTeacher->id, self::THEIRS]],
            LessonReminder::withoutGlobalScopes()->where('lesson_id', $second->id)->orderBy('user_id')->get()
                ->map(fn (LessonReminder $reminder): array => [$reminder->user_id, $reminder->body])->all(),
        );
        $this->assertSame('Plano.', LessonSummary::withoutGlobalScopes()->where('lesson_id', $second->id)->sole()->content);

        // Cada um vê só o seu na aula de destino.
        $page = $this->open($this->coTeacher, $second)->assertOk();
        $this->assertSame(self::THEIRS, $this->personalReminderOf($page));
        $this->assertStringNotContainsString(self::MINE, $page->getContent());
    }

    #[Test]
    public function without_a_following_lesson_the_reminders_stay_on_the_last_one_and_never_enter_the_plan_text(): void
    {
        $only = $this->makeLesson(['starts_at' => '2026-10-08 09:30:00']);
        $this->save($this->teacher, $only, ['content' => 'Plano partilhado.', 'private_notes' => self::MINE]);
        $this->save($this->coTeacher, $only, ['content' => 'Plano partilhado.', 'private_notes' => self::THEIRS]);

        $this->actingAsMember($this->teacher)
            ->post("/lessons/{$only->ulid}/outcome", ['outcome' => 'teacher_absent', 'reason' => 'training'])
            ->assertSessionHasNoErrors();

        $plan = LessonPlan::withoutGlobalScopes()->where('lesson_id', $only->id)->sole();
        $this->assertStringContainsString('Plano partilhado.', $plan->planned_summary);
        $this->assertStringNotContainsString(self::MINE, $plan->planned_summary);
        $this->assertStringNotContainsString(self::THEIRS, $plan->planned_summary);
        $this->assertSame(2, LessonReminder::withoutGlobalScopes()->where('lesson_id', $only->id)->count());

        $page = $this->open($this->coTeacher, $only)->assertOk();
        $this->assertSame(self::THEIRS, $this->personalReminderOf($page));
        $this->assertStringNotContainsString(self::MINE, $page->getContent());
    }

    #[Test]
    public function only_reminders_and_no_text_leave_the_plan_untouched_when_nothing_follows(): void
    {
        $only = $this->makeLesson(['starts_at' => '2026-10-08 09:30:00']);
        $this->save($this->teacher, $only, ['content' => '', 'private_notes' => self::MINE]);

        $this->actingAsMember($this->teacher)
            ->post("/lessons/{$only->ulid}/outcome", ['outcome' => 'teacher_absent', 'reason' => 'training'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, LessonPlan::withoutGlobalScopes()->count());
        $this->assertSame(self::MINE, LessonReminder::withoutGlobalScopes()->sole()->body);
    }

    #[Test]
    public function the_planning_trace_only_ever_carries_the_actors_own_reminder(): void
    {
        $first = $this->makeLesson(['starts_at' => '2026-10-08 09:30:00']);
        $second = $this->makeLesson(['starts_at' => '2026-10-15 09:30:00']);
        $this->save($this->teacher, $first, ['content' => 'Plano.', 'private_notes' => self::MINE]);
        $this->save($this->coTeacher, $first, ['content' => 'Plano.', 'private_notes' => self::THEIRS]);

        $trace = $this->inTenant($this->organization, fn (): array => DB::transaction(
            fn (): array => app(ShiftLessonPlanning::class)->from(Lesson::findOrFail($first->id), $this->teacher),
        ));

        $serialised = (string) json_encode($trace['moves'][0]['values']);
        $this->assertStringContainsString(self::MINE, $serialised);
        $this->assertStringNotContainsString(self::THEIRS, $serialised);
        $this->assertSame(self::MINE, $trace['moves'][0]['values']['private_notes']);
        // E os dois desceram, cada um com o seu titular.
        $this->assertSame(2, LessonReminder::withoutGlobalScopes()->where('lesson_id', $second->id)->count());
    }

    // ------------------------------------------------------------ 6. legado

    #[Test]
    public function an_ownerless_legacy_reminder_is_never_served_and_a_legacy_plan_paragraph_is_cut(): void
    {
        $lesson = $this->makeLesson();
        $this->inTenant($this->organization, function () use ($lesson): void {
            LessonReminder::create(['lesson_id' => $lesson->id, 'user_id' => null, 'body' => 'LEGADO-SEM-TITULAR']);
            LessonPlan::create([
                'lesson_id' => $lesson->id,
                'planned_summary' => "PLANO-PENDENTE-VISIVEL\n\nNotas privadas: LEGADO-NO-PLANO",
                'created_by' => $this->teacher->id,
            ]);
        });

        foreach ([$this->teacher, $this->coTeacher, $this->observer] as $viewer) {
            $page = $this->open($viewer, $lesson)->assertOk();
            $this->assertStringNotContainsString('LEGADO-SEM-TITULAR', $page->getContent());
            $this->assertStringNotContainsString('LEGADO-NO-PLANO', $page->getContent());
            $this->assertStringContainsString('PLANO-PENDENTE-VISIVEL', $page->getContent());
            $this->assertNull($this->personalReminderOf($page));
        }

        // Estruturalmente a aula leva lembretes (não é «vazia»), mas o texto nunca sai da porta.
        $this->inTenant($this->organization, function () use ($lesson): void {
            $reminders = app(LessonReminders::class);
            $this->assertTrue($reminders->lessonHasAny($lesson));
            $this->assertSame([$lesson->id], $reminders->lessonIdsWithAny([$lesson->id]));
            $this->assertNull($reminders->for($lesson, $this->teacher));
        });
    }

    #[Test]
    public function a_lesson_with_only_reminders_is_never_treated_as_empty(): void
    {
        $slot = $this->makeSlot();
        $lesson = $this->makeLesson(['recurring_lesson_slot_id' => $slot->id, 'origin' => 'schedule']);
        $this->save($this->coTeacher, $lesson, ['content' => '', 'private_notes' => self::THEIRS]);

        $this->assertTrue($this->inTenant($this->organization, fn (): bool => Lesson::query()->withExists('reminders')->findOrFail($lesson->id)->carriesContent()));
    }

    // ------------------------------------------------------- 7. migração

    #[Test]
    public function the_migration_moves_legacy_notes_to_the_single_owner_and_leaves_the_rest_without_a_holder(): void
    {
        $single = $this->legacyLesson($this->schoolClass, '2026-10-08 09:30:00', "  Texto exato — com acentos, ç e\nquebras de linha.  \n");

        $twoOwners = $this->classWithOwners(['owner', 'owner']);
        $double = $this->legacyLesson($twoOwners, '2026-10-08 09:30:00', 'Dois responsáveis.');

        $noOwner = $this->classWithOwners(['co_teacher']);
        $none = $this->legacyLesson($noOwner, '2026-10-08 09:30:00', 'Sem responsável.');

        $blank = $this->legacyLesson($this->schoolClass, '2026-10-15 09:30:00', "   \n");
        $versionBefore = Lesson::withoutGlobalScopes()->whereKey($single->id)->value('summary_version');
        $updatedBefore = DB::table('lesson_summaries')->where('lesson_id', $single->id)->value('updated_at');

        $this->migration()->up();

        $this->assertSame(
            [$this->teacher->id, "  Texto exato — com acentos, ç e\nquebras de linha.  \n"],
            $this->reminderOf($single),
        );
        $this->assertSame([null, 'Dois responsáveis.'], $this->reminderOf($double));
        $this->assertSame([null, 'Sem responsável.'], $this->reminderOf($none));
        // Só espaços: nada a preservar, mas a coluna esvazia-se igual.
        $this->assertNull($this->reminderOf($blank));
        $this->assertSame(3, DB::table('lesson_reminders')->count());

        // A coluna antiga fica vazia, sem mexer no `updated_at` do sumário nem na versão da aula.
        $this->assertSame(0, DB::table('lesson_summaries')->whereNotNull('private_notes')->count());
        $this->assertSame($updatedBefore, DB::table('lesson_summaries')->where('lesson_id', $single->id)->value('updated_at'));
        $this->assertEquals($versionBefore, Lesson::withoutGlobalScopes()->whereKey($single->id)->value('summary_version'));

        // Idempotente: uma segunda corrida não duplica nada.
        $this->migration()->up();
        $this->assertSame(3, DB::table('lesson_reminders')->count());
    }

    #[Test]
    public function the_migration_rollback_refuses_to_pour_personal_reminders_back_into_the_shared_column(): void
    {
        $single = $this->legacyLesson($this->schoolClass, '2026-10-08 09:30:00', 'Texto do titular único.');
        $this->migration()->up();

        $bare = $this->makeLesson(['starts_at' => '2026-10-15 09:30:00']);
        $this->inTenant($this->organization, function () use ($bare): void {
            LessonReminder::create(['lesson_id' => $bare->id, 'user_id' => $this->coTeacher->id, 'body' => 'Do colega.']);
            LessonReminder::create(['lesson_id' => $bare->id, 'user_id' => $this->teacher->id, 'body' => 'Do titular.']);
        });

        try {
            $this->migration()->down();
            $this->fail('A reversão com lembretes gravados tem de ser recusada.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('lesson-reminders-recovery.md', $exception->getMessage());
        }

        // Nada mudou: a tabela e os três lembretes continuam, cada um com o seu
        // titular, e a coluna partilhada continua vazia.
        $this->assertTrue(Schema::hasTable('lesson_reminders'));
        $this->assertSame(3, DB::table('lesson_reminders')->count());
        $this->assertSame([$this->teacher->id, 'Texto do titular único.'], $this->reminderOf($single));
        $this->assertSame(0, DB::table('lesson_summaries')->whereNotNull('private_notes')->count());
        $this->assertSame(0, DB::table('lesson_summaries')->where('lesson_id', $bare->id)->count());
    }

    // --------------------------------------- 9. relatórios e IA nunca a leem

    #[Test]
    public function reports_and_the_ai_layer_never_touch_the_reminders(): void
    {
        $roots = [
            base_path('app/Services/Ai'),
            base_path('app/Services/Reporting'),
            base_path('app/Domain/Reporting'),
            base_path('app/Http/Controllers/Reports'),
            base_path('app/Http/Controllers/InstitutionAiController.php'),
        ];
        $forbidden = ['LessonReminder', 'lesson_reminders', 'personal_reminder', 'private_notes', 'lesson_summaries'];
        $offenders = [];

        foreach ($roots as $root) {
            $files = is_file($root) ? [$root] : array_map(
                fn ($file): string => $file->getPathname(),
                iterator_to_array((new Finder)->files()->in($root)->name('*.php'), false),
            );

            foreach ($files as $file) {
                $source = (string) file_get_contents($file);

                foreach ($forbidden as $needle) {
                    if (str_contains($source, $needle)) {
                        $offenders[] = Str::after($file, base_path().DIRECTORY_SEPARATOR).' → '.$needle;
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'Lembretes pessoais nunca entram em relatórios nem no contexto enviado à IA.');
    }

    // ----------------------------------------------------------------- apoio

    private function memberOfClass(string $role): User
    {
        $user = User::factory()->create();
        $this->organization->members()->attach($user, ['joined_at' => now()]);
        $this->inTenant($this->organization, fn () => $this->schoolClass->teachers()->attach($user, ['role' => $role]));

        return $user;
    }

    private function actingAsMember(User $user): self
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->organization->id]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function save(User $user, Lesson $lesson, array $payload, ?int $version = null): TestResponse
    {
        return $this->actingAsMember($user)->put("/lessons/{$lesson->ulid}/summary", $payload + [
            'summary_version' => $version ?? $this->summaryVersion($lesson),
        ]);
    }

    private function open(User $user, Lesson $lesson): TestResponse
    {
        return $this->actingAsMember($user)->get("/lessons/{$lesson->ulid}");
    }

    private function personalReminderOf(TestResponse $response): ?string
    {
        $reminder = null;
        $response->assertInertia(function ($page) use (&$reminder) {
            $reminder = $page->toArray()['props']['lesson']['personal_reminder'] ?? null;

            return $page;
        });

        return $reminder;
    }

    /**
     * @param  list<string>  $roles
     */
    private function classWithOwners(array $roles): SchoolClass
    {
        return $this->inTenant($this->organization, function () use ($roles): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create(['academic_year_id' => $this->schoolClass->academic_year_id]);

            foreach ($roles as $role) {
                $user = User::factory()->create();
                $this->organization->members()->attach($user, ['joined_at' => now()]);
                $class->teachers()->attach($user, ['role' => $role]);
            }

            return $class;
        });
    }

    /**
     * Uma aula com o estado de ANTES desta versão: as notas na coluna do
     * sumário, escritas sem modelos.
     */
    private function legacyLesson(SchoolClass $class, string $startsAt, string $notes): Lesson
    {
        $lesson = $this->makeLesson(['class_id' => $class->id, 'starts_at' => $startsAt]);
        $now = now()->subDay()->toDateTimeString();

        DB::table('lesson_summaries')->insert([
            'ulid' => (string) Str::ulid(),
            'organization_id' => $this->organization->id,
            'lesson_id' => $lesson->id,
            'content' => 'Sumário.',
            'private_notes' => $notes,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $lesson;
    }

    /**
     * @return array{0: int|null, 1: string}|null
     */
    private function reminderOf(Lesson $lesson): ?array
    {
        $row = DB::table('lesson_reminders')->where('lesson_id', $lesson->id)->first();

        return $row === null ? null : [$row->user_id === null ? null : (int) $row->user_id, $row->body];
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_02_000100_create_lesson_reminders_table.php');
    }
}

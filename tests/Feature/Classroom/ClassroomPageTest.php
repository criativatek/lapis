<?php

namespace Tests\Feature\Classroom;

use App\Models\AttendanceStatus;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Lesson;
use App\Models\LessonAttendance;
use App\Models\LessonPlan;
use App\Models\LessonReminder;
use App\Models\LessonStatus;
use App\Models\LessonSummary;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Lessons\Concerns\BuildsLessonFixtures;
use Tests\TestCase;

/**
 * Sala de Aula (Fase 1, experimental): a flag, o contexto facultativo de uma aula
 * e — sobretudo — o que NÃO sai do servidor, porque tudo o que a página recebe
 * pode acabar projetado com o ecrã duplicado.
 */
class ClassroomPageTest extends TestCase
{
    use BuildsLessonFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLessonFixtures();
    }

    private function enable(bool $on = true): void
    {
        config(['lapis.classroom.enabled' => $on]);
    }

    #[Test]
    public function the_page_does_not_exist_while_the_flag_is_off(): void
    {
        $this->enable(false);

        $this->asTeacher()->get('/sala-de-aula')->assertNotFound();
        $this->asTeacher()->get('/sala-de-aula?aula='.$this->makeLesson()->ulid)->assertNotFound();
    }

    #[Test]
    public function the_flag_is_off_by_default(): void
    {
        // Sem a variável, a configuração dá `false`. Não lê nenhum .env real: tira a
        // variável do processo, volta a ler o ficheiro de configuração e repõe tudo.
        $saved = [getenv('CLASSROOM_ENABLED'), $_ENV['CLASSROOM_ENABLED'] ?? null, $_SERVER['CLASSROOM_ENABLED'] ?? null];
        putenv('CLASSROOM_ENABLED');
        unset($_ENV['CLASSROOM_ENABLED'], $_SERVER['CLASSROOM_ENABLED']);

        try {
            $config = require base_path('config/lapis.php');
            $this->assertFalse($config['classroom']['enabled']);
        } finally {
            if ($saved[0] !== false) {
                putenv('CLASSROOM_ENABLED='.$saved[0]);
            }
            if ($saved[1] !== null) {
                $_ENV['CLASSROOM_ENABLED'] = $saved[1];
            }
            if ($saved[2] !== null) {
                $_SERVER['CLASSROOM_ENABLED'] = $saved[2];
            }
        }
    }

    #[Test]
    public function the_production_template_never_switches_it_on(): void
    {
        // O .env.example é o modelo de produção: a variável só pode lá estar comentada.
        $lines = preg_split('/\R/', (string) file_get_contents(base_path('.env.example'))) ?: [];
        $active = array_values(array_filter($lines, fn (string $line): bool => (bool) preg_match('/^\s*CLASSROOM_ENABLED\s*=/', $line)));

        $this->assertSame([], $active);
    }

    #[Test]
    public function guests_are_sent_to_the_login(): void
    {
        $this->enable();

        $this->get('/sala-de-aula')->assertRedirect('/login');
    }

    #[Test]
    public function it_works_without_any_lesson(): void
    {
        $this->enable();

        $this->asTeacher()->get('/sala-de-aula')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('classroom/Index')
                ->where('context', null)
                ->where('storage_scope', fn (string $scope): bool => strlen($scope) === 20 && ctype_xdigit($scope)));
    }

    #[Test]
    public function the_storage_scope_differs_per_person_and_never_carries_the_identity(): void
    {
        $this->enable();

        $mine = $this->asTeacher()->get('/sala-de-aula')->viewData('page')['props']['storage_scope'];
        $other = User::factory()->create();
        $theirs = $this->actingAs($other)->withSession(['organization_id' => $other->personalOrganization()->id])
            ->get('/sala-de-aula')->viewData('page')['props']['storage_scope'];

        $this->assertNotSame($mine, $theirs);
        // Um hash opaco: não é o id nem o e-mail de ninguém, e não deixa ler a organização.
        $this->assertNotSame((string) $this->teacher->getKey(), $mine);
        $this->assertStringNotContainsString((string) $this->teacher->email, $mine);
        $this->assertStringNotContainsString($this->organization->ulid, $mine);
        // Um HMAC com a chave da aplicação: sem ela não se reconstrói a partir do id e do ulid.
        $this->assertNotSame(substr(hash('sha256', $this->teacher->getKey().'|'.$this->organization->ulid), 0, 20), $mine);
    }

    #[Test]
    public function a_lesson_brings_only_what_belongs_to_the_class_and_the_teacher(): void
    {
        $this->enable();
        $lesson = $this->makeLesson();
        $this->enroll('Aluna Exemplo');
        $this->inTenant($this->organization, function () use ($lesson): void {
            LessonSummary::create(['lesson_id' => $lesson->id, 'content' => 'Leitura orientada de um texto narrativo.', 'homework' => 'Questões 4 a 6.']);
            LessonReminder::create(['lesson_id' => $lesson->id, 'user_id' => $this->teacher->id, 'body' => 'Lembrete privado que nunca se projeta']);
        });

        $response = $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertOk();

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('classroom/Index')
            ->where('context.lesson_ulid', $lesson->ulid)
            ->where('context.class_label', $this->schoolClass->label)
            ->where('context.summary', 'Leitura orientada de um texto narrativo.')
            ->where('context.homework', 'Questões 4 a 6.')
            ->where('context.summary_is_planned', false)
            ->where('context.lesson_url', route('lessons.show', $lesson))
            ->etc());

        $context = $response->viewData('page')['props']['context'];
        $this->assertSame(
            ['class_label', 'date_label', 'ends_at', 'homework', 'lesson_number', 'lesson_ulid', 'lesson_url', 'subject', 'summary', 'summary_is_planned'],
            collect(array_keys($context))->sort()->values()->all(),
        );

        $payload = json_encode($response->viewData('page')['props'], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Aluna Exemplo', $payload);
        $this->assertStringNotContainsString('Lembrete privado', $payload);
    }

    #[Test]
    public function nothing_individual_reaches_the_page_even_when_the_lesson_has_it(): void
    {
        // A aula e a turma cheias do que nunca se projeta: assiduidade, um registo com
        // texto sensível (saúde, contacto, morada) e o número de aluno. Tudo com marcas
        // únicas, procuradas em TODAS as props da página — as partilhadas também.
        $this->enable();
        $lesson = $this->makeLesson();
        // Nomes com marcas que o faker nunca gera (o nome do docente é aleatório e podia ser «Duarte…»).
        $present = $this->enroll('Qzbeatriz Marcadora');
        $absent = $this->enroll('Qzduarte Marcador');
        $this->inTenant($this->organization, function () use ($lesson, $present, $absent): void {
            $present->student->identity->update(['school_number' => '20269990001']);
            LessonAttendance::create(['lesson_id' => $lesson->id, 'enrollment_id' => $present->id, 'student_id' => $present->student_id, 'status' => AttendanceStatus::Present, 'updated_by' => $this->teacher->id]);
            LessonAttendance::create(['lesson_id' => $lesson->id, 'enrollment_id' => $absent->id, 'student_id' => $absent->student_id, 'status' => AttendanceStatus::Absent, 'updated_by' => $this->teacher->id]);
            EvidenceRecord::create([
                'class_id' => $this->schoolClass->id,
                'enrollment_id' => $absent->id,
                'kind' => EvidenceKind::Difficulty,
                'occurred_at' => '2026-10-08',
                'description' => 'Observação privada MARCA-OBS: acompanhamento médico, contacto 912000111.',
                'created_by' => $this->teacher->id,
            ]);
            LessonSummary::create(['lesson_id' => $lesson->id, 'content' => 'Leitura orientada.', 'homework' => null]);
        });

        $props = $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertOk()->viewData('page')['props'];
        $json = json_encode($props, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        foreach (['Qzbeatriz', 'Qzduarte', 'Marcador', '20269990001', 'MARCA-OBS', '912000111', 'médico', $present->ulid, $absent->ulid, $present->student->ulid] as $marker) {
            $this->assertStringNotContainsString($marker, $json, "«{$marker}» chegou à página da Sala de Aula.");
        }
    }

    #[Test]
    public function the_classrooms_own_props_never_carry_the_teachers_name_or_email(): void
    {
        // As props partilhadas trazem a sessão (`auth.user`), como em toda a aplicação:
        // o que se fixa aqui é o que a Sala pede para o ecrã. O que o ecrã mostra está
        // fixado no Vitest.
        $this->enable();
        $lesson = $this->makeLesson();
        $this->teacher->forceFill(['name' => 'Docente Marcadora', 'email' => 'docente.marcadora@example.test'])->save();

        $props = $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertOk()->viewData('page')['props'];
        $json = json_encode([$props['context'], $props['storage_scope']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $this->assertNotNull($props['context']);
        $this->assertStringNotContainsString('Marcadora', $json);
        $this->assertStringNotContainsString('docente.marcadora@example.test', $json);
    }

    #[Test]
    public function the_planned_summary_is_used_without_its_private_notes(): void
    {
        $this->enable();
        $lesson = $this->makeLesson();
        $this->inTenant($this->organization, fn () => LessonPlan::create([
            'lesson_id' => $lesson->id,
            'planned_summary' => "Texto argumentativo: tese e argumentos.\n\nNotas privadas: falar com a família de um aluno.",
            'created_by' => $this->teacher->id,
        ]));

        $context = $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertOk()->viewData('page')['props']['context'];

        $this->assertStringContainsString('Texto argumentativo', (string) $context['summary']);
        $this->assertTrue($context['summary_is_planned']);
        $this->assertStringNotContainsString('Notas privadas', (string) $context['summary']);
        $this->assertStringNotContainsString('família', (string) $context['summary']);
    }

    #[Test]
    public function a_lesson_from_another_organization_is_not_found(): void
    {
        $this->enable();
        $stranger = User::factory()->create();
        $theirs = $stranger->personalOrganization();
        $this->subscribeToPro($theirs);
        $lesson = $this->inTenant($theirs, function () use ($theirs, $stranger): Lesson {
            $class = SchoolClass::factory()->recycle($theirs)->create();

            return Lesson::create([
                'class_id' => $class->id,
                'starts_at' => '2026-10-08 08:15:00',
                'ends_at' => '2026-10-08 09:05:00',
                'status' => LessonStatus::Preparation,
                'created_by' => $stranger->id,
            ]);
        });

        $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertNotFound();
        $this->asTeacher()->get('/sala-de-aula?aula=01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    }

    #[Test]
    public function a_colleague_who_does_not_teach_the_class_gets_nothing(): void
    {
        $this->enable();
        $lesson = $this->makeLesson();
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);

        $this->actingAs($colleague)->withSession(['organization_id' => $this->organization->id])
            ->get('/sala-de-aula?aula='.$lesson->ulid)->assertNotFound();
    }

    #[Test]
    public function without_the_lessons_module_a_lesson_is_not_found_but_the_timer_still_works(): void
    {
        $this->enable();
        $lesson = $this->makeLesson();
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->delete();

        $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertNotFound();
        $this->asTeacher()->get('/sala-de-aula')->assertOk();
    }

    #[Test]
    public function a_malformed_lesson_parameter_is_simply_ignored(): void
    {
        $this->enable();

        $this->asTeacher()->get('/sala-de-aula?aula[]=x')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('context', null)->etc());
    }

    #[Test]
    public function the_lesson_page_offers_the_classroom_only_with_the_flag_on(): void
    {
        $lesson = $this->makeLesson();

        $this->enable(false);
        $this->asTeacher()->get('/lessons/'.$lesson->ulid)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lesson.classroom_url', null)->etc());

        $this->enable();
        $this->asTeacher()->get('/lessons/'.$lesson->ulid)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lesson.classroom_url', route('classroom.index', ['aula' => $lesson->ulid]))->etc());
    }

    #[Test]
    public function nothing_is_written_by_opening_it(): void
    {
        $this->enable();
        $lesson = $this->makeLesson();
        $before = $this->inTenant($this->organization, fn (): array => [Lesson::count(), LessonSummary::count(), LessonPlan::count(), Organization::count()]);

        $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertOk();

        $this->assertSame($before, $this->inTenant($this->organization, fn (): array => [Lesson::count(), LessonSummary::count(), LessonPlan::count(), Organization::count()]));
    }
}

<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A FICHA INDIVIDUAL do aluno acompanhado (E13, contributo 1, decisão 5): o resumo só de
 * leitura no topo da página do aluno. Não abre nada que a página não abrisse já: o ano, as
 * potencialidades e os interesses SÓ das turmas que quem lê leciona (CHARACTERISATION), as
 * contagens da fatia do diário (SUPPORT_STUDENT_SLICE) e o resumo do horário.
 *
 * O relógio fixa-se ANTES dos dados (2026-10-15). Só dados fictícios.
 */
class StudentProfileTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $professional;

    private User $colleague;

    private Organization $school;

    private SchoolClass $taughtByProfessional;

    private SchoolClass $notTaught;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Titular Fictícia');
        $this->professional = $this->plainUser('Profissional de Apoio Fictícia');
        $this->colleague = $this->plainUser('Colega de Apoio Fictício');

        $this->school = $this->institution($this->head, [$this->teacher, $this->professional, $this->colleague]);
        $this->taughtByProfessional = $this->makeClass($this->school, '7.º B', [$this->teacher->id => 'owner', $this->professional->id => 'observer']);
        $this->notTaught = $this->makeClass($this->school, '7.º B', [$this->teacher->id => 'owner']);

        $this->student = $this->enrolled($this->school, $this->taughtByProfessional, 'Aluno Fictício Ficha', number: 2);
        $this->inTenant($this->school, fn () => Enrollment::factory()->recycle($this->school)->create([
            'class_id' => $this->notTaught->id, 'student_id' => $this->student->id, 'status' => 'active',
        ]));

        $this->characterise($this->taughtByProfessional, 'POTENCIALIDADE-DA-TURMA-LECIONADA', 'INTERESSE-DA-TURMA-LECIONADA');
        $this->characterise($this->notTaught, 'POTENCIALIDADE-DE-OUTRA-TURMA', 'INTERESSE-DE-OUTRA-TURMA');

        $this->accompany($this->school, $this->student, $this->professional, $this->head);
        $this->accompany($this->school, $this->student, $this->colleague, $this->head);
    }

    private function characterise(SchoolClass $class, string $strengths, string $interests): void
    {
        $this->inTenant($this->school, function () use ($class, $strengths, $interests): void {
            $enrollment = Enrollment::query()->where('class_id', $class->id)->where('student_id', $this->student->id)->firstOrFail();
            EnrollmentCharacterisation::create([
                'enrollment_id' => $enrollment->id, 'strengths' => $strengths, 'interests' => $interests,
                'needs' => 'NECESSIDADES-NAO-ENTRAM-NA-FICHA', 'barriers' => 'BARREIRAS-NAO-ENTRAM-NA-FICHA',
                'updated_by' => $this->teacher->id, 'last_updated_at' => now(),
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function props(?User $viewer = null): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer ?? $this->professional, $this->school)
            ->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertOk())->toArray()['props'];
    }

    private function recordSession(User $author, TimetableActivity $activity, string $date, string $status, string $presence, ?string $observation = null): void
    {
        $this->inTenant($this->school, function () use ($author, $activity, $date, $status, $presence, $observation): void {
            $session = new TimetableActivitySession;
            $session->forceFill([
                'user_id' => $author->id, 'timetable_activity_id' => $activity->id, 'activity_kind' => 'student_support',
                'activity_title' => 'Apoio', 'occurs_on' => $date, 'starts_at' => '10:00', 'ends_at' => '10:45',
                'status' => $status, 'has_participants' => true, 'summary' => 'SUMARIO-DO-GRUPO-NAO-ENTRA',
            ])->save();
            (new TimetableActivitySessionParticipant)->forceFill([
                'timetable_activity_session_id' => $session->id, 'student_id' => $this->student->id, 'presence' => $presence,
                'observation' => $observation,
            ])->save();
        });
    }

    #[Test]
    public function the_profile_carries_the_grade_and_the_current_classes(): void
    {
        $props = $this->props();

        $this->assertSame('7.º ano', $props['profile']['grade_levels_label']);
        $this->assertSame([true, true], array_column($props['classes'], 'current'));
        $this->assertSame(['7.º', '7.º'], array_column($props['classes'], 'grade_level'));
    }

    #[Test]
    public function a_class_left_or_archived_is_not_a_current_class(): void
    {
        $this->inTenant($this->school, fn () => Enrollment::query()->where('class_id', $this->notTaught->id)->update(['status' => 'left', 'left_on' => '2026-10-01']));
        $this->inTenant($this->school, fn () => SchoolClass::query()->whereKey($this->taughtByProfessional->id)->update(['archived_at' => now()]));

        $props = $this->props();

        $this->assertSame([false, false], array_column($props['classes'], 'current'));
        $this->assertNull($props['profile']['grade_levels_label']);
    }

    #[Test]
    public function strengths_and_interests_come_only_from_the_classes_the_viewer_teaches(): void
    {
        $props = $this->props();
        $body = (string) json_encode($props, JSON_UNESCAPED_UNICODE);

        $this->assertTrue($props['profile']['characterisation']['teaches']);
        $this->assertSame([[
            'class_label' => '7.º B',
            'subject' => $this->taughtByProfessional->subject->name,
            'strengths' => 'POTENCIALIDADE-DA-TURMA-LECIONADA',
            'interests' => 'INTERESSE-DA-TURMA-LECIONADA',
            'updated_on' => '2026-10-15',
        ]], $props['profile']['characterisation']['rows']);

        // A caracterização da turma que não leciona, e as outras secções, nunca.
        foreach (['POTENCIALIDADE-DE-OUTRA-TURMA', 'INTERESSE-DE-OUTRA-TURMA', 'NECESSIDADES-NAO-ENTRAM-NA-FICHA', 'BARREIRAS-NAO-ENTRAM-NA-FICHA'] as $marker) {
            $this->assertStringNotContainsString($marker, $body, $marker);
        }
    }

    #[Test]
    public function who_only_accompanies_reads_no_characterisation_as_the_reading_table_says(): void
    {
        $props = $this->props($this->colleague);
        $body = (string) json_encode($props, JSON_UNESCAPED_UNICODE);

        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::CHARACTERISATION));
        $this->assertSame(['teaches' => false, 'rows' => []], $props['profile']['characterisation']);
        $this->assertStringNotContainsString('POTENCIALIDADE', $body);
        $this->assertStringNotContainsString('INTERESSE-DA', $body);
    }

    #[Test]
    public function without_the_classes_module_readable_no_characterisation_reaches_the_profile(): void
    {
        $this->inTenant($this->school, function (): void {
            OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
                ['organization_id' => $this->school->id, 'module_id' => Module::where('key', 'classes')->firstOrFail()->id],
                ['enabled' => false, 'reason' => 'Teste.'],
            );
        });
        app(Entitlements::class)->flush();

        $this->assertSame(['teaches' => false, 'rows' => []], $this->props()['profile']['characterisation']);
    }

    #[Test]
    public function the_diary_counts_the_students_slice_of_the_last_thirty_days_from_any_author(): void
    {
        $mine = $this->support($this->professional, $this->school);
        $theirs = $this->support($this->colleague, $this->school, ['day_of_week' => 3]);

        $this->recordSession($this->professional, $mine, '2026-10-13', 'done', 'present', 'OBSERVACAO-SOBRE-O-ALUNO');
        $this->recordSession($this->professional, $mine, '2026-10-06', 'partial', 'partial');
        $this->recordSession($this->colleague, $theirs, '2026-10-07', 'done', 'absent');
        $this->recordSession($this->colleague, $theirs, '2026-09-30', 'not_held', 'absent');
        // Fora da janela (mais de 30 dias) e no futuro: não contam.
        $this->recordSession($this->professional, $mine, '2026-09-15', 'done', 'present');
        $this->recordSession($this->professional, $mine, '2026-10-20', 'planned', 'present');

        $diary = $this->props()['profile']['diary'];

        $this->assertSame([
            'from' => '2026-09-16', 'to' => '2026-10-15', 'days' => 30, 'registered' => 4, 'done' => 2, 'partial' => 1, 'not_held' => 1,
            'present' => 1, 'partial_presence' => 1, 'absent' => 1, 'last_on' => '2026-10-13',
        ], $diary);
    }

    #[Test]
    public function the_profile_never_carries_the_session_summary(): void
    {
        $mine = $this->support($this->professional, $this->school);
        $this->recordSession($this->colleague, $mine, '2026-10-13', 'done', 'present');

        $this->assertStringNotContainsString('SUMARIO-DO-GRUPO-NAO-ENTRA', (string) json_encode($this->props($this->colleague)['profile']));
    }

    #[Test]
    public function the_profile_carries_the_schedule_summary_of_this_week(): void
    {
        $activity = $this->support($this->professional, $this->school, ['starts_at' => '10:00', 'ends_at' => '10:45']);
        $this->join($this->school, $activity, $this->student);
        $other = $this->support($this->colleague, $this->school, ['starts_at' => '10:30', 'ends_at' => '11:15']);
        $this->join($this->school, $other, $this->student);

        $schedule = $this->props()['profile']['schedule'];

        // As duas turmas são atuais: quem acompanha lê-lhes os tempos (CLASS_TIMETABLE), e nenhuma fica por mostrar.
        $this->assertSame(['week_starts_on' => '2026-10-12', 'lessons' => 0, 'supports' => 2, 'external' => 0, 'conflicts' => 1, 'hidden_classes' => 0], $schedule);
    }

    #[Test]
    public function the_student_page_costs_a_constant_number_of_queries_with_the_profile(): void
    {
        // As turmas existem nas duas medições: o mapa de adaptações à avaliação, que já existia,
        // custa uma consulta por turma do aluno (AssessmentAdaptations::forStudent). O que se
        // mede aqui é o que a ficha e o horário acrescentam — caracterizações, tempos, apoios,
        // sessões.
        $classes = [];

        foreach (range(1, 4) as $index) {
            $classes[$index] = $this->makeClass($this->school, "8.º {$index}", [$this->professional->id => 'owner']);
            $this->inTenant($this->school, fn () => Enrollment::factory()->recycle($this->school)->create([
                'class_id' => $classes[$index]->id, 'student_id' => $this->student->id, 'status' => 'active',
            ]));
        }

        $activity = $this->support($this->professional, $this->school);
        $this->join($this->school, $activity, $this->student);
        $this->recordSession($this->professional, $activity, '2026-10-13', 'done', 'present', 'Nota.');

        $this->props();
        $few = $this->countQueries();

        foreach ($classes as $index => $class) {
            $this->characterise($class, "POTENCIALIDADE {$index}", "INTERESSE {$index}");
            $this->inTenant($this->school, fn () => RecurringLessonSlot::create([
                'class_id' => $class->id, 'day_of_week' => $index, 'starts_at' => '09:00', 'ends_at' => '09:50',
            ]));
            $more = $this->support($index % 2 === 0 ? $this->professional : $this->colleague, $this->school, ['day_of_week' => $index, 'starts_at' => '09:30', 'ends_at' => '10:15']);
            $this->join($this->school, $more, $this->student);
            $this->recordSession($index % 2 === 0 ? $this->professional : $this->colleague, $more, '2026-10-0'.(5 + $index), 'done', 'absent');
        }

        $many = $this->countQueries();

        $this->assertSame($few, $many, "A ficha cresceu com as caracterizações, os tempos, os apoios e as sessões: {$few} → {$many} consultas.");
    }

    private function countQueries(): int
    {
        app(Entitlements::class)->flush();
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();

        return $queries;
    }

    #[Test]
    public function the_clock_is_fixed_before_the_data(): void
    {
        $this->assertSame('2026-10-15', Carbon::now()->toDateString());
    }
}

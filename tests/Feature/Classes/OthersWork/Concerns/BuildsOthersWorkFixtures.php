<?php

namespace Tests\Feature\Classes\OthersWork\Concerns;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\ClassSubstitution;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\LessonStatus;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * O andaime dos testes de «Enquanto esteve ausente» (E15-5): uma instituição com a turma
 * «8.º B», a titular Teresa, a coprofessora Carla, o observador Otávio e um membro sem relação
 * com a turma; o Sílvio substitui a titular desde 11/01/2027, pelo caminho real (a rota do
 * responsável).
 *
 * O RELÓGIO PÁRA ANTES DE QUALQUER DADO EXISTIR (11/01/2027, 10:00 em Lisboa). Os testes só
 * o fazem andar PARA A FRENTE, depois disso.
 *
 * SÓ DADOS FICTÍCIOS. Os textos que não podem sair levam marcas reconhecíveis.
 */
trait BuildsOthersWorkFixtures
{
    protected const START = '2027-01-11';

    protected Organization $organization;

    protected User $owner;

    protected User $titular;

    protected User $substitute;

    protected User $coTeacher;

    protected User $observer;

    protected User $outsider;

    protected SchoolClass $class;

    protected AcademicPeriod $period;

    /** @var list<Enrollment> */
    protected array $enrollments = [];

    protected function bootOthersWorkFixtures(): void
    {
        $this->travelTo(Carbon::parse(self::START.' 10:00:00', 'Europe/Lisbon'));

        $this->owner = User::factory()->withoutOrganization()->create(['name' => 'Rosa Responsável']);
        $this->organization = Organization::factory()->institutional()->create(['owner_id' => $this->owner->id]);
        $this->organization->members()->attach($this->owner, ['joined_at' => now()]);
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::now(),
        ]);

        $this->titular = User::factory()->create(['name' => 'Teresa Titular']);
        $this->substitute = User::factory()->create(['name' => 'Sílvio Substituto']);
        $this->coTeacher = User::factory()->create(['name' => 'Carla Coprofessora']);
        $this->observer = User::factory()->create(['name' => 'Otávio Observador']);
        $this->outsider = User::factory()->create(['name' => 'Manuel Membro']);

        foreach ([$this->titular, $this->substitute, $this->coTeacher, $this->observer, $this->outsider] as $member) {
            $this->organization->members()->attach($member, ['joined_at' => now()]);
        }

        [$this->class, $this->period, $this->enrollments] = $this->inTenant(function (): array {
            $year = AcademicYear::factory()->recycle($this->organization)->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30']);
            $period = AcademicPeriod::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id, 'label' => '2.º Período', 'starts_on' => '2027-01-04', 'ends_on' => '2027-03-26',
            ]);
            $class = SchoolClass::factory()->recycle($this->organization)->create(['label' => '8.º B', 'status' => 'active', 'academic_year_id' => $year->id]);
            $class->teachers()->attach($this->titular, ['role' => 'owner']);
            $class->teachers()->attach($this->coTeacher, ['role' => 'co_teacher']);
            $class->teachers()->attach($this->observer, ['role' => 'observer']);

            $enrollments = [];

            foreach ([1, 2] as $number) {
                $student = Student::factory()->recycle($this->organization)->create();
                $enrollments[] = Enrollment::factory()->recycle($this->organization)->create([
                    'class_id' => $class->id, 'student_id' => $student->id, 'class_number' => $number,
                ]);
            }

            return [$class, $period, $enrollments];
        });

        $this->as($this->owner)
            ->post("/classes/substitutions/{$this->class->ulid}", ['member' => $this->substitute->id])
            ->assertSessionHasNoErrors();
    }

    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    protected function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->organization->id]);
    }

    /** O relógio anda para a frente (nunca para trás): «2027-01-13 15:00». */
    protected function at(string $moment): void
    {
        $this->travelTo(Carbon::parse($moment, 'Europe/Lisbon'));
    }

    /** O responsável termina a substituição agora. */
    protected function endSubstitution(): void
    {
        $substitution = $this->inTenant(fn () => ClassSubstitution::query()->where('class_id', $this->class->id)->whereNull('ended_at')->firstOrFail());

        $this->as($this->owner)
            ->delete("/classes/substitutions/{$this->class->ulid}/{$substitution->ulid}")
            ->assertSessionHasNoErrors();
    }

    /**
     * Uma aula da turma, com o resultado e a assiduidade registados agora por `$by`.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function taughtLesson(User $by, string $startsAt, array $attributes = []): Lesson
    {
        return $this->inTenant(fn (): Lesson => Lesson::create(array_merge([
            'class_id' => $this->class->id,
            'starts_at' => $startsAt,
            'ends_at' => Carbon::parse($startsAt)->addMinutes(50)->toDateTimeString(),
            'lesson_number' => 40,
            'status' => LessonStatus::Taught,
            'outcome' => LessonOutcome::Taught,
            'outcome_recorded_at' => now(),
            'outcome_recorded_by' => $by->id,
            'attendance_recorded_at' => now(),
            'attendance_recorded_by' => $by->id,
            'created_by' => $this->titular->id,
        ], $attributes)));
    }

    protected function instrument(string $title = 'Ficha de trabalho 3'): Instrument
    {
        return $this->inTenant(fn (): Instrument => Instrument::factory()->recycle($this->organization)->create([
            'class_id' => $this->class->id,
            'academic_period_id' => $this->period->id,
            'title' => $title,
            'applied_on' => '2027-01-14',
        ]));
    }

    /**
     * Um acontecimento da auditoria, como o caminho real o grava (quem, sobre quê, agora).
     *
     * @param  array<string, mixed>  $properties
     */
    protected function audited(string $event, Model $subject, User $causer, array $properties = []): void
    {
        $this->inTenant(fn () => app(AuditLog::class)->record($event, $subject, causer: $causer, properties: $properties));
    }

    /**
     * @return TestResponse<Response>
     */
    protected function othersWorkPage(User $reader, string $query = ''): TestResponse
    {
        return $this->as($reader)->get("/classes/{$this->class->ulid}/trabalho-de-outros{$query}");
    }
}

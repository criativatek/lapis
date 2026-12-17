<?php

namespace Tests\Feature\Accompaniment;

use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * «Desde o início desta medida», numa medida ancorada no aluno (docs/domain-model.md §10.1):
 * quem acompanha sem lecionar lê as sessões ligadas e nenhuma classificação (D6); quem também
 * leciona a turma lê ainda os elementos dela.
 */
class SinceMeasureStartedTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private User $head;

    private User $special;

    private User $teacher;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Intervention $measure;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->head = $this->plainUser('Responsável Fictícia');
        $this->special = $this->plainUser('Docente de Apoio Fictícia');
        $this->teacher = $this->plainUser('Professor da Turma Fictício');
        $this->school = $this->institution($this->head, [$this->special, $this->teacher]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia', number: 3);
        $anchor = $this->accompany($this->school, $this->student, $this->special, $this->head);

        $this->measure = $this->inTenant($this->school, function () use ($anchor): Intervention {
            $measure = new Intervention;
            $measure->forceFill([
                'class_id' => null, 'student_id' => $this->student->id, 'accompaniment_id' => $anchor->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::ExtraTime, 'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime,
                'title' => 'Medida', 'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress, 'started_on' => '2026-09-25', 'created_by' => $this->special->id,
            ])->save();

            $this->element('Ficha antes da medida', '2026-09-24');
            $this->element('Ficha com a medida', '2026-10-08');
            $this->element('Ficha por aplicar', '2026-10-20');

            $this->linkedSession('2026-09-24', $measure);
            $this->linkedSession('2026-10-06', $measure);
            $this->linkedSession('2026-10-07', null);

            return $measure;
        });
    }

    private function element(string $title, string $on): void
    {
        $period = $this->class->academicYear->periods()->first();
        Instrument::factory()->recycle($this->school)->create([
            'class_id' => $this->class->id, 'title' => $title, 'applied_on' => $on, 'status' => InstrumentStatus::InCorrection->value,
            ...($period === null ? [] : ['academic_period_id' => $period->id]),
        ]);
    }

    private function linkedSession(string $on, ?Intervention $measure): void
    {
        $session = new TimetableActivitySession;
        $session->forceFill([
            'user_id' => $this->special->id, 'activity_kind' => 'student_support', 'activity_title' => 'Apoio individual',
            'occurs_on' => $on, 'starts_at' => '08:00', 'ends_at' => '08:45', 'status' => 'done', 'has_participants' => true, 'summary' => 'SUMARIO-PRIVADO',
        ])->save();
        (new TimetableActivitySessionParticipant)->forceFill([
            'timetable_activity_session_id' => $session->id, 'student_id' => $this->student->id, 'presence' => 'present', 'observation' => 'OBSERVACAO-PRIVADA',
        ])->save();

        if ($measure !== null) {
            $session->interventions()->attach($measure->id);
        }
    }

    #[Test]
    public function who_accompanies_without_teaching_reads_the_linked_sessions_and_no_result(): void
    {
        $response = $this->actAs($this->special, $this->school)->getJson(route('accompaniment.measures.since-start', $this->measure->ulid, false))->assertOk();

        $this->assertFalse($response->json('reads_results'));
        $this->assertSame([], $response->json('elements'));
        $this->assertSame(0, $response->json('total_elements'));
        $this->assertSame(['2026-10-06'], array_column($response->json('sessions'), 'occurs_on'));

        foreach (['Ficha com a medida', 'SUMARIO-PRIVADO', 'OBSERVACAO-PRIVADA'] as $marker) {
            $this->assertStringNotContainsString($marker, (string) $response->getContent());
        }
    }

    #[Test]
    public function who_also_teaches_the_class_reads_the_elements_it_covered(): void
    {
        $this->inTenant($this->school, fn () => $this->class->teachers()->attach($this->special, ['role' => 'co_teacher']));

        $this->actAs($this->special, $this->school)->getJson(route('accompaniment.measures.since-start', $this->measure->ulid, false))->assertOk()
            ->assertJsonPath('reads_results', true)
            ->assertJsonPath('elements.0.title', 'Ficha com a medida')
            ->assertJsonCount(1, 'elements');
    }

    #[Test]
    public function nobody_else_opens_it_and_the_routes_of_the_class_do_not_reach_it(): void
    {
        foreach ([$this->teacher, $this->head] as $user) {
            $this->actAs($user, $this->school)->getJson(route('accompaniment.measures.since-start', $this->measure->ulid, false))->assertNotFound();
        }

        $this->actAs($this->teacher, $this->school)->getJson(route('interventions.since-start', $this->measure->ulid, false))->assertNotFound();

        $ofClass = $this->adaptationFor($this->school, $this->class, $this->student, $this->teacher);
        $this->actAs($this->special, $this->school)->getJson(route('accompaniment.measures.since-start', $ofClass->ulid, false))->assertNotFound();
    }

    #[Test]
    public function beside_a_review_who_does_not_teach_reads_only_the_sessions(): void
    {
        $response = $this->actAs($this->special, $this->school)->getJson(route('accompaniment.measures.review-context', $this->measure->ulid, false))->assertOk();

        $response->assertJsonPath('comparison', null)->assertJsonPath('exceptions', []);
        $this->assertSame(['2026-10-06'], array_column($response->json('sessions'), 'occurs_on'));

        foreach (['SUMARIO-PRIVADO', 'OBSERVACAO-PRIVADA'] as $marker) {
            $this->assertStringNotContainsString($marker, (string) $response->getContent());
        }

        foreach ([$this->teacher, $this->head] as $user) {
            $this->actAs($user, $this->school)->getJson(route('accompaniment.measures.review-context', $this->measure->ulid, false))->assertNotFound();
        }

        $this->actAs($this->teacher, $this->school)->getJson(route('interventions.review-context', $this->measure->ulid, false))->assertNotFound();
    }
}

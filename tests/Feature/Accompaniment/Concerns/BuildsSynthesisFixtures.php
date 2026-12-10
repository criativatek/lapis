<?php

namespace Tests\Feature\Accompaniment\Concerns;

use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\Student;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Sínteses de avaliação (E13, contributo 1, decisão 1) sobre os andaimes do
 * acompanhamento, dos apoios e dos objetivos. SÓ DADOS FICTÍCIOS; o relógio fixa-se com
 * `freezeToday()` ANTES de criar dados.
 */
trait BuildsSynthesisFixtures
{
    use BuildsGoalFixtures;
    use BuildsSupportFixtures;

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function prepareSynthesis(User $author, Organization $organization, Student $student, array $payload = ['preset' => 'custom', 'starts_on' => '2026-09-14', 'ends_on' => '2026-10-15']): TestResponse
    {
        return $this->actAs($author, $organization)->post("/acompanhamento/alunos/{$student->ulid}/sinteses", $payload);
    }

    protected function latestSynthesis(Organization $organization): Report
    {
        return $this->inTenant($organization, fn (): Report => Report::query()
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->latest('id')
            ->firstOrFail());
    }

    /**
     * A síntese preparada pelo autor, com as secções carregadas.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function synthesisBy(User $author, Organization $organization, Student $student, array $payload = ['preset' => 'custom', 'starts_on' => '2026-09-14', 'ends_on' => '2026-10-15']): Report
    {
        $this->prepareSynthesis($author, $organization, $student, $payload)->assertSessionHasNoErrors()->assertRedirect();

        return $this->inTenant($organization, fn (): Report => $this->latestSynthesis($organization)->load('sections'));
    }

    protected function sectionBody(Report $report, string $key): ?string
    {
        return $report->sections->firstWhere('key', $key)?->body;
    }

    /**
     * Uma medida ancorada no aluno, no acompanhamento dado (incremento F).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function anchoredMeasure(Organization $organization, Accompaniment $anchor, array $attributes = []): Intervention
    {
        return $this->inTenant($organization, function () use ($anchor, $attributes): Intervention {
            $intervention = new Intervention;
            $intervention->forceFill($attributes + [
                'class_id' => null,
                'student_id' => $anchor->student_id,
                'accompaniment_id' => $anchor->id,
                'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::Other,
                'title' => 'Medida',
                'motive_label' => 'MOTIVO-DA-MEDIDA-ANCORADA',
                'description' => 'DESCRICAO-DA-MEDIDA-ANCORADA',
                'objective' => 'OBJETIVO-DA-MEDIDA-ANCORADA',
                'strategy_label' => 'ESTRATEGIA-ANCORADA',
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20',
                'available_for_reports' => false,
                'include_in_report' => false,
                'created_by' => $anchor->user_id,
            ])->save();

            return $intervention;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function measureReview(Organization $organization, Intervention $measure, User $author, array $attributes = []): InterventionReview
    {
        return $this->inTenant($organization, function () use ($measure, $author, $attributes): InterventionReview {
            $review = new InterventionReview;
            $review->forceFill($attributes + [
                'intervention_id' => $measure->id,
                'reviewed_on' => '2026-10-10',
                'implementation' => 'as_planned',
                'effectiveness' => null,
                'adequacy' => 'adequate',
                'decision' => 'maintain',
                'notes' => 'FUNDAMENTO-DA-MEDIDA',
                'reviewed_by' => $author->id,
            ])->save();

            return $review;
        });
    }

    /**
     * Uma sessão escrita diretamente (sem passar pelo pedido do diário), para os casos que
     * o pedido não deixa compor de uma vez.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $line  a linha do aluno (null: sem linha)
     */
    protected function sessionRow(Organization $organization, User $author, ?int $activityId, Student $student, string $date, array $attributes = [], ?array $line = ['presence' => 'present']): TimetableActivitySession
    {
        return $this->inTenant($organization, function () use ($author, $activityId, $student, $date, $attributes, $line): TimetableActivitySession {
            $session = new TimetableActivitySession;
            $session->forceFill($attributes + [
                'user_id' => $author->id,
                'timetable_activity_id' => $activityId,
                'activity_kind' => 'student_support',
                'activity_title' => 'Apoio Tutorial',
                'occurs_on' => $date,
                'starts_at' => '10:00',
                'ends_at' => '10:45',
                'status' => 'done',
                'has_participants' => $line !== null,
            ])->save();

            if ($line !== null) {
                (new TimetableActivitySessionParticipant)->forceFill($line + [
                    'timetable_activity_session_id' => $session->id,
                    'student_id' => $student->id,
                    'share_with_class_teachers' => false,
                ])->save();
            }

            return $session;
        });
    }
}

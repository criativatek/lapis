<?php

namespace Tests\Feature\Evidence;

use App\Models\DisciplinarySeverity;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\HomeworkStatus;
use App\Services\Assessment\Progress\BuildStudentInsights;
use App\Services\Assessment\Progress\BuildStudentProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * CARACTERIZAÇÃO DO 360º (condição 3 da coordenação). Escrito ANTES de trocar, no
 * BuildStudentInsights, a comparação pelo texto do rótulo pela comparação pelo VALOR: prova que a
 * leitura dos registos históricos (`severity_scheme` nulo) fica exatamente igual, e que um G2 do
 * esquema novo ('2026-12') conta no mesmo grupo que um G2 histórico. Só se troca a comparação;
 * nenhuma regra do 360º muda.
 */
class WarningSeveritySchemeInsightsTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
    }

    private function incident(Enrollment $enrollment, DisciplinarySeverity $severity, string $date, ?string $scheme): void
    {
        $this->inTenant($this->organization, function () use ($enrollment, $severity, $date, $scheme): void {
            $record = EvidenceRecord::create([
                'class_id' => $this->schoolClass->id,
                'enrollment_id' => $enrollment->id,
                'occurred_at' => $date,
                'kind' => EvidenceKind::Incident->value,
                'disciplinary_severity' => $severity->value,
                'description' => 'Ocorrência.',
                'created_by' => $this->teacher->id,
            ]);

            // Escrito diretamente, como um registo anterior a esta versão ou criado por ela.
            $record->forceFill(['severity_scheme' => $scheme])->saveQuietly();
        });
    }

    /**
     * @return array{attitude: array<string, string>, engagement: array<string, string>}
     */
    private function readings(Enrollment $enrollment): array
    {
        return $this->inTenant($this->organization, function () use ($enrollment): array {
            $progress = app(BuildStudentProgress::class);
            $rows = (new \ReflectionMethod($progress, 'records'))->invoke($progress, $this->schoolClass, $enrollment);
            $payload = ['records' => $rows];

            $insights = new BuildStudentInsights;

            return [
                'attitude' => (new \ReflectionMethod($insights, 'attitude'))->invoke($insights, $payload, null),
                'engagement' => (new \ReflectionMethod($insights, 'academicEngagement'))->invoke($insights, $payload),
            ];
        });
    }

    private function homeworkWorld(Enrollment $enrollment): void
    {
        $this->record($enrollment, EvidenceKind::Homework, '2026-09-20', HomeworkStatus::Done);
        $this->record($enrollment, EvidenceKind::Homework, '2026-09-21', HomeworkStatus::Done);
        $this->record($enrollment, EvidenceKind::Homework, '2026-09-22', HomeworkStatus::PartiallyDone);
        $this->record($enrollment, EvidenceKind::Homework, '2026-09-23', HomeworkStatus::NotDone);
        $this->record($enrollment, EvidenceKind::Homework, '2026-09-24', HomeworkStatus::NotDone);
        $this->record($enrollment, EvidenceKind::Homework, '2026-09-25', HomeworkStatus::NotDone);
        $this->record($enrollment, EvidenceKind::Homework, '2026-09-26', HomeworkStatus::NotApplicable);
    }

    private function aStudentWithEverything(?string $scheme): Enrollment
    {
        $ana = $this->enroll('Ana Costa');

        foreach ([DisciplinarySeverity::Grade2, DisciplinarySeverity::Grade2, DisciplinarySeverity::Grade3, DisciplinarySeverity::Grade4, DisciplinarySeverity::Grade5] as $index => $severity) {
            $this->incident($ana, $severity, '2026-10-0'.($index + 1), $scheme);
        }

        $this->record($ana, EvidenceKind::PositiveBehaviour, '2026-10-08');
        $this->homeworkWorld($ana);

        return $ana;
    }

    // ---------------------------------------------- caracterização (esquema nulo)

    #[Test]
    public function historical_records_read_exactly_as_before_the_value_comparison(): void
    {
        $ana = $this->aStudentWithEverything(null);

        $this->assertSame([
            'attitude' => [
                'key' => 'atitudes_comportamento',
                'label' => 'Atitudes e comportamento',
                'state' => 'a_acompanhar',
                'state_label' => 'A acompanhar',
                'detail' => '5 ocorrências disciplinares registadas no período: 3 ligeiras, 1 moderada e 1 grave.',
            ],
            'engagement' => [
                'key' => 'empenho_academico',
                'label' => 'Empenho académico',
                'state' => 'sem_tendencia',
                'state_label' => 'Sem tendência dominante',
                'detail' => 'Existem 6 registos de trabalho de casa: 2 realizados, 1 parcialmente realizado e 3 não realizados. Não se observa ainda uma tendência dominante.',
            ],
        ], $this->readings($ana));
    }

    #[Test]
    public function a_single_historical_warning_keeps_its_historical_reading(): void
    {
        $bruno = $this->enroll('Bruno Dias');
        $this->incident($bruno, DisciplinarySeverity::Grade2, '2026-10-01', null);

        $this->assertSame([
            'key' => 'atitudes_comportamento',
            'label' => 'Atitudes e comportamento',
            'state' => 'registo_isolado',
            'state_label' => 'Registo isolado',
            'detail' => '1 ocorrência disciplinar registada no período: Advertência / Falta de material.',
        ], $this->readings($bruno)['attitude']);
    }

    #[Test]
    public function a_single_grave_occurrence_and_a_consistent_homework_read_as_before(): void
    {
        $carla = $this->enroll('Carla Reis');
        $this->incident($carla, DisciplinarySeverity::Grade5, '2026-10-01', null);
        $this->record($carla, EvidenceKind::Homework, '2026-09-20', HomeworkStatus::Done);
        $this->record($carla, EvidenceKind::Homework, '2026-09-21', HomeworkStatus::Done);
        $this->record($carla, EvidenceKind::Homework, '2026-09-22', HomeworkStatus::Done);
        $this->record($carla, EvidenceKind::Homework, '2026-09-23', HomeworkStatus::NotApplicable);

        $this->assertSame([
            'attitude' => [
                'key' => 'atitudes_comportamento',
                'label' => 'Atitudes e comportamento',
                'state' => 'a_acompanhar',
                'state_label' => 'A acompanhar',
                'detail' => '1 ocorrência disciplinar registada no período: Infração grave.',
            ],
            'engagement' => [
                'key' => 'empenho_academico',
                'label' => 'Empenho académico',
                'state' => 'consistente',
                'state_label' => 'Consistente',
                'detail' => 'Existem 3 registos de trabalho de casa: 3 realizados. Predominam os registos de trabalho de casa realizado.',
            ],
        ], $this->readings($carla));
    }

    // ------------------------------------------------- esquema nulo vs '2026-12'

    #[Test]
    public function the_new_scheme_groups_by_value_exactly_like_the_historical_one(): void
    {
        $historical = $this->readings($this->aStudentWithEverything(null));
        $this->schoolClass = $this->secondClass('8.º C');
        $new = $this->readings($this->aStudentWithEverything('2026-12'));

        $this->assertSame($historical, $new);
    }

    #[Test]
    public function a_single_new_warning_has_the_same_state_and_only_its_display_label_changes(): void
    {
        $bruno = $this->enroll('Bruno Dias');
        $this->incident($bruno, DisciplinarySeverity::Grade2, '2026-10-01', '2026-12');

        $attitude = $this->readings($bruno)['attitude'];

        $this->assertSame('registo_isolado', $attitude['state']);
        $this->assertSame('1 ocorrência disciplinar registada no período: Advertência.', $attitude['detail']);
    }

    #[Test]
    public function the_two_g2_readings_are_two_labels_of_one_value(): void
    {
        $this->assertSame('Advertência / Falta de material (G2)', DisciplinarySeverity::Grade2->labelFor(null));
        $this->assertSame('Advertência (G2)', DisciplinarySeverity::Grade2->labelFor('2026-12'));

        foreach ([DisciplinarySeverity::Grade3, DisciplinarySeverity::Grade4, DisciplinarySeverity::Grade5, DisciplinarySeverity::Grade6] as $severity) {
            $this->assertSame($severity->labelFor(null), $severity->labelFor('2026-12'));
        }
    }
}

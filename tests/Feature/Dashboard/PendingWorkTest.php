<?php

namespace Tests\Feature\Dashboard;

use App\Models\ClassificationStatus;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\RecordFollowupCase;
use App\Services\Dashboard\PendingWork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Dashboard\Concerns\BuildsDashboardFixtures;
use Tests\TestCase;

class PendingWorkTest extends TestCase
{
    use BuildsDashboardFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDashboardFixtures();
    }

    #[Test]
    public function missing_summaries_follow_the_product_rule_and_older_ones_are_counted_not_hidden(): void
    {
        $recent = $this->lessonFor($this->schoolClass, '2026-10-23 10:00:00');          // sexta passada, sem sumário → lista
        $this->lessonFor($this->schoolClass, '2026-10-05 10:00:00');                    // há 21 dias, sem sumário → contagem
        $this->lessonFor($this->schoolClass, '2026-10-26 08:30:00', 90, [                // professor ausente → dispensa sumário
            'outcome' => 'teacher_absent', 'outcome_reason' => 'other', 'outcome_recorded_at' => '2026-10-26 09:00:00', 'outcome_recorded_by' => $this->teacher->id,
        ]);
        $this->lessonFor($this->schoolClass, '2026-10-26 17:00:00');                    // ainda não começou
        $this->summarise($this->lessonFor($this->schoolClass, '2026-10-22 10:00:00'));  // com sumário
        $this->lessonFor($this->schoolClass, '2026-10-26 15:00:00', 50, ['status' => 'taught']); // lecionada, sem sumário → lista
        $archived = $this->anotherClass('8.º D');
        $this->lessonFor($archived, '2026-10-23 11:00:00');
        $this->inTenant($this->organization, fn () => $archived->update(['archived_at' => now()]));

        $pending = $this->within(fn () => app(PendingWork::class)->for($this->context()));
        $summaries = $pending['summaries'];

        $this->assertTrue($summaries['available']);
        $this->assertSame(['2026-10-23 10:00', '2026-10-26 15:00'], array_map(fn (array $item): string => $item['date'].' '.$item['start_time'], $summaries['recent']));
        $this->assertSame($recent->ulid, $summaries['recent'][0]['ulid']);
        $this->assertSame(1, $summaries['older_count']);
        $this->assertStringContainsString('summary=sem', (string) $summaries['older_href']);
        $this->assertStringContainsString('week=2026-10-05', (string) $summaries['older_href']);
        $this->assertSame(3, $pending['counts']['summaries_missing']);
        $this->assertSame(3, $pending['per_class'][$this->schoolClass->id]['summaries_missing']);
        $this->assertArrayNotHasKey($archived->id, $pending['per_class'], 'a turma arquivada saiu do painel');
        $this->assertSame([$this->schoolClass->id => '2026-10-05'], $pending['summaries_oldest_week'], 'a semana da aula mais antiga sem sumário, por turma');
    }

    #[Test]
    public function the_register_action_opens_the_week_of_the_oldest_missing_summary_filtered_by_class(): void
    {
        $this->lessonFor($this->schoolClass, '2026-10-23 10:00:00'); // recente, sem sumário
        $this->lessonFor($this->schoolClass, '2026-10-07 10:00:00'); // mais antiga, sem sumário
        $other = $this->anotherClass('8.º E');
        $this->lessonFor($other, '2026-10-22 09:00:00');             // só recente
        $done = $this->anotherClass('8.º F');
        $this->summarise($this->lessonFor($done, '2026-10-22 09:00:00')); // tudo com sumário

        $dashboard = $this->compose();
        $hrefs = collect($dashboard['classes'])->mapWithKeys(fn (array $card): array => [$card['label'] => $card['hrefs']['summaries']]);

        foreach (['week=2026-10-05', 'view=semana', 'summary=sem', 'classes='.$this->schoolClass->ulid] as $part) {
            $this->assertStringContainsString($part, (string) $hrefs[$this->schoolClass->label]);
        }
        $this->assertStringContainsString('week=2026-10-19', (string) $hrefs['8.º E']);
        $this->assertStringContainsString('classes='.$other->ulid, (string) $hrefs['8.º E']);
        $this->assertStringContainsString('view=turma', (string) $hrefs['8.º F'], 'sem nada em falta fica a vista por turma');
        $this->assertArrayNotHasKey('summaries_oldest_week', $dashboard['pending'], 'o auxiliar não vai para a página');
    }

    #[Test]
    public function only_instruments_in_correction_with_students_left_are_pending_work(): void
    {
        $this->enroll('Ana Costa');
        $this->enroll('Rui Pires');
        $inCorrection = $this->instrumentFor($this->schoolClass, 'Ficha de leitura', '2026-10-20', InstrumentStatus::InCorrection);
        $this->instrumentFor($this->schoolClass, 'Teste aplicado sem correção', '2026-10-22', InstrumentStatus::Prepared);
        $this->instrumentFor($this->schoolClass, 'Teste marcado', '2026-11-05', InstrumentStatus::Prepared);
        $this->instrumentFor($this->schoolClass, 'Teste concluído', '2026-10-01', InstrumentStatus::Completed);

        $pending = $this->within(fn () => app(PendingWork::class)->for($this->context()));

        $this->assertSame([$inCorrection->ulid], array_column($pending['corrections']['items'], 'ulid'));
        $this->assertSame(2, $pending['corrections']['items'][0]['pending_students']);
        $this->assertSame(1, $pending['corrections']['applied_without_correction'], 'aplicado sem correção é informação, não alerta');
        $this->assertSame(1, $pending['counts']['corrections']);
    }

    #[Test]
    public function proposed_and_confirmed_classifications_are_counted_per_class_and_superseded_ones_are_not(): void
    {
        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Pires');
        $this->classificationFor($ana, ClassificationStatus::Proposed);
        $this->classificationFor($rui, ClassificationStatus::Proposed, ['scope' => 'accumulated']);
        $this->classificationFor($rui, ClassificationStatus::Confirmed, ['confirmed_by' => $this->teacher->id, 'confirmed_at' => '2026-10-20 10:00:00']);
        // A superseded row always points at its successor (the table enforces it), so the
        // fixture gives it one: a published accumulated classification, which this panel
        // does not count as pending.
        $successor = $this->classificationFor($ana, ClassificationStatus::Published, ['scope' => 'accumulated']);
        $this->classificationFor($ana, ClassificationStatus::Superseded, ['scope' => 'accumulated', 'superseded_by_id' => $successor->id]);

        $pending = $this->within(fn () => app(PendingWork::class)->for($this->context()));

        $this->assertSame([['7.º A', 2, 1]], array_map(fn (array $item): array => [$item['class']['label'], $item['proposed'], $item['confirmed']], $pending['classifications']));
        $this->assertSame(2, $pending['per_class'][$this->schoolClass->id]['classifications_proposed']);
    }

    #[Test]
    public function overdue_reviews_and_record_alerts_are_pending_and_future_or_closed_ones_are_not(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->inTenant($this->organization, function () use ($ana): void {
            $base = [
                'class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'academic_period_id' => $this->firstPeriod->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => 'other', 'purpose' => 'recovery', 'description' => 'Apoio à leitura.', 'started_on' => '2026-10-01',
            ];
            $overdue = Intervention::create($base + ['title' => 'Leitura orientada', 'status' => InterventionStatus::InProgress, 'review_on' => '2026-10-23']);
            $overdue->participants()->attach($ana->id);
            Intervention::create($base + ['title' => 'Ainda não', 'status' => InterventionStatus::InProgress, 'review_on' => '2026-10-27']);
            Intervention::create($base + ['title' => 'Concluída', 'status' => InterventionStatus::Concluded, 'review_on' => '2026-10-20', 'concluded_on' => '2026-10-21']);

            foreach (['2026-10-01', '2026-10-02', '2026-10-05'] as $date) {
                EvidenceRecord::create(['class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'occurred_at' => $date, 'kind' => EvidenceKind::Lateness, 'description' => 'Atraso.', 'created_by' => $this->teacher->id]);
            }
            RecordFollowupCase::create([
                'class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'academic_period_id' => $this->firstPeriod->id,
                'category' => 'lateness', 'alerted_at' => '2026-10-05 10:00:00', 'alerted_count' => 3,
            ]);
        });

        $pending = $this->within(fn () => app(PendingWork::class)->for($this->context()));

        $this->assertSame(['Leitura orientada'], array_column($pending['reviews'], 'title'));
        $this->assertSame('Ana Costa', $pending['reviews'][0]['target_label']);
        $this->assertSame('student', $pending['reviews'][0]['target_type']);
        $this->assertSame('2026-10-23', $pending['reviews'][0]['review_on']);
        $this->assertSame(1, $pending['record_alerts']['count']);
        $this->assertSame(1, $pending['per_class'][$this->schoolClass->id]['alerts']);
        $this->assertSame(1, $pending['per_class'][$this->schoolClass->id]['reviews']);
    }

    #[Test]
    public function a_measure_past_its_end_of_validity_is_pending_once_and_is_not_closed(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->inTenant($this->organization, function () use ($ana): void {
            $base = [
                'class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'academic_period_id' => $this->firstPeriod->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => 'other', 'purpose' => 'recovery', 'description' => 'Apoio.', 'started_on' => '2026-09-01',
                'status' => InterventionStatus::InProgress,
            ];
            // Vigência terminada e data de revisão também vencida: UMA só entrada.
            $both = Intervention::create($base + ['title' => 'Vencida nas duas', 'expected_end_on' => '2026-10-15', 'review_on' => '2026-10-20']);
            $both->participants()->attach($ana->id);
            $ended = Intervention::create($base + ['title' => 'Só vigência', 'expected_end_on' => '2026-10-10']);
            $ended->participants()->attach($ana->id);
            // Revista depois do fim: a indicação já foi respondida.
            $answered = Intervention::create($base + ['title' => 'Já revista', 'expected_end_on' => '2026-10-10']);
            $answered->participants()->attach($ana->id);
            $answered->reviews()->create(['reviewed_on' => '2026-10-12', 'notes' => 'Revista.']);
            // Ainda dentro da vigência, e vigência terminada mas fechada.
            Intervention::create($base + ['title' => 'Dentro da vigência', 'expected_end_on' => '2026-11-30']);
            Intervention::create(array_merge($base, ['title' => 'Concluída', 'expected_end_on' => '2026-10-10', 'status' => InterventionStatus::Concluded, 'concluded_on' => '2026-10-11']));
        });

        $pending = $this->within(fn () => app(PendingWork::class)->for($this->context()));

        $titles = array_column($pending['reviews'], 'title');
        sort($titles);
        $this->assertSame(['Só vigência', 'Vencida nas duas'], $titles);
        $this->assertSame(2, $pending['per_class'][$this->schoolClass->id]['reviews']);

        $byTitle = array_column($pending['reviews'], null, 'title');
        $this->assertTrue($byTitle['Só vigência']['validity_ended']);
        $this->assertSame('2026-10-10', $byTitle['Só vigência']['expected_end_on']);

        // A medida não fechou sozinha.
        $this->inTenant($this->organization, function (): void {
            $this->assertSame(
                InterventionStatus::InProgress,
                Intervention::query()->get()->firstWhere('title', 'Só vigência')->status,
            );
        });
    }

    #[Test]
    public function a_base_account_keeps_everything_but_the_summaries(): void
    {
        $this->lessonFor($this->schoolClass, '2026-10-23 10:00:00');
        $this->enroll('Ana Costa');
        $this->instrumentFor($this->schoolClass, 'Ficha', '2026-10-20', InstrumentStatus::InCorrection);
        $this->downgradeToBase();

        $pending = $this->within(fn () => app(PendingWork::class)->for($this->context()));

        $this->assertFalse($pending['summaries']['available']);
        $this->assertSame(0, $pending['counts']['summaries_missing']);
        $this->assertSame(1, $pending['counts']['corrections']);
    }
}

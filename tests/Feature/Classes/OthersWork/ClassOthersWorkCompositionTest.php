<?php

namespace Tests\Feature\Classes\OthersWork;

use App\Actions\Lessons\MarkLessonAsTaught;
use App\Actions\Lessons\SaveLessonSummary;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentProfileVersion;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\InstrumentItem;
use App\Models\InterimAssessment;
use App\Models\Intervention;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\RectificationReason;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Classes\ClassOthersWork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Classes\OthersWork\Concerns\BuildsOthersWorkFixtures;
use Tests\TestCase;

/**
 * «Enquanto esteve ausente» (E15-5): o que a vista junta, de onde, e com que autoria.
 *
 * O cenário: o Sílvio substitui a Teresa a partir de 11/01/2027 e regista trabalho a 13/01;
 * a substituição termina a 20/01; a Teresa volta e lê. Cada bloco tem o seu teste; o último
 * conta as consultas.
 */
class ClassOthersWorkCompositionTest extends TestCase
{
    use BuildsOthersWorkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootOthersWorkFixtures();
    }

    /**
     * @return array<string, mixed>
     */
    private function work(?User $reader = null, string $query = ''): array
    {
        $this->at('2027-01-25 09:00');

        return $this->othersWorkPage($reader ?? $this->titular, $query)->assertOk()->viewData('page')['props']['work'];
    }

    /**
     * @param  array<string, mixed>  $work
     * @param  list<array{label: string, author_id: int}>  $acts
     * @return list<string>
     */
    private function actLines(array $work, array $acts): array
    {
        return array_map(fn (array $act): string => $act['label'].': '.$work['authors'][(string) $act['author_id']], $acts);
    }

    #[Test]
    public function by_default_the_interval_is_the_last_temporary_substitution_from_its_start_to_its_effective_end(): void
    {
        $this->at('2027-01-20 12:00');
        $this->endSubstitution();

        $this->at('2027-01-25 09:00');
        $props = $this->othersWorkPage($this->titular)->assertOk()->viewData('page')['props'];

        $this->assertSame(['from' => '2027-01-11', 'to' => '2027-01-20'], $props['work']['interval']);
        $this->assertSame('2027-01-11', $props['selected']['from']);
        $this->assertSame('2027-01-20', $props['selected']['to']);
        $this->assertCount(1, $props['substitutions']);
        $this->assertSame('Sílvio Substituto', $props['substitutions'][0]['name']);
        $this->assertFalse($props['substitutions'][0]['current']);
        $this->assertTrue($props['isTitular']);
    }

    #[Test]
    public function while_the_substitution_runs_the_interval_ends_today(): void
    {
        $work = $this->work();

        $this->assertSame(['from' => '2027-01-11', 'to' => '2027-01-25'], $work['interval']);
    }

    #[Test]
    public function a_free_interval_is_honoured_and_never_goes_past_today(): void
    {
        $this->at('2027-01-25 09:00');
        $props = $this->othersWorkPage($this->titular, '?de=2027-01-01&ate=2027-03-01')->assertOk()->viewData('page')['props'];

        $this->assertNull($props['selected']['substitution']);
        $this->assertSame(['from' => '2027-01-01', 'to' => '2027-01-25'], $props['work']['interval']);
    }

    #[Test]
    public function lessons_show_date_number_state_and_who_wrote_the_summary_recorded_the_state_and_the_attendance(): void
    {
        $this->at('2027-01-13 15:00');
        $lesson = $this->taughtLesson($this->substitute, '2027-01-13 09:00:00', ['lesson_number' => 41]);
        $this->audited('lesson.summary_saved', $lesson, $this->substitute);
        $this->audited('lesson.summary_saved', $lesson, $this->coTeacher);

        $work = $this->work();

        $this->assertCount(1, $work['lessons']);
        $row = $work['lessons'][0];
        $this->assertSame($lesson->ulid, $row['ulid']);
        $this->assertSame('2027-01-13', $row['date']);
        $this->assertSame('41', $row['number']);
        $this->assertSame('Lecionada', $row['state']);
        $this->assertSame([
            'Sumário: Sílvio Substituto',
            'Sumário: Carla Coprofessora',
            'Estado da aula: Sílvio Substituto',
            'Assiduidade: Sílvio Substituto',
        ], $this->actLines($work, $row['acts']));
    }

    #[Test]
    public function the_summary_author_is_found_through_the_real_actions_first_save_then_teach_then_review(): void
    {
        // A primeira gravação audita `lesson.prepared`, não `lesson.summary_saved` — o QA no
        // browser apanhou que só a segunda gravação contava.
        $this->at('2027-01-13 15:00');
        $lesson = $this->inTenant(fn (): Lesson => Lesson::create([
            'class_id' => $this->class->id, 'starts_at' => '2027-01-13 09:00:00', 'ends_at' => '2027-01-13 09:50:00',
            'status' => LessonStatus::Preparation, 'created_by' => $this->titular->id,
        ]));

        $this->inTenant(function () use ($lesson): void {
            app(SaveLessonSummary::class)->execute($lesson, ['content' => 'Equações do 1.º grau.'], $this->substitute);
            app(MarkLessonAsTaught::class)->execute($lesson->fresh(), $this->substitute);
        });

        $work = $this->work();

        $this->assertSame([$lesson->ulid], array_column($work['lessons'], 'ulid'));
        $this->assertContains('Sumário: Sílvio Substituto', $this->actLines($work, $work['lessons'][0]['acts']));
        $this->assertContains('Estado da aula: Sílvio Substituto', $this->actLines($work, $work['lessons'][0]['acts']));
        $this->assertStringNotContainsString('Equações do 1.º grau.', (string) json_encode($work, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function what_the_reader_did_and_what_happened_outside_the_interval_is_left_out(): void
    {
        // Antes da substituição (o relógio só anda para a frente: a aula é registada hoje,
        // mas a pergunta é feita sobre um intervalo que começa depois).
        $this->at('2027-01-11 11:00');
        $before = $this->taughtLesson($this->coTeacher, '2027-01-11 09:00:00');

        $this->at('2027-01-13 15:00');
        $own = $this->taughtLesson($this->titular, '2027-01-13 09:00:00');
        $this->audited('lesson.summary_saved', $own, $this->titular);
        $byOther = $this->taughtLesson($this->substitute, '2027-01-13 11:00:00');

        $this->at('2027-01-25 09:00');
        $work = $this->othersWorkPage($this->titular, '?de=2027-01-12&ate=2027-01-25')->assertOk()->viewData('page')['props']['work'];

        $this->assertSame([$byOther->ulid], array_column($work['lessons'], 'ulid'));
        $this->assertNotContains($before->ulid, array_column($work['lessons'], 'ulid'));
        $this->assertNotContains($own->ulid, array_column($work['lessons'], 'ulid'));
    }

    #[Test]
    public function a_lesson_without_a_known_author_is_attributed_to_nobody(): void
    {
        $this->at('2027-01-13 15:00');
        $this->taughtLesson($this->substitute, '2027-01-13 09:00:00', ['outcome_recorded_by' => null, 'attendance_recorded_by' => null]);

        $this->assertSame([], $this->work()['lessons']);
    }

    #[Test]
    public function the_substitute_sees_what_the_titular_did(): void
    {
        $this->at('2027-01-13 15:00');
        $lesson = $this->taughtLesson($this->titular, '2027-01-13 09:00:00');

        $work = $this->work($this->substitute);

        $this->assertSame([$lesson->ulid], array_column($work['lessons'], 'ulid'));
        $this->assertSame('Teresa Titular', $work['authors'][(string) $this->titular->id]);
    }

    #[Test]
    public function instruments_show_who_created_changed_classified_and_completed_them(): void
    {
        $this->at('2027-01-13 15:00');
        $instrument = $this->instrument('Ficha de trabalho 3');
        $this->audited('instrument.created', $instrument, $this->substitute);
        $this->audited('instrument.updated', $instrument, $this->substitute);

        $this->inTenant(function () use ($instrument): void {
            $item = InstrumentItem::factory()->recycle($this->organization)->create(['instrument_id' => $instrument->id]);

            foreach ($this->enrollments as $enrollment) {
                StudentItemScore::factory()->recycle($this->organization)->create([
                    'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollment->id,
                    'assessed_by' => $this->substitute->id, 'assessed_at' => now(),
                ]);
            }

            $instrument->forceFill(['completed_by' => $this->substitute->id, 'completed_at' => now(), 'status' => 'completed'])->save();
        });

        $work = $this->work();

        $this->assertCount(1, $work['instruments']);
        $row = $work['instruments'][0];
        $this->assertSame('Ficha de trabalho 3', $row['title']);
        $this->assertSame('2027-01-14', $row['date']);
        $this->assertSame([
            'Criado: Sílvio Substituto',
            'Alterado: Sílvio Substituto',
            'Classificou 2 alunos: Sílvio Substituto',
            'Correção concluída: Sílvio Substituto',
        ], $this->actLines($work, $row['acts']));
    }

    #[Test]
    public function period_classifications_are_counted_by_act_and_author_with_the_publication_read_from_the_audit(): void
    {
        $this->at('2027-01-13 15:00');

        $this->inTenant(function (): void {
            $version = AssessmentProfileVersion::factory()->recycle($this->organization)->create();

            foreach ($this->enrollments as $enrollment) {
                Classification::create([
                    'enrollment_id' => $enrollment->id,
                    'academic_period_id' => $this->period->id,
                    'scope' => ClassificationScope::Period,
                    'assessment_profile_version_id' => $version->id,
                    'status' => ClassificationStatus::Confirmed,
                    // Uma classificação decidida tem sempre a decisão (CHECK em MySQL).
                    'proposed_value' => '3',
                    'final_value' => '3',
                    'confirmed_by' => $this->substitute->id,
                    'confirmed_at' => now(),
                ]);
            }
        });
        $this->audited('classification.published', $this->class, $this->substitute, ['period_id' => $this->period->id, 'scope' => 'period', 'published' => 2]);

        $work = $this->work();

        $this->assertSame([
            ['period' => '2.º Período', 'scope' => ClassificationScope::Period->label(), 'label' => 'Confirmadas', 'count' => 2, 'author_id' => $this->substitute->id],
            ['period' => '2.º Período', 'scope' => ClassificationScope::Period->label(), 'label' => 'Publicadas', 'count' => 2, 'author_id' => $this->substitute->id],
        ], $work['classifications']);
    }

    #[Test]
    public function a_rectification_is_counted_only_as_one_and_not_as_a_confirmation(): void
    {
        $this->at('2027-01-13 15:00');

        $this->inTenant(function (): void {
            $version = AssessmentProfileVersion::factory()->recycle($this->organization)->create();
            $cell = [
                'enrollment_id' => collect($this->enrollments)->first()->id, 'academic_period_id' => $this->period->id, 'scope' => ClassificationScope::Period,
                'assessment_profile_version_id' => $version->id, 'proposed_value' => '3',
            ];
            $owner = $this->class->teachers()->firstOrFail()->id;
            $original = Classification::create([...$cell, 'status' => ClassificationStatus::Published, 'final_value' => '3', 'confirmed_by' => $owner, 'confirmed_at' => '2026-12-18 10:00:00', 'published_at' => '2026-12-18 10:00:00']);
            $original->forceFill(['status' => ClassificationStatus::Superseded, 'superseded_by_id' => $original->id])->save();
            // Como RectifyClassification a grava: os carimbos da decisão nova são todos do mesmo instante.
            $by = $this->substitute->id;
            $new = Classification::create([
                ...$cell, 'status' => ClassificationStatus::Published, 'final_value' => '4', 'override_reason' => 'Erro de lançamento',
                'overridden_by' => $by, 'overridden_at' => now(), 'confirmed_by' => $by, 'confirmed_at' => now(), 'published_at' => now(),
                'rectifies_id' => $original->id, 'rectification_reason' => RectificationReason::EntryError, 'rectified_by' => $by, 'rectified_at' => now(),
            ]);
            $original->forceFill(['superseded_by_id' => $new->id])->save();
        });

        $this->assertSame([
            ['period' => '2.º Período', 'scope' => ClassificationScope::Period->label(), 'label' => 'Retificadas', 'count' => 1, 'author_id' => $this->substitute->id],
        ], $this->work()['classifications']);
    }

    #[Test]
    public function consolidated_moments_show_who_consolidated_them(): void
    {
        $this->at('2027-01-13 15:00');

        $this->inTenant(function (): void {
            $interim = InterimAssessment::create([
                'class_id' => $this->class->id, 'academic_period_id' => $this->period->id, 'created_by' => $this->substitute->id,
                'name' => 'Intercalar de janeiro', 'reference_date' => '2027-01-13', 'snapshot' => [], 'snapshot_hash' => str_repeat('a', 64),
                'created_at' => now(),
            ]);

            AssessmentMoment::create([
                'class_id' => $this->class->id, 'academic_period_id' => $this->period->id, 'kind' => AssessmentMomentKind::Interim,
                'label' => 'Intercalar de janeiro', 'reference_date' => '2027-01-13', 'interval_starts_on' => '2027-01-04',
                'interval_ends_on' => '2027-01-13', 'origin' => AssessmentMomentOrigin::InterimAssessment,
                'interim_assessment_id' => $interim->id, 'basis' => [], 'basis_hash' => str_repeat('b', 64),
                'confirmed_by' => $this->substitute->id, 'confirmed_at' => now(),
            ]);
        });

        $work = $this->work();

        $this->assertCount(1, $work['moments']);
        $this->assertSame('Intercalar de janeiro', $work['moments'][0]['label']);
        $this->assertSame(['Consolidado: Sílvio Substituto'], $this->actLines($work, $work['moments'][0]['acts']));
    }

    #[Test]
    public function records_are_counted_by_kind_and_author(): void
    {
        $this->at('2027-01-13 15:00');

        $this->inTenant(function (): void {
            foreach ([EvidenceKind::Homework, EvidenceKind::Homework, EvidenceKind::Lateness] as $kind) {
                EvidenceRecord::create([
                    'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[0]->id, 'kind' => $kind,
                    'description' => 'REGISTO-DO-SUBSTITUTO', 'occurred_at' => now(), 'created_by' => $this->substitute->id,
                ]);
            }
        });

        $work = $this->work();

        // Por ordem alfabética do tipo.
        $this->assertSame([
            ['kind' => EvidenceKind::Lateness->label(), 'count' => 1, 'author_id' => $this->substitute->id],
            ['kind' => EvidenceKind::Homework->label(), 'count' => 2, 'author_id' => $this->substitute->id],
        ], $work['records']);
    }

    #[Test]
    public function class_measures_show_who_created_and_who_reviewed_them(): void
    {
        $this->at('2027-01-13 15:00');

        $this->inTenant(function (): void {
            $created = $this->classMeasure('Tutoria entre pares', $this->substitute->id);
            $older = $this->classMeasure('Apoio ao estudo', $this->titular->id);
            InterventionReview::create(['intervention_id' => $older->id, 'reviewed_on' => '2027-01-13', 'reviewed_by' => $this->substitute->id]);
            unset($created);
        });

        $work = $this->work();

        $this->assertSame(['Tutoria entre pares', 'Apoio ao estudo'], array_column($work['measures'], 'title'));
        $this->assertSame(['Criada: Sílvio Substituto'], $this->actLines($work, $work['measures'][0]['acts']));
        $this->assertSame(['Revista: Sílvio Substituto'], $this->actLines($work, $work['measures'][1]['acts']));
    }

    #[Test]
    public function finalized_class_reports_of_other_authors_are_listed(): void
    {
        $this->at('2027-01-13 15:00');

        $report = $this->inTenant(fn (): Report => Report::factory()->recycle($this->organization)->create([
            'type' => ReportType::SchoolClass, 'class_id' => $this->class->id, 'title' => 'Relatório da turma — janeiro',
            'status' => ReportStatus::Finalized, 'finalized_at' => now(), 'finalized_by' => $this->substitute->id,
            'document' => ['sections' => []], 'document_hash' => str_repeat('c', 64), 'created_by' => $this->substitute->id,
        ]));

        $work = $this->work();

        $this->assertSame([[
            'ulid' => $report->ulid, 'title' => 'Relatório da turma — janeiro', 'type' => ReportType::SchoolClass->label(),
            'date' => '2027-01-13', 'author_id' => $this->substitute->id,
        ]], $work['reports']);
    }

    #[Test]
    public function changes_to_the_characterisation_show_who_made_them_without_the_text(): void
    {
        $this->at('2027-01-13 15:00');
        $this->as($this->substitute)
            ->put("/classes/{$this->class->ulid}/characterisation", ['summary' => 'CARACTERIZACAO-NOVA'])
            ->assertSessionHasNoErrors();

        $work = $this->work();

        $this->assertSame([['date' => '2027-01-13', 'author_id' => $this->substitute->id]], $work['characterisation']['class']);
        $this->assertStringNotContainsString('CARACTERIZACAO-NOVA', (string) json_encode($work));
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_the_class(): void
    {
        $count = function (): int {
            $this->at('2027-01-25 09:00');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->inTenant(fn () => app(ClassOthersWork::class)->for($this->titular, $this->class->fresh(), $this->organization, '2027-01-11', '2027-01-25'));
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->at('2027-01-13 15:00');
        $this->populate(1);
        $small = $count();

        $this->at('2027-01-14 15:00');
        $this->populate(6);
        $large = $count();

        $this->assertSame($small, $large);
    }

    /** Aulas, elementos, registos e medidas do substituto, `$times` vezes. */
    private function populate(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $lesson = $this->taughtLesson($this->substitute, now()->subHours(2)->toDateTimeString(), ['lesson_number' => null]);
            $this->audited('lesson.summary_saved', $lesson, $this->substitute);
            $instrument = $this->instrument("Elemento {$i}");
            $this->audited('instrument.created', $instrument, $this->substitute);

            $this->inTenant(function () use ($i): void {
                EvidenceRecord::create([
                    'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[0]->id, 'kind' => EvidenceKind::Participation,
                    'description' => 'x', 'occurred_at' => now(), 'created_by' => $this->substitute->id,
                ]);
                $this->classMeasure("Medida {$i}", $this->substitute->id);
            });
        }
    }

    private function classMeasure(string $title, int $authorId): Intervention
    {
        return Intervention::create([
            'class_id' => $this->class->id,
            'academic_period_id' => $this->period->id,
            'target_type' => InterventionTargetType::SchoolClass,
            'domain_relation' => InterventionDomainRelation::None,
            'intervention_type' => 'tutorial_support',
            'purpose' => 'recovery',
            'title' => $title,
            'status' => InterventionStatus::InProgress,
            'started_on' => '2027-01-13',
            'created_by' => $authorId,
        ]);
    }
}

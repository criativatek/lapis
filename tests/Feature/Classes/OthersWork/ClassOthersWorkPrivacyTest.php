<?php

namespace Tests\Feature\Classes\OthersWork;

use App\Models\Accompaniment;
use App\Models\ClassNotebookEntry;
use App\Models\InstrumentStudentComment;
use App\Models\Intervention;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\LessonNotHeldCause;
use App\Models\LessonOutcome;
use App\Models\LessonReminder;
use App\Models\LessonSequence;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\Subject;
use App\Models\TeacherAbsenceReason;
use App\Models\TeacherStrikeSituation;
use App\Models\TimetableActivity;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Classes\OthersWork\Concerns\BuildsOthersWorkFixtures;
use Tests\TestCase;

/**
 * O que «Enquanto esteve ausente» NUNCA mostra, um teste por tipo privado: o substituto
 * escreve-o durante a substituição, a titular lê a vista, e a marca não aparece em lado
 * nenhum da página (nem nas propriedades que o servidor envia).
 */
class ClassOthersWorkPrivacyTest extends TestCase
{
    use BuildsOthersWorkFixtures;
    use RefreshDatabase;

    private const SECRET = 'SEGREDO-DO-SUBSTITUTO-4K9';

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootOthersWorkFixtures();
        $this->at('2027-01-13 15:00');
    }

    /** A página inteira, como a titular a recebe — HTML e propriedades. */
    private function titularPage(): string
    {
        $this->at('2027-01-25 09:00');

        $response = $this->othersWorkPage($this->titular)->assertOk();

        return $response->getContent().json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE);
    }

    #[Test]
    public function the_substitutes_personal_lesson_reminders_never_appear(): void
    {
        $lesson = $this->taughtLesson($this->titular, '2027-01-13 09:00:00');
        $this->inTenant(fn () => LessonReminder::create(['lesson_id' => $lesson->id, 'user_id' => $this->substitute->id, 'body' => self::SECRET]));

        $page = $this->titularPage();

        $this->assertStringNotContainsString(self::SECRET, $page);
        // A aula é da titular: nada a mostrar sobre ela.
        $this->assertStringNotContainsString($lesson->ulid, $page);
    }

    #[Test]
    public function the_substitutes_class_notebook_never_appears(): void
    {
        $this->inTenant(fn () => ClassNotebookEntry::create([
            'class_id' => $this->class->id, 'author_id' => $this->substitute->id, 'title' => self::SECRET, 'body' => self::SECRET,
        ]));

        $this->assertStringNotContainsString(self::SECRET, $this->titularPage());
    }

    #[Test]
    public function private_comments_on_an_instrument_never_appear_and_do_not_bring_the_instrument_in(): void
    {
        $instrument = $this->instrument();
        $this->inTenant(fn () => InstrumentStudentComment::create([
            'instrument_id' => $instrument->id, 'enrollment_id' => $this->enrollments[0]->id, 'body' => self::SECRET,
            'created_by' => $this->substitute->id, 'updated_by' => $this->substitute->id,
        ]));
        $this->audited('instrument.student_comment_saved', $instrument, $this->substitute);

        $page = $this->titularPage();

        $this->assertStringNotContainsString(self::SECRET, $page);
        $this->assertStringNotContainsString($instrument->ulid, $page);
    }

    #[Test]
    public function the_substitutes_lesson_sequences_never_appear(): void
    {
        $this->inTenant(fn () => LessonSequence::create([
            'user_id' => $this->substitute->id,
            'subject_id' => $this->class->subject_id ?? Subject::factory()->recycle($this->organization)->create()->id,
            'academic_year_id' => $this->class->academic_year_id,
            'name' => self::SECRET,
        ]));

        $this->assertStringNotContainsString(self::SECRET, $this->titularPage());
    }

    #[Test]
    public function the_substitutes_other_activities_never_appear_even_when_they_name_the_class(): void
    {
        $this->inTenant(fn () => TimetableActivity::create([
            'user_id' => $this->substitute->id, 'kind' => 'meeting', 'title' => self::SECRET, 'class_id' => $this->class->id,
            'day_of_week' => 3, 'starts_at' => '15:00', 'ends_at' => '16:00', 'starts_on' => '2027-01-13',
        ]));

        $this->assertStringNotContainsString(self::SECRET, $this->titularPage());
    }

    #[Test]
    public function a_lesson_that_did_not_happen_says_so_without_the_cause_or_the_strike(): void
    {
        $this->taughtLesson($this->substitute, '2027-01-13 09:00:00', [
            'status' => 'prepared',
            'outcome' => LessonOutcome::NotHeld,
            'outcome_cause' => LessonNotHeldCause::Strike,
            'outcome_teacher_situation' => TeacherStrikeSituation::cases()[0],
            'outcome_cause_note' => self::SECRET,
            'attendance_recorded_at' => null,
            'attendance_recorded_by' => null,
        ]);
        $this->taughtLesson($this->substitute, '2027-01-13 11:00:00', [
            'status' => 'prepared',
            'outcome' => LessonOutcome::TeacherAbsent,
            'outcome_reason' => TeacherAbsenceReason::cases()[0],
            'attendance_recorded_at' => null,
            'attendance_recorded_by' => null,
        ]);

        $this->at('2027-01-25 09:00');
        $response = $this->othersWorkPage($this->titular)->assertOk();
        $lessons = $response->viewData('page')['props']['work']['lessons'];
        $props = (string) json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE);

        $this->assertSame(['Não realizada', 'Não realizada'], array_column($lessons, 'state'));
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        $this->assertStringNotContainsString('Greve', $props);
        $this->assertStringNotContainsString('strike', $props);
        $this->assertStringNotContainsString(TeacherAbsenceReason::cases()[0]->value, (string) json_encode($lessons));
    }

    #[Test]
    public function measures_anchored_in_an_accompaniment_never_appear(): void
    {
        $this->inTenant(function (): void {
            $accompaniment = Accompaniment::factory()->recycle($this->organization)->create([
                'student_id' => $this->enrollments[0]->student_id, 'user_id' => $this->substitute->id, 'assigned_by' => $this->owner->id,
                'starts_on' => '2027-01-11',
            ]);

            // Uma medida ancorada no acompanhamento não tem turma nem inscrição (CHECK
            // `interventions_anchor_check`): é do aluno acompanhado, não da turma.
            (new Intervention)->forceFill([
                'class_id' => null,
                'accompaniment_id' => $accompaniment->id,
                'student_id' => $this->enrollments[0]->student_id,
                'enrollment_id' => null,
                'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => 'tutorial_support',
                'purpose' => 'recovery',
                'title' => self::SECRET,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2027-01-13',
                'created_by' => $this->substitute->id,
            ])->save();
        });

        $this->assertStringNotContainsString(self::SECRET, $this->titularPage());
    }

    #[Test]
    public function draft_reports_of_another_author_never_appear_and_finalized_ones_do(): void
    {
        $this->inTenant(function (): void {
            Report::factory()->recycle($this->organization)->create([
                'type' => ReportType::SchoolClass, 'class_id' => $this->class->id, 'title' => self::SECRET,
                'created_by' => $this->substitute->id,
            ]);
            Report::factory()->recycle($this->organization)->create([
                'type' => ReportType::SchoolClass, 'class_id' => $this->class->id, 'title' => 'Relatório finalizado',
                'status' => ReportStatus::Finalized, 'finalized_at' => now(), 'finalized_by' => $this->substitute->id,
                'document' => ['sections' => []], 'document_hash' => str_repeat('c', 64), 'created_by' => $this->substitute->id,
            ]);
        });

        $page = $this->titularPage();

        $this->assertStringNotContainsString(self::SECRET, $page);
        $this->assertStringContainsString('Relatório finalizado', $page);
    }

    #[Test]
    public function the_audit_properties_and_summaries_never_reach_the_page(): void
    {
        $lesson = $this->taughtLesson($this->substitute, '2027-01-13 09:00:00');
        $this->inTenant(fn () => app(AuditLog::class)->record(
            'lesson.summary_saved', $lesson, causer: $this->substitute, summary: self::SECRET, properties: ['note' => self::SECRET],
        ));

        $this->assertStringNotContainsString(self::SECRET, $this->titularPage());
    }

    #[Test]
    public function what_was_done_through_technical_access_carries_neither_the_name_nor_the_id_of_the_technician(): void
    {
        $technician = User::factory()->create(['name' => 'Técnica Distintiva']);
        $lesson = $this->taughtLesson($this->substitute, '2027-01-12 09:00:00');
        $instrument = $this->instrument();
        $properties = ['acting_as_user_id' => $this->substitute->id];

        $this->audited('lesson.summary_saved', $lesson, $technician, $properties);
        $this->audited('instrument.updated', $instrument, $technician, $properties);
        $this->audited('classification.published', $this->class, $technician, $properties + ['period_id' => $this->period->id, 'published' => 2]);

        $response = $this->othersWorkPage($this->titular)->assertOk();
        $work = $response->viewData('page')['props']['work'];

        $this->assertSame('Suporte técnico Lapispro', $work['authors']['0']);
        $this->assertArrayNotHasKey((string) $technician->id, $work['authors']);
        $this->assertContains(0, array_column($work['lessons'][0]['acts'], 'author_id'));
        $this->assertSame([0], array_column($work['instruments'][0]['acts'], 'author_id'));
        $this->assertSame([0], array_column($work['classifications'], 'author_id'));
        $this->assertStringNotContainsString($technician->name, (string) $response->getContent());
    }
}

<?php

namespace Tests\Feature\Evidence;

use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Lesson;
use App\Services\Evidence\EvidenceRecordLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * FASE 1 DOS REGISTOS — MENOS ESCRITA, MAIS CONTEXTO (sem migrações).
 *
 * - Q2: a descrição é facultativa onde o tipo já diz o que aconteceu (atraso, falta de material,
 *   TPC, participação, comportamento meritório); continua obrigatória na observação genérica, na
 *   atividade e na ocorrência disciplinar formal. Um registo antigo sem descrição continua a
 *   poder ser corrigido e a restaurar.
 * - Q9: uma atividade entra nos relatórios por omissão; só uma exclusão explícita a tira.
 * - Q6: partindo de uma aula, a página dos registos aproveita a data da aula e volta para ela.
 */
class RecordEntrySimplificationTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
    }

    private function sole(): EvidenceRecord
    {
        return $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->sole());
    }

    // ---------------------------------------------------------------- Q2

    #[Test]
    public function the_kinds_that_already_say_what_happened_save_without_a_description(): void
    {
        $ana = $this->enroll('Ana Costa');

        foreach ([
            ['kind' => 'lateness'],
            ['kind' => 'missing_material'],
            ['kind' => 'positive_behaviour'],
            ['kind' => 'participation', 'participation_level' => 'positive'],
            ['kind' => 'homework', 'homework_status' => 'not_done'],
        ] as $payload) {
            $this->postRecord([...$payload, 'description' => '', 'enrollment_ids' => [$ana->id]])
                ->assertSessionHasNoErrors()->assertRedirect();
        }

        // A descrição é cifrada: compara-se o valor lido, não a coluna.
        $descriptions = $this->inTenant($this->organization, fn () => EvidenceRecord::query()->get()->pluck('description')->all());
        $this->assertSame(['', '', '', '', ''], $descriptions);
    }

    #[Test]
    public function a_generic_observation_an_activity_and_a_formal_incident_still_need_a_text(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'note', 'description' => '', 'enrollment_ids' => [$ana->id]])
            ->assertStatus(422)->assertJsonValidationErrors(['description']);
        $this->postRecord(['kind' => 'activity', 'activity_evaluation' => 'positive', 'description' => '', 'enrollment_ids' => []])
            ->assertStatus(422)->assertJsonValidationErrors(['description']);
        $this->postRecord(['kind' => 'incident', 'disciplinary_severity' => 'g3', 'description' => '', 'enrollment_ids' => [$ana->id]])
            ->assertStatus(422)->assertJsonValidationErrors(['description']);
        $this->postRecord(['kind' => 'progress', 'description' => '', 'enrollment_ids' => [$ana->id]])
            ->assertStatus(422)->assertJsonValidationErrors(['description']);
    }

    #[Test]
    public function an_old_incident_saved_without_a_description_can_still_be_corrected(): void
    {
        $ana = $this->enroll('Ana Costa');
        // Como era aceite antes da Fase 1.
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::create([
            'class_id' => $this->schoolClass->id,
            'enrollment_id' => $ana->id,
            'occurred_at' => '2026-10-05',
            'kind' => EvidenceKind::Incident,
            'disciplinary_severity' => 'g3',
            'description' => '',
            'created_by' => $this->teacher->id,
        ]));

        $this->putRecord($record, ['kind' => 'incident', 'disciplinary_severity' => 'g4', 'description' => '', 'enrollment_id' => $ana->id, 'occurred_at' => '2026-10-05'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('g4', $this->sole()->disciplinary_severity?->value);
        // A restauração de cópias continua a aceitar o que sempre aceitou.
        $this->assertTrue(EvidenceKind::Incident->allowsEmptyDescription());
    }

    #[Test]
    public function the_screen_is_told_which_kinds_have_an_optional_description(): void
    {
        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('kinds', fn ($kinds) => collect($kinds)->firstWhere('value', 'lateness')['description_optional'] === true
                    && collect($kinds)->firstWhere('value', 'incident')['description_optional'] === false
                    && collect($kinds)->firstWhere('value', 'note')['description_optional'] === false));
    }

    // ---------------------------------------------------------------- Q9

    #[Test]
    public function an_activity_is_included_in_reports_unless_the_teacher_excludes_it(): void
    {
        $this->postRecord(['kind' => 'activity', 'activity_evaluation' => 'positive', 'description' => 'Visita de estudo.', 'enrollment_ids' => []])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->sole()->activity_include_in_report);

        $this->inTenant($this->organization, fn () => EvidenceRecord::query()->forceDelete());

        $this->postRecord(['kind' => 'activity', 'activity_evaluation' => 'positive', 'description' => 'Visita de estudo.', 'activity_include_in_report' => false, 'enrollment_ids' => []])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->sole()->activity_include_in_report);
    }

    #[Test]
    public function an_explicit_exclusion_from_before_survives_an_edit_that_keeps_it(): void
    {
        $this->postRecord(['kind' => 'activity', 'activity_evaluation' => 'positive', 'description' => 'Debate.', 'activity_include_in_report' => false, 'enrollment_ids' => []]);
        $record = $this->sole();

        $this->putRecord($record, ['kind' => 'activity', 'activity_evaluation' => 'very_positive', 'description' => 'Debate.', 'activity_include_in_report' => false, 'occurred_at' => '2026-10-12'])
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->sole()->activity_include_in_report);
    }

    #[Test]
    public function an_edit_that_omits_the_field_keeps_the_exclusion(): void
    {
        $this->postRecord(['kind' => 'activity', 'activity_evaluation' => 'positive', 'description' => 'Debate.', 'activity_include_in_report' => false]);
        $record = $this->sole();

        // Sem a chave no pedido: `putRecord` só envia o que aqui está.
        $this->asTeacher()->putJson('/records/'.$record->ulid, [
            'kind' => 'activity', 'activity_evaluation' => 'very_positive', 'description' => 'Debate alargado.', 'occurred_at' => '2026-10-12',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('Debate alargado.', $this->sole()->description);
        $this->assertFalse($this->sole()->activity_include_in_report);
    }

    #[Test]
    public function the_listing_marks_an_excluded_activity_and_reads_no_choice_as_included(): void
    {
        $this->postRecord(['kind' => 'activity', 'activity_evaluation' => 'positive', 'description' => 'Debate.', 'activity_include_in_report' => false]);

        $this->assertStringEndsWith('— Excluída dos relatórios', (string) EvidenceRecordLabels::detail($this->sole()));

        $record = $this->sole();
        $record->activity_include_in_report = null;

        $this->assertStringEndsWith('— Incluída nos relatórios', (string) EvidenceRecordLabels::detail($record));
    }

    #[Test]
    public function a_record_that_is_not_an_activity_and_carries_a_stored_false_can_be_edited(): void
    {
        $ana = $this->enroll('Ana Costa');
        // Como o restauro de uma cópia o gravava.
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::create([
            'class_id' => $this->schoolClass->id,
            'enrollment_id' => $ana->id,
            'occurred_at' => '2026-10-05',
            'kind' => EvidenceKind::Note,
            'activity_include_in_report' => false,
            'description' => 'Observação restaurada.',
            'created_by' => $this->teacher->id,
        ]));

        $this->putRecord($record, ['kind' => 'note', 'description' => 'Observação corrigida.', 'activity_include_in_report' => false, 'enrollment_id' => $ana->id, 'occurred_at' => '2026-10-05'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNull($this->sole()->activity_include_in_report);
        $this->assertSame('Observação corrigida.', $this->sole()->description);
    }

    #[Test]
    public function a_new_record_that_is_not_an_activity_ignores_a_false_and_refuses_a_true(): void
    {
        $this->postRecord(['kind' => 'note', 'description' => 'Nota.', 'activity_include_in_report' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['activity_include_in_report']);
        $this->postRecord(['kind' => 'note', 'description' => 'Nota.', 'activity_include_in_report' => false])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->sole()->activity_include_in_report);
    }

    #[Test]
    public function the_listing_says_that_an_activity_is_included_in_reports(): void
    {
        $this->postRecord(['kind' => 'activity', 'activity_evaluation' => 'positive', 'description' => 'Debate.']);

        $this->assertStringEndsWith('— Incluída nos relatórios', (string) EvidenceRecordLabels::detail($this->sole()));
    }

    // ---------------------------------------------------------------- Q6

    private function lessonOn(string $startsAt, ?int $classId = null): Lesson
    {
        return $this->makeLesson(['class_id' => $classId ?? $this->schoolClass->id, 'starts_at' => $startsAt]);
    }

    #[Test]
    public function coming_from_a_lesson_the_form_takes_its_date_and_returns_to_it(): void
    {
        $lesson = $this->lessonOn('2026-10-07 10:15:00');

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records?aula='.$lesson->ulid.'&voltar='.urlencode('/lessons/'.$lesson->ulid))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lessonContext.ulid', $lesson->ulid)
                ->where('lessonContext.date', '2026-10-07')
                ->where('backUrl', '/lessons/'.$lesson->ulid)
                ->where('backLabel', 'Voltar à aula'));
    }

    #[Test]
    public function a_lesson_of_another_class_is_ignored_and_never_offers_a_way_back(): void
    {
        $other = $this->secondClass();
        $lesson = $this->lessonOn('2026-10-07 10:15:00', $other->id);

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records?aula='.$lesson->ulid.'&voltar='.urlencode('/lessons/'.$lesson->ulid))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lessonContext', null)
                ->where('backUrl', null));
    }

    #[Test]
    public function without_a_lesson_the_records_page_works_as_before(): void
    {
        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lessonContext', null));
    }
}

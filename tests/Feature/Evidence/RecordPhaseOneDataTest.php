<?php

namespace Tests\Feature\Evidence;

use App\Domain\Records\MaterialCatalogue;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordMaterial;
use App\Models\HomeworkStatus;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\RecordFollowupCase;
use App\Models\RecordFollowupCategory;
use App\Models\RecordMaterialPreference;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * FASE 1 DOS REGISTOS — OS DADOS: frases rápidas, materiais de uma situação, equipamento
 * indisponível (com motivo), «não aplicável» no TPC e a aula de onde o registo partiu. O
 * relógio da fixture está em 12/10/2026 (Lisboa).
 */
class RecordPhaseOneDataTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Passo B (a Fase 1 ligada): o que estes testes provam é o comportamento com a chave ligada;
        // RecordPhaseOneGateTest prova o passo A.
        config(['lapis.records_phase_one_enabled' => true]);
        $this->bootFollowupFixtures();
    }

    private function sole(): EvidenceRecord
    {
        return $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->with('materials')->sole());
    }

    // ------------------------------------------------------------ frases rápidas

    #[Test]
    public function a_behaviour_observation_saves_from_quick_phrases_alone(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord([
            'kind' => 'behaviour_observation', 'description' => '', 'enrollment_ids' => [$ana->id],
            'quick_phrases' => ['disruption.talked_during_explanation', 'devices.phone_without_permission'],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $record = $this->sole();
        $this->assertSame(EvidenceKind::BehaviourObservation, $record->kind);
        $this->assertSame(['disruption.talked_during_explanation', 'devices.phone_without_permission'], $record->quick_phrases);
        $this->assertSame('Conversou durante a explicação. Utilizou o telemóvel sem autorização.', $record->description);
    }

    #[Test]
    public function an_edited_description_wins_over_the_phrases(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord([
            'kind' => 'engagement', 'description' => 'Persistiu na resolução do problema 3.', 'enrollment_ids' => [$ana->id],
            'quick_phrases' => ['engagement.persisted'],
        ])->assertSessionHasNoErrors();

        $record = $this->sole();
        $this->assertSame('Persistiu na resolução do problema 3.', $record->description);
        $this->assertSame(['engagement.persisted'], $record->quick_phrases);
    }

    #[Test]
    public function a_phrase_of_another_kind_or_an_unknown_one_is_refused(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'engagement', 'description' => '', 'enrollment_ids' => [$ana->id], 'quick_phrases' => ['disruption.talked_during_explanation']])
            ->assertStatus(422)->assertJsonValidationErrors(['quick_phrases.0']);
        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'quick_phrases' => ['progress.progress_on_task']])
            ->assertStatus(422)->assertJsonValidationErrors(['quick_phrases.0']);
        $this->postRecord(['kind' => 'positive_behaviour', 'description' => '', 'enrollment_ids' => [$ana->id], 'quick_phrases' => ['positive.invented']])
            ->assertStatus(422)->assertJsonValidationErrors(['quick_phrases.0']);

        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count()));
    }

    #[Test]
    public function progress_and_difficulty_need_a_text_or_a_phrase(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'difficulty', 'description' => '', 'enrollment_ids' => [$ana->id], 'quick_phrases' => []])
            ->assertStatus(422)->assertJsonValidationErrors(['description']);

        $this->postRecord(['kind' => 'difficulty', 'description' => '', 'enrollment_ids' => [$ana->id], 'quick_phrases' => ['difficulty.needed_support']])
            ->assertSessionHasNoErrors();

        $this->assertSame('Necessitou de apoio para concluir a tarefa.', $this->sole()->description);
    }

    #[Test]
    public function the_three_new_kinds_save_without_a_description(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'behaviour_observation', 'description' => '', 'enrollment_ids' => [$ana->id]])->assertSessionHasNoErrors();
        $this->postRecord(['kind' => 'engagement', 'description' => '', 'enrollment_ids' => [$ana->id]])->assertSessionHasNoErrors();
        $this->postRecord(['kind' => 'equipment_unavailable', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['tablet'], 'unavailability_reason' => 'technical'])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count()));
    }

    // ------------------------------------------------------------ materiais

    #[Test]
    public function a_missing_material_situation_keeps_every_material_for_each_student(): void
    {
        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Sousa');

        $this->postRecord([
            'kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id, $rui->id],
            'materials' => ['textbook', 'daily_notebook'],
        ])->assertSessionHasNoErrors();

        $records = $this->inTenant($this->organization, fn () => EvidenceRecord::query()->with('materials')->orderBy('id')->get());
        $this->assertCount(2, $records);

        foreach ($records as $record) {
            $this->assertSame(
                [['textbook', 'Manual escolar'], ['daily_notebook', 'Caderno diário']],
                $record->materials->map(fn (EvidenceRecordMaterial $material): array => [$material->material_key, $material->label])->all(),
            );
            $this->assertSame($this->organization->id, $record->materials->first()?->organization_id);
        }

        // Uma situação é UM registo para o alerta, com os materiais que tiver (Q4).
        $this->assertSame(
            RecordFollowupCategory::MissingMaterial,
            RecordFollowupCategory::fromRecord(EvidenceKind::MissingMaterial, null),
        );
    }

    #[Test]
    public function materials_belong_only_to_the_two_material_kinds_and_must_exist(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['textbook']])
            ->assertStatus(422)->assertJsonValidationErrors(['materials']);
        $this->postRecord(['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['flute']])
            ->assertStatus(422)->assertJsonValidationErrors(['materials.0']);
        // A form that sends an empty list for another kind is fine.
        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => []])
            ->assertSessionHasNoErrors();
    }

    #[Test]
    public function equipment_unavailable_needs_an_equipment_and_a_reason_and_only_it_takes_a_reason(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'equipment_unavailable', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => [], 'unavailability_reason' => 'broken'])
            ->assertStatus(422)->assertJsonValidationErrors(['materials']);
        $this->postRecord(['kind' => 'equipment_unavailable', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['digital_kit_laptop']])
            ->assertStatus(422)->assertJsonValidationErrors(['unavailability_reason']);
        $this->postRecord(['kind' => 'equipment_unavailable', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['digital_kit_laptop'], 'unavailability_reason' => 'lost'])
            ->assertStatus(422)->assertJsonValidationErrors(['unavailability_reason']);
        $this->postRecord(['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['textbook'], 'unavailability_reason' => 'broken'])
            ->assertStatus(422)->assertJsonValidationErrors(['unavailability_reason']);

        $this->postRecord(['kind' => 'equipment_unavailable', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['digital_kit_laptop', 'charger'], 'unavailability_reason' => 'not_assigned'])
            ->assertSessionHasNoErrors();

        $record = $this->sole();
        $this->assertSame('not_assigned', $record->unavailability_reason?->value);
        $this->assertSame(['digital_kit_laptop', 'charger'], $record->materials->pluck('material_key')->all());
    }

    #[Test]
    public function a_teachers_own_material_is_accepted_and_a_colleagues_is_not(): void
    {
        $ana = $this->enroll('Ana Costa');
        $colleague = $this->colleagueTeaching();
        $mine = MaterialCatalogue::newCustomKey();
        $theirs = MaterialCatalogue::newCustomKey();

        $this->inTenant($this->organization, function () use ($colleague, $mine, $theirs): void {
            RecordMaterialPreference::create(['user_id' => $this->teacher->id, 'material_key' => $mine, 'label' => 'Flauta', 'position' => 0]);
            RecordMaterialPreference::create(['user_id' => $colleague->id, 'material_key' => $theirs, 'label' => 'Bata', 'position' => 0]);
        });

        $this->postRecord(['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => [$theirs]])
            ->assertStatus(422)->assertJsonValidationErrors(['materials.0']);
        $this->postRecord(['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => [$mine]])
            ->assertSessionHasNoErrors();

        $this->assertSame('Flauta', $this->sole()->materials->sole()->label);
    }

    #[Test]
    public function the_effective_catalogue_applies_the_teachers_choices_in_this_organization_only(): void
    {
        $custom = MaterialCatalogue::newCustomKey();
        $other = User::factory()->create()->personalOrganization();

        $this->inTenant($this->organization, function () use ($custom): void {
            RecordMaterialPreference::create(['user_id' => $this->teacher->id, 'material_key' => 'textbook', 'hidden' => true]);
            RecordMaterialPreference::create(['user_id' => $this->teacher->id, 'material_key' => 'calculator', 'position' => 1]);
            RecordMaterialPreference::create(['user_id' => $this->teacher->id, 'material_key' => $custom, 'label' => 'Flauta']);
        });
        // The same person's choices elsewhere never leak here.
        $this->inTenant($other, function (): void {
            RecordMaterialPreference::create(['user_id' => $this->teacher->id, 'material_key' => 'tablet', 'hidden' => true]);
        });

        $effective = $this->inTenant($this->organization, fn (): array => MaterialCatalogue::effectiveFor($this->teacher));
        $keys = array_column($effective, 'key');

        $this->assertCount(14, MaterialCatalogue::MATERIALS);
        $this->assertNotContains('textbook', $keys);
        $this->assertContains('tablet', $keys);
        $this->assertSame('calculator', $keys[0]);
        $this->assertSame(['key' => $custom, 'label' => 'Flauta', 'custom' => true], end($effective));

        // Hidden is presentation: the key stays selectable, so an old record can be corrected.
        $this->assertArrayHasKey('textbook', $this->inTenant($this->organization, fn (): array => MaterialCatalogue::selectableFor($this->teacher)));
    }

    #[Test]
    public function an_edit_without_the_new_fields_keeps_them_and_a_change_of_kind_drops_them(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->postRecord(['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['textbook']])->assertSessionHasNoErrors();
        $record = $this->sole();

        // An older form sends neither `materials` nor `quick_phrases`.
        $this->putRecord($record, ['description' => 'Esqueceu-se em casa.'])->assertSessionHasNoErrors();
        $record = $this->sole();
        $this->assertSame(['textbook'], $record->materials->pluck('material_key')->all());

        $this->putRecord($record, ['materials' => ['worksheet', 'binder']])->assertSessionHasNoErrors();
        $this->assertSame(['worksheet', 'binder'], $this->sole()->materials->pluck('material_key')->all());

        $this->putRecord($this->sole(), ['kind' => 'lateness'])->assertSessionHasNoErrors();
        $record = $this->sole();
        $this->assertSame(EvidenceKind::Lateness, $record->kind);
        $this->assertCount(0, $record->materials);
        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecordMaterial::query()->count()));
    }

    #[Test]
    public function an_undone_record_keeps_its_materials_but_they_never_count(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->postRecord(['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['textbook', 'calculator'], 'submission_key' => 'k-1'])
            ->assertSessionHasNoErrors();
        $record = $this->sole();

        $this->asTeacher()->postJson('/classes/'.$this->schoolClass->ulid.'/records/desfazer', ['records' => [$record->ulid]])->assertRedirect();

        $this->inTenant($this->organization, function (): void {
            $this->assertSame(0, EvidenceRecord::query()->count());
            $this->assertSame(2, EvidenceRecordMaterial::query()->count());
            $this->assertSame(0, EvidenceRecordMaterial::query()->ofLiveRecords()->count());
        });
    }

    // ------------------------------------------------------------ a aula

    #[Test]
    public function a_record_written_from_a_lesson_of_this_class_keeps_the_lesson(): void
    {
        $ana = $this->enroll('Ana Costa');
        $lesson = $this->makeLesson(['starts_at' => '2026-10-12 09:30:00', 'status' => LessonStatus::Taught]);

        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'lesson_id' => $lesson->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($lesson->id, $this->sole()->lesson_id);

        // An older form that does not send `lesson_id` never removes it.
        $this->putRecord($this->sole(), ['description' => 'Chegou às 9h40.'])->assertSessionHasNoErrors();
        $this->assertSame($lesson->id, $this->sole()->lesson_id);

        // Deleting the lesson never deletes the record.
        $this->inTenant($this->organization, fn () => Lesson::query()->whereKey($lesson->id)->delete());
        $this->assertNull($this->sole()->lesson_id);
    }

    #[Test]
    public function a_lesson_of_another_class_is_refused(): void
    {
        $ana = $this->enroll('Ana Costa');
        $other = $this->secondClass();
        $lesson = $this->inTenant($this->organization, fn (): Lesson => Lesson::create([
            'class_id' => $other->id, 'starts_at' => '2026-10-12 09:30:00', 'ends_at' => '2026-10-12 10:20:00',
            'status' => LessonStatus::Taught, 'created_by' => $this->teacher->id,
        ]));

        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'lesson_id' => $lesson->id])
            ->assertStatus(422)->assertJsonValidationErrors(['lesson_id']);
    }

    #[Test]
    public function a_lesson_of_another_organization_is_refused(): void
    {
        $ana = $this->enroll('Ana Costa');
        $stranger = User::factory()->create();
        $foreign = $stranger->personalOrganization();

        $lesson = $this->inTenant($foreign, function () use ($foreign, $stranger): Lesson {
            $class = SchoolClass::factory()->recycle($foreign)->create();

            return Lesson::create([
                'class_id' => $class->id, 'starts_at' => '2026-10-12 09:30:00', 'ends_at' => '2026-10-12 10:20:00',
                'status' => LessonStatus::Taught, 'created_by' => $stranger->id,
            ]);
        });

        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'lesson_id' => $lesson->id])
            ->assertStatus(422)->assertJsonValidationErrors(['lesson_id']);
    }

    // ------------------------------------------------------------ a página

    #[Test]
    public function the_records_page_sends_the_catalogue_the_phrases_and_the_reasons(): void
    {
        $ana = $this->enroll('Ana Costa');
        $lesson = $this->makeLesson(['starts_at' => '2026-10-12 09:30:00']);
        $this->postRecord(['kind' => 'equipment_unavailable', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['tablet'], 'unavailability_reason' => 'broken'])
            ->assertSessionHasNoErrors();

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records?aula='.$lesson->ulid)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('records/Show')
                ->has('materials', 14)
                ->where('materials.0', ['key' => 'textbook', 'label' => 'Manual escolar', 'custom' => false])
                ->has('quickPhrases.behaviour_observation', 4)
                ->where('quickPhrases.behaviour_observation.0.label', 'Perturbação')
                ->has('quickPhrases.engagement.0.phrases', 6)
                ->has('unavailabilityReasons', 4)
                ->where('unavailabilityReasons.1', ['value' => 'not_assigned', 'label' => 'Ainda não atribuído'])
                ->where('lessonContext.id', $lesson->id)
                ->where('records.0.materials', [['key' => 'tablet', 'label' => 'Tablet']])
                ->where('records.0.unavailability_reason', 'broken')
                ->where('records.0.quick_phrases', [])
                ->etc());
    }

    // ------------------------------------------------------------ acompanhamento

    #[Test]
    public function the_follow_up_counts_exactly_what_it_counted_before(): void
    {
        $expected = [
            'lateness' => RecordFollowupCategory::Lateness,
            'missing_material' => RecordFollowupCategory::MissingMaterial,
        ];

        foreach (EvidenceKind::cases() as $kind) {
            if ($kind === EvidenceKind::Homework) {
                foreach (HomeworkStatus::cases() as $status) {
                    $this->assertSame(
                        $status === HomeworkStatus::NotDone ? RecordFollowupCategory::HomeworkNotDone : null,
                        RecordFollowupCategory::fromRecord($kind, $status),
                        "TPC «{$status->value}»",
                    );
                }

                continue;
            }

            $this->assertSame($expected[$kind->value] ?? null, RecordFollowupCategory::fromRecord($kind, null), "Tipo «{$kind->value}»");
        }
    }

    #[Test]
    public function the_new_kinds_and_not_applicable_never_open_a_follow_up_case(): void
    {
        $ana = $this->enroll('Ana Costa');

        foreach (['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08'] as $day) {
            $this->postRecord(['kind' => 'behaviour_observation', 'description' => '', 'occurred_at' => $day, 'enrollment_ids' => [$ana->id], 'quick_phrases' => ['guidance.refused_task']])->assertSessionHasNoErrors();
            $this->postRecord(['kind' => 'engagement', 'description' => '', 'occurred_at' => $day, 'enrollment_ids' => [$ana->id], 'quick_phrases' => ['engagement.did_not_finish_task']])->assertSessionHasNoErrors();
            $this->postRecord(['kind' => 'equipment_unavailable', 'description' => '', 'occurred_at' => $day, 'enrollment_ids' => [$ana->id], 'materials' => ['digital_kit_laptop'], 'unavailability_reason' => 'broken'])->assertSessionHasNoErrors();
            $this->saveHomework($day, [$ana->id => 'not_applicable'])->assertSessionHasNoErrors();
        }

        $this->assertSame(0, $this->alertCount());
        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => RecordFollowupCase::query()->count()));
        $this->assertSame(4, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->where('homework_status', 'not_applicable')->count()));
    }

    #[Test]
    public function the_homework_grid_takes_not_applicable_and_shows_it_back(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->saveHomework('2026-10-12', [$ana->id => 'not_applicable'])->assertSessionHasNoErrors();

        $this->asTeacher()->getJson('/classes/'.$this->schoolClass->ulid.'/records/homework-batch?occurred_at=2026-10-12')
            ->assertOk()
            ->assertJsonPath('enrollments.0.homework_status', 'not_applicable');

        // Back to «não verificado» removes the marking, as for any other status.
        $this->saveHomework('2026-10-12', [$ana->id => null])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count()));
    }
}

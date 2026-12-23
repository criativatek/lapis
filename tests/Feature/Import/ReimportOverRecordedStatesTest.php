<?php

namespace Tests\Feature\Import;

use App\Domain\Import\Correction\CorrectionGridSource;
use App\Domain\Import\Correction\ImportMapping;
use App\Domain\Import\Correction\IssueCode;
use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentStatus;
use App\Models\InstrumentType;
use App\Models\StudentItemScore;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\RecordScores;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

/**
 * The ordinary sequence «mark the absences in the grid, import the platform's
 * file afterwards».
 *
 * A cell with a state and no mark — «ausente», «dispensado», «não aplicável» —
 * has `points_earned` NULL, and reading it as an empty string made the
 * comparison with the file's mark throw: the preview and the confirmation both
 * failed with a 500 and the import stayed stuck (lapis-31, D1).
 *
 * The rule now is the one marks already follow: silence keeps what the teacher
 * recorded. The preview says it in a sentence of its own; only an explicit
 * choice replaces it. A «por avaliar» row is not a decision and is filled like
 * an empty cell.
 */
class ReimportOverRecordedStatesTest extends CorrectionImportHttpTest
{
    /** @var list<int> */
    protected array $enrollments = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->enrollments = app(CurrentOrganization::class)->runFor(
            $this->organization,
            fn (): array => Enrollment::where('class_id', $this->class->id)->orderBy('class_number')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );
    }

    protected function uploadAgain(): CorrectionImport
    {
        Storage::fake('local');

        $this->actingAs($this->teacher)->post('/imports/correction', [
            'class_id' => $this->class->id,
            'source' => CorrectionGridSource::Plickers->value,
            'file' => $this->fixture(),
        ])->assertRedirect();

        return app(CurrentOrganization::class)->runFor($this->organization, fn () => CorrectionImport::latest('id')->firstOrFail());
    }

    /**
     * First import, by question: three items worth 2. Ana answers all three
     * right (2, 2, 2), Bruno one (2, 0, 0), Carla answered nothing.
     *
     * @return array{0: Instrument, 1: list<int>}
     */
    protected function importedOnce(): array
    {
        $import = $this->uploadAgain();
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->completeMapping());
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        return app(CurrentOrganization::class)->runFor($this->organization, function (): array {
            $instrument = Instrument::firstOrFail();

            return [$instrument, $instrument->items()->orderBy('sequence')->pluck('id')->map(fn ($id): int => (int) $id)->all()];
        });
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string}>  $states  enrollment, item, state
     */
    protected function record(Instrument $instrument, array $states): void
    {
        app(CurrentOrganization::class)->runFor($this->organization, function () use ($instrument, $states): void {
            $cells = [];

            foreach ($states as [$enrollmentId, $itemId, $state]) {
                $current = StudentItemScore::where('instrument_item_id', $itemId)->where('enrollment_id', $enrollmentId)->first();
                $cells[] = [
                    'enrollment_id' => $enrollmentId,
                    'instrument_item_id' => $itemId,
                    'result_state' => $state,
                    'lock_version' => $current?->lock_version ?? 0,
                ];
            }

            app(RecordScores::class)->save($instrument, $cells, $this->teacher);
        });
    }

    /**
     * @param  list<int>  $itemIds
     * @param  array<string, string>  $conflicts
     */
    protected function associateByQuestion(CorrectionImport $import, Instrument $instrument, array $itemIds, array $conflicts = []): void
    {
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", [
            'mode' => ImportMapping::MODE_ASSOCIATE,
            'result_mode' => ImportMapping::RESULT_PER_QUESTION,
            'instrument_id' => $instrument->id,
            'students' => [
                'student:1' => $this->enrollments[0],
                'student:2' => $this->enrollments[1],
                'student:3' => $this->enrollments[2],
            ],
            'items' => ['item:6' => $itemIds[0], 'item:7' => $itemIds[1], 'item:8' => $itemIds[2]],
            'conflicts' => $conflicts,
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}> "enrollment:item" => [state, points]
     */
    protected function cells(Instrument $instrument): array
    {
        return app(CurrentOrganization::class)->runFor($this->organization, fn (): array => StudentItemScore::where('instrument_id', $instrument->id)
            ->get()
            ->mapWithKeys(fn (StudentItemScore $score): array => [
                $score->enrollment_id.':'.$score->instrument_item_id => [
                    $score->result_state->value,
                    $score->points_earned === null ? null : (string) $score->points_earned,
                ],
            ])->all());
    }

    #[Test]
    public function recorded_states_survive_a_reimport_and_the_preview_says_so(): void
    {
        [$instrument, $items] = $this->importedOnce();
        [$ana, $bruno] = $this->enrollments;

        $this->record($instrument, [
            [$ana, $items[0], 'absent'],
            [$ana, $items[1], 'exempt'],
            [$ana, $items[2], 'not_applicable'],
            [$bruno, $items[0], 'absent_justified'],
        ]);
        $before = $this->cells($instrument);

        $import = $this->uploadAgain();
        $this->associateByQuestion($import, $instrument, $items);

        // Before the fix: InvalidArgumentException «Valor não numérico no cálculo» — a 500.
        $response = $this->actingAs($this->teacher)->get("/imports/correction/{$import->ulid}")->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertTrue($props['preview']['can_confirm']);
        $kept = collect($props['preview']['issues'])->firstWhere('code', IssueCode::StateKept->value);
        $this->assertNotNull($kept, 'A pré-visualização tem de dizer que os estados se mantêm.');
        $this->assertSame('warning', $kept['severity']);
        $this->assertSame(4, $kept['context']['cells']);
        $this->assertStringContainsString('4 células', $kept['message']);
        $this->assertStringContainsString('ausente', $kept['message']);
        $this->assertStringContainsString('Mantêm-se os estados registados', $kept['message']);
        $this->assertStringContainsString('limpe primeiro os estados na grelha', $kept['message']);

        // Mark conflicts are a different thing and are not inflated by states.
        $this->assertSame([], $props['conflicts']);

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(CorrectionImportStatus::Imported, app(CurrentOrganization::class)->runFor($this->organization, fn () => $import->fresh()->status));
        $this->assertSame($before, $this->cells($instrument), 'Nada pode ser substituído em silêncio.');
    }

    #[Test]
    public function a_pending_row_is_not_a_decision_and_is_filled_from_the_file(): void
    {
        [$instrument, $items] = $this->importedOnce();
        [$ana] = $this->enrollments;

        // RecordScores removes a cell put back to «por avaliar», so a pending
        // ROW only comes from older data or another path. Written directly,
        // with a version the import has to carry along.
        $this->record($instrument, [[$ana, $items[0], 'pending']]);
        DB::table('student_item_scores')->insert([
            'organization_id' => $this->organization->id,
            'instrument_id' => $instrument->id,
            'instrument_item_id' => $items[0],
            'enrollment_id' => $ana,
            'result_state' => 'pending',
            'points_earned' => null,
            'lock_version' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertSame(['pending', null], $this->cells($instrument)[$ana.':'.$items[0]]);

        $import = $this->uploadAgain();
        $this->associateByQuestion($import, $instrument, $items);

        $preview = $this->actingAs($this->teacher)->get("/imports/correction/{$import->ulid}")->viewData('page')['props']['preview'];
        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::StateKept->value));

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(['assessed', '2.0000'], $this->cells($instrument)[$ana.':'.$items[0]]);
    }

    #[Test]
    public function an_explicit_choice_replaces_a_mark_but_never_a_recorded_state(): void
    {
        [$instrument, $items] = $this->importedOnce();
        [$ana, $bruno] = $this->enrollments;

        // Ana: absent. Bruno: 1 where the file says 2 — a mark conflict.
        $this->record($instrument, [[$ana, $items[0], 'absent']]);
        app(CurrentOrganization::class)->runFor($this->organization, function () use ($instrument, $items, $bruno): void {
            $current = StudentItemScore::where('instrument_item_id', $items[0])->where('enrollment_id', $bruno)->firstOrFail();
            app(RecordScores::class)->save($instrument, [[
                'enrollment_id' => $bruno, 'instrument_item_id' => $items[0], 'result_state' => 'assessed',
                'points_earned' => 1, 'lock_version' => $current->lock_version,
            ]], $this->teacher);
        });

        // «Importar» for both: the mark conflict the preview offers, and a
        // stale or forged choice for the state, which it never offers.
        $import = $this->uploadAgain();
        $this->associateByQuestion($import, $instrument, $items, [
            $ana.':'.$items[0] => ImportMapping::CONFLICT_IMPORT,
            $bruno.':'.$items[0] => ImportMapping::CONFLICT_IMPORT,
        ]);

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $cells = $this->cells($instrument);
        $this->assertSame(['assessed', '2.0000'], $cells[$bruno.':'.$items[0]], 'Conflito de nota escolhido: substitui.');
        $this->assertSame(['absent', null], $cells[$ana.':'.$items[0]], 'Um estado nunca é substituído por uma escolha.');
    }

    #[Test]
    public function a_stale_choice_cannot_replace_a_state_recorded_after_the_preview(): void
    {
        [$instrument, $items] = $this->importedOnce();
        [, $bruno] = $this->enrollments;

        // The preview showed a mark conflict on Bruno's cell and the teacher
        // chose «importar»; before confirming, someone put the cell under review.
        app(CurrentOrganization::class)->runFor($this->organization, function () use ($instrument, $items, $bruno): void {
            $current = StudentItemScore::where('instrument_item_id', $items[0])->where('enrollment_id', $bruno)->firstOrFail();
            app(RecordScores::class)->save($instrument, [[
                'enrollment_id' => $bruno, 'instrument_item_id' => $items[0], 'result_state' => 'assessed',
                'points_earned' => 1, 'lock_version' => $current->lock_version,
            ]], $this->teacher);
        });
        $import = $this->uploadAgain();
        $this->associateByQuestion($import, $instrument, $items, [$bruno.':'.$items[0] => ImportMapping::CONFLICT_IMPORT]);

        $this->record($instrument, [[$bruno, $items[0], 'under_review']]);

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(['under_review', null], $this->cells($instrument)[$bruno.':'.$items[0]]);
    }

    #[Test]
    public function the_global_result_keeps_a_recorded_state_on_an_existing_evaluation(): void
    {
        $target = app(CurrentOrganization::class)->runFor($this->organization, fn (): Instrument => app(InstrumentBuilder::class)->create(
            $this->class,
            [
                'academic_period_id' => $this->period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Ficha já existente',
                'applied_on' => now()->subDays(3)->toDateString(),
                'status' => InstrumentStatus::InCorrection->value,
                'counts_toward_classification' => true,
                'purpose' => 'formative',
                'total_points' => '20',
            ],
            [['code' => 'G', 'label' => 'Global', 'points_possible' => 20.0, 'group_index' => 0, 'domains' => []]],
        ));
        $itemId = app(CurrentOrganization::class)->runFor($this->organization, fn (): int => (int) InstrumentItem::where('instrument_id', $target->id)->firstOrFail()->id);
        [$ana, $bruno] = $this->enrollments;

        $this->record($target, [[$ana, $itemId, 'absent']]);

        $import = $this->uploadAgain();
        $mapping = $this->overallMapping();
        $mapping['mode'] = ImportMapping::MODE_ASSOCIATE;
        $mapping['instrument_id'] = $target->id;
        $mapping['overall_item_id'] = $itemId;
        unset($mapping['instrument'], $mapping['overall_domains']);
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $mapping);

        $preview = $this->actingAs($this->teacher)->get("/imports/correction/{$import->ulid}")->assertOk()->viewData('page')['props']['preview'];
        $kept = collect($preview['issues'])->firstWhere('code', IssueCode::StateKept->value);
        $this->assertNotNull($kept);
        $this->assertStringContainsString('1 célula tem um estado registado na grelha (ausente)', $kept['message']);
        $this->assertStringContainsString('Mantém-se o estado registado', $kept['message']);

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $cells = $this->cells($target);
        $this->assertSame(['absent', null], $cells[$ana.':'.$itemId]);
        $this->assertSame(['assessed', '6.6000'], $cells[$bruno.':'.$itemId]);
    }

    #[Test]
    public function annulled_and_under_review_cells_are_kept_and_a_mark_conflict_stays_separate(): void
    {
        [$instrument, $items] = $this->importedOnce();
        [$ana, $bruno] = $this->enrollments;

        // Ana: two decisions that are not marks. Bruno: a real mark conflict —
        // 1 where the file says 2.
        $this->record($instrument, [
            [$ana, $items[0], 'annulled'],
            [$ana, $items[1], 'under_review'],
        ]);
        app(CurrentOrganization::class)->runFor($this->organization, function () use ($instrument, $items, $bruno): void {
            $current = StudentItemScore::where('instrument_item_id', $items[0])->where('enrollment_id', $bruno)->firstOrFail();
            app(RecordScores::class)->save($instrument, [[
                'enrollment_id' => $bruno, 'instrument_item_id' => $items[0], 'result_state' => 'assessed',
                'points_earned' => 1, 'lock_version' => $current->lock_version,
            ]], $this->teacher);
        });
        $before = $this->cells($instrument);
        $versions = app(CurrentOrganization::class)->runFor($this->organization, fn (): array => StudentItemScore::where('instrument_id', $instrument->id)->pluck('lock_version', 'id')->all());

        $import = $this->uploadAgain();
        $this->associateByQuestion($import, $instrument, $items);

        $props = $this->actingAs($this->teacher)->get("/imports/correction/{$import->ulid}")->assertOk()->viewData('page')['props'];
        $kept = collect($props['preview']['issues'])->firstWhere('code', IssueCode::StateKept->value);
        $this->assertSame(2, $kept['context']['cells']);
        $this->assertStringContainsString('anulado', $kept['message']);
        $this->assertStringContainsString('em revisão', $kept['message']);
        $this->assertCount(1, $props['conflicts'], 'O conflito de nota conta-se à parte.');
        $this->assertSame($bruno, $props['conflicts'][0]['enrollment_id']);

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame($before, $this->cells($instrument));
        $this->assertSame($versions, app(CurrentOrganization::class)->runFor($this->organization, fn (): array => StudentItemScore::where('instrument_id', $instrument->id)->pluck('lock_version', 'id')->all()), 'Células mantidas não são reescritas.');
    }

    #[Test]
    public function a_mark_given_as_a_level_is_not_called_a_state(): void
    {
        [$instrument, $items] = $this->importedOnce();
        [$ana] = $this->enrollments;

        // «Avaliado» by a level of the scale: points_earned NULL, scale_level_id
        // set — a mark, not a state. Written directly; the CHECK allows it.
        $levelId = (int) DB::table('scale_levels')->value('id');
        app(CurrentOrganization::class)->runFor($this->organization, fn () => StudentItemScore::where('instrument_item_id', $items[0])->where('enrollment_id', $ana)->delete());
        DB::table('student_item_scores')->insert([
            'organization_id' => $this->organization->id,
            'instrument_id' => $instrument->id,
            'instrument_item_id' => $items[0],
            'enrollment_id' => $ana,
            'result_state' => 'assessed',
            'points_earned' => null,
            'scale_level_id' => $levelId,
            'lock_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $import = $this->uploadAgain();
        $this->associateByQuestion($import, $instrument, $items);

        $preview = $this->actingAs($this->teacher)->get("/imports/correction/{$import->ulid}")->assertOk()->viewData('page')['props']['preview'];
        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::StateKept->value));

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $row = DB::table('student_item_scores')->where('instrument_item_id', $items[0])->where('enrollment_id', $ana)->first();
        $this->assertSame('assessed', $row->result_state);
        $this->assertNull($row->points_earned);
        $this->assertSame($levelId, (int) $row->scale_level_id, 'O nível não pode ser apagado em silêncio.');
    }
}

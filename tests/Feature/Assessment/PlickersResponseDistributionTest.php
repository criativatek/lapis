<?php

namespace Tests\Feature\Assessment;

use App\Domain\Import\Correction\CorrectionGridSource;
use App\Domain\Import\Correction\ImportMapping;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\PlickersResponseDistribution;
use App\Services\Import\Correction\ImportCorrectionGrid;
use App\Services\Import\Correction\PlickersCsvParser;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\EntitlementsSeeder;
use Database\Seeders\InstrumentTypesSeeder;
use Database\Seeders\SystemScalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * F1-E: «Respostas no Plickers». Uses the real chain — the fixture CSV is read by
 * the parser and confirmed through ImportCorrectionGrid — so the snapshot is the one
 * production writes. The fixture: three questions keyed A, B, C; Ana answered A B C,
 * Bruno A C B, Carla nothing. A fourth enrolment (#4) is not in the file.
 */
class PlickersResponseDistributionTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected Organization $organization;

    protected SchoolClass $class;

    protected AcademicPeriod $period;

    /** @var array<string, Enrollment> */
    protected array $enrollments = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(EntitlementsSeeder::class);
        $this->seed(SystemScalesSeeder::class);
        $this->seed(InstrumentTypesSeeder::class);

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->subscribe('pro');

        $this->inTenant(function (): void {
            $year = AcademicYear::factory()->recycle($this->organization)->create();
            $this->period = AcademicPeriod::factory()->recycle($this->organization)->for($year)->create();
            $subject = Subject::factory()->recycle($this->organization)->create();

            $this->class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);
            Domain::factory()->recycle($this->organization)->create();

            foreach ([1 => 'student:1', 2 => 'student:2', 3 => 'student:3', 4 => null] as $number => $sourceKey) {
                $enrollment = Enrollment::factory()->recycle($this->organization)->create([
                    'class_id' => $this->class->id,
                    'class_number' => $number,
                    'enrolled_on' => now()->subMonths(6)->toDateString(),
                ]);

                if ($sourceKey !== null) {
                    $this->enrollments[$sourceKey] = $enrollment;
                }
            }
        });
    }

    protected function inTenant(callable $callback, ?Organization $organization = null): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization ?? $this->organization, $callback);
    }

    protected function subscribe(string $planKey): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())->delete();

        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->getKey(),
            'plan_id' => Plan::where('key', $planKey)->firstOrFail()->getKey(),
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);

        app(Entitlements::class)->flush();
    }

    protected function mapping(array $overrides = []): ImportMapping
    {
        return $this->inTenant(function () use ($overrides): ImportMapping {
            $domainId = Domain::query()->firstOrFail()->id;
            $allocation = [['domain_id' => $domainId, 'allocation_percent' => '100']];

            return new ImportMapping(
                mode: $overrides['mode'] ?? ImportMapping::MODE_CREATE,
                instrumentId: $overrides['instrumentId'] ?? null,
                students: [
                    'student:1' => $this->enrollments['student:1']->id,
                    'student:2' => $this->enrollments['student:2']->id,
                    'student:3' => $this->enrollments['student:3']->id,
                ],
                items: $overrides['items'] ?? [],
                points: ['item:6' => '2', 'item:7' => '2', 'item:8' => '2'],
                domains: ['item:6' => $allocation, 'item:7' => $allocation, 'item:8' => $allocation],
                instrumentAttributes: [
                    'title' => 'Teste importado',
                    'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                    'applied_on' => now()->subDays(3)->toDateString(),
                    'academic_period_id' => $this->period->id,
                    'purpose' => 'formative',
                    'counts_toward_classification' => true,
                    'total_points' => 6,
                ],
            );
        });
    }

    protected function makeImport(ImportMapping $mapping, string $status = 'ready'): CorrectionImport
    {
        $grid = (new PlickersCsvParser)->parse(base_path('tests/Fixtures/Import/plickers-basico.csv'), 'plickers-basico.csv');

        return $this->inTenant(fn (): CorrectionImport => CorrectionImport::create([
            'class_id' => $this->class->id,
            'source' => CorrectionGridSource::Plickers->value,
            'status' => $status,
            'uploaded_by' => $this->teacher->getKey(),
            'stored_path' => 'correction-imports/exemplo.csv',
            'file_sha256' => str_repeat('a', 64),
            'canonical_snapshot' => $grid->toArray(),
            'mapping_snapshot' => $mapping->toArray(),
        ]));
    }

    /** An instrument created by a confirmed import, plus the import. */
    protected function imported(): Instrument
    {
        return $this->inTenant(fn (): Instrument => app(ImportCorrectionGrid::class)->confirm($this->makeImport($this->mapping()), $this->teacher));
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function distribution(Instrument $instrument, ?Organization $organization = null): ?array
    {
        return $this->inTenant(fn (): ?array => app(PlickersResponseDistribution::class)->forInstrument($instrument->fresh()), $organization);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    protected function editSnapshot(Instrument $instrument, callable $change): void
    {
        $this->inTenant(function () use ($instrument, $change): void {
            $import = CorrectionImport::where('instrument_id', $instrument->id)->firstOrFail();
            $import->forceFill(['canonical_snapshot' => $change($import->canonical_snapshot)])->save();
        });
    }

    /** @return array<string, array<string, mixed>> */
    protected function byCode(?array $distribution): array
    {
        $this->assertNotNull($distribution);

        return collect($distribution['questions'])->keyBy('code')->all();
    }

    #[Test]
    public function it_counts_each_alternative_marks_the_correct_one_and_keeps_no_answer_apart(): void
    {
        $distribution = $this->distribution($this->imported());
        $questions = $this->byCode($distribution);

        $this->assertSame(3, $distribution['in_file']);
        $this->assertSame(1, $distribution['not_in_file']);
        $this->assertSame([], $distribution['notes']);
        $this->assertCount(3, $questions);

        $first = $questions['A'];
        $this->assertTrue($first['has_answer_key']);
        $this->assertSame('A', $first['correct']);
        $this->assertSame([['A', 2, '66.7', true]], array_map(fn (array $o): array => [$o['letter'], $o['count'], $o['percent'], $o['is_correct']], $first['options']));
        $this->assertSame(1, $first['unanswered']);
        $this->assertSame('33.3', $first['unanswered_percent']);

        // «B»: Ana B (correct), Bruno C → A..C listed in order, A with zero.
        $second = $questions['B'];
        $this->assertSame(['A', 'B', 'C'], array_column($second['options'], 'letter'));
        $this->assertSame([0, 1, 1], array_column($second['options'], 'count'));
        $this->assertSame([false, true, false], array_column($second['options'], 'is_correct'));
        $this->assertSame(1, $second['unanswered']);
    }

    #[Test]
    public function it_exposes_only_aggregates_never_a_name_or_an_identifier(): void
    {
        $distribution = $this->distribution($this->imported());
        $json = json_encode($distribution, JSON_THROW_ON_ERROR);

        foreach (['Ana', 'Bruno', 'Carla', 'enrollment', 'student', 'Exemplo'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json);
        }
    }

    #[Test]
    public function a_question_without_an_answer_key_shows_the_distribution_and_marks_nothing(): void
    {
        $instrument = $this->imported();
        $this->editSnapshot($instrument, function (array $snapshot): array {
            $snapshot['items'][0]['answer_key'] = null;

            return $snapshot;
        });

        $question = $this->byCode($this->distribution($instrument))['A'];

        $this->assertFalse($question['has_answer_key']);
        $this->assertNull($question['correct']);
        $this->assertSame([false], array_column($question['options'], 'is_correct'));
        $this->assertSame([2], array_column($question['options'], 'count'));
    }

    #[Test]
    public function a_dash_or_blank_is_no_answer(): void
    {
        $instrument = $this->imported();
        $this->editSnapshot($instrument, function (array $snapshot): array {
            foreach ($snapshot['results'] as $index => $result) {
                if ($result['item_source_key'] === 'item:6' && $result['raw_response'] === 'A') {
                    $snapshot['results'][$index]['raw_response'] = '-';
                }
            }

            return $snapshot;
        });

        $question = $this->byCode($this->distribution($instrument))['A'];

        $this->assertSame(3, $question['unanswered']);
        $this->assertSame('100.0', $question['unanswered_percent']);
    }

    #[Test]
    public function a_late_student_in_the_file_but_outside_the_roster_is_ignored(): void
    {
        $instrument = $this->imported();

        // Enrolled AFTER the instrument was applied: not in the analysis' roster.
        $lateId = $this->inTenant(fn (): int => Enrollment::factory()->recycle($this->organization)->create([
            'class_id' => $this->class->id,
            'class_number' => 9,
            'enrolled_on' => now()->toDateString(),
        ])->id);

        $this->editSnapshot($instrument, function (array $snapshot) use ($lateId): array {
            $snapshot['results'][] = ['enrollment_id' => $lateId, 'item_source_key' => 'item:6', 'raw_response' => 'D', 'is_correct' => false, 'source_value' => 'D'];

            return $snapshot;
        });

        $distribution = $this->distribution($instrument);

        $this->assertSame(3, $distribution['in_file']);
        $this->assertSame(1, $distribution['not_in_file']);
        $this->assertSame(['A'], array_column($this->byCode($distribution)['A']['options'], 'letter'));
    }

    #[Test]
    public function an_import_that_was_never_confirmed_is_not_read(): void
    {
        $instrument = $this->imported();

        // Newer, same instrument, same shape — but cancelled, ready or failed.
        foreach (['cancelled', 'ready', 'failed', 'parsed'] as $status) {
            $import = $this->makeImport($this->mapping(), $status);
            $this->inTenant(fn () => $import->forceFill(['instrument_id' => $instrument->id, 'confirmed_at' => now()->addHour()])->save());
        }

        $distribution = $this->distribution($instrument);

        $this->assertSame(3, $distribution['in_file']);
        $this->assertSame(['A'], array_column($this->byCode($distribution)['A']['options'], 'letter'));
    }

    #[Test]
    public function only_unconfirmed_imports_means_no_block(): void
    {
        $instrument = $this->inTenant(fn (): Instrument => Instrument::factory()->recycle($this->organization)->create(['class_id' => $this->class->id]));
        $import = $this->makeImport($this->mapping(), CorrectionImportStatus::Cancelled->value);
        $this->inTenant(fn () => $import->forceFill(['instrument_id' => $instrument->id])->save());

        $this->assertNull($this->distribution($instrument));
    }

    #[Test]
    public function an_instrument_with_no_plickers_import_has_no_block(): void
    {
        $instrument = $this->inTenant(fn (): Instrument => Instrument::factory()->recycle($this->organization)->create(['class_id' => $this->class->id]));

        $this->assertNull($this->distribution($instrument));
    }

    #[Test]
    public function a_snapshot_in_an_old_format_without_answers_is_skipped_without_breaking(): void
    {
        $instrument = $this->imported();
        $this->editSnapshot($instrument, function (array $snapshot): array {
            $snapshot['results'] = array_map(function (array $result): array {
                unset($result['raw_response']);

                return $result;
            }, $snapshot['results']);

            return $snapshot;
        });

        $this->assertNull($this->distribution($instrument));

        $this->editSnapshot($instrument, fn (array $snapshot): array => ['source' => 'plickers']);
        $this->assertNull($this->distribution($instrument));
    }

    #[Test]
    public function a_mark_changed_by_hand_after_the_import_adds_a_neutral_note_and_keeps_the_file_answers(): void
    {
        $instrument = $this->imported();

        $this->inTenant(function () use ($instrument): void {
            StudentItemScore::query()
                ->where('instrument_id', $instrument->id)
                ->where('enrollment_id', $this->enrollments['student:2']->id)
                ->update(['points_earned' => '1']);
        });

        $distribution = $this->distribution($instrument);

        $this->assertSame(['As notas foram alteradas depois da importação; a distribuição mostra as respostas do ficheiro.'], $distribution['notes']);
        $this->assertSame([2], array_column($this->byCode($distribution)['A']['options'], 'count'));
    }

    #[Test]
    public function a_changed_quota_or_a_removed_question_says_so_and_never_hides_the_block(): void
    {
        $instrument = $this->imported();

        $this->inTenant(fn () => $instrument->items()->where('code', 'B')->update(['points_possible' => 5]));
        $distribution = $this->distribution($instrument);

        $this->assertStringContainsString('cotações foram alteradas', $distribution['notes'][0]);
        $this->assertCount(3, $distribution['questions']);

        $this->inTenant(function () use ($instrument): void {
            $removed = $instrument->items()->where('code', 'C')->firstOrFail();
            StudentItemScore::query()->where('instrument_item_id', $removed->id)->delete();
            $removed->delete();
        });
        $distribution = $this->distribution($instrument);

        $this->assertStringContainsString('questões ou as cotações foram alteradas', $distribution['notes'][0]);
        $this->assertSame(['A', 'B'], array_column($distribution['questions'], 'code'));
    }

    #[Test]
    public function an_import_associated_to_an_existing_instrument_links_through_the_mapping(): void
    {
        $instrument = $this->imported();
        $itemIds = $this->inTenant(fn () => $instrument->items()->orderBy('sequence')->pluck('id')->all());

        $associate = $this->mapping([
            'mode' => ImportMapping::MODE_ASSOCIATE,
            'instrumentId' => $instrument->id,
            'items' => ['item:6' => $itemIds[2], 'item:7' => $itemIds[1], 'item:8' => $itemIds[0]],
        ]);
        $this->inTenant(fn () => app(ImportCorrectionGrid::class)->confirm($this->makeImport($associate), $this->teacher));

        $distribution = $this->distribution($instrument);

        // The latest confirmed import wins: its first question went to the instrument's third.
        $this->assertSame(['A', 'B', 'C'], array_column($distribution['questions'], 'code'));
        $this->assertSame('A', $distribution['questions'][2]['correct']);
        $this->assertSame('C', $distribution['questions'][0]['correct']);
    }

    #[Test]
    public function another_organizations_import_is_never_read(): void
    {
        $instrument = $this->imported();

        $otherUser = User::factory()->create();
        $otherOrganization = $otherUser->personalOrganization();

        $this->assertNull($this->distribution($instrument, $otherOrganization));

        // The same data seen from the owning tenant is there.
        $this->assertNotNull($this->distribution($instrument));
    }

    #[Test]
    public function the_results_page_carries_the_block_and_another_users_cannot_open_it(): void
    {
        $instrument = $this->imported();

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/resultados")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('instruments/Results')
                ->where('item_analysis.plickers.in_file', 3)
                ->where('item_analysis.plickers.not_in_file', 1)
                ->has('item_analysis.plickers.questions', 3));

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get("/instruments/{$instrument->ulid}/resultados")->assertNotFound();
    }

    #[Test]
    public function the_results_page_has_no_plickers_key_without_an_import(): void
    {
        $instrument = $this->inTenant(fn (): Instrument => Instrument::factory()->recycle($this->organization)->create(['class_id' => $this->class->id, 'status' => 'in_correction']));

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/resultados")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->missing('item_analysis.plickers'));
    }
}

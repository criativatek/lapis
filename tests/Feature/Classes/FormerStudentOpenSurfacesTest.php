<?php

namespace Tests\Feature\Classes;

use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentStudentComment;
use App\Models\InterimAssessment;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E09 — what must STAY OPEN for a student who no longer attends and has no
 * authorization of any kind: the classification decision, the private comment
 * on an instrument, the interim assessment and the Pauta. They conclude the
 * assessment of the period the student attended (E08 consolidation, rectification
 * and audit are untouched), so nothing here is guarded.
 *
 * And none of those requests may be a way round the score rule: the table of
 * scores is byte-for-byte the same after each of them.
 */
class FormerStudentOpenSurfacesTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Enrollment $former;

    private string $classUlid;

    private string $periodUlid;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio acerta-se ANTES de criar os dados (senão ficam no futuro do relógio do teste).
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['name' => 'Ana Martins', 'email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->teacher->personalOrganization()->id],
            ['plan_id' => Plan::where('key', 'pro')->firstOrFail()->id, 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        app(Entitlements::class)->flush();

        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            app(ProposeClassifications::class)->forPeriod($class, $period);

            // Left, no exit date, no authorization: scores for this student are refused.
            $this->former = $class->enrollments()->orderBy('class_number')->firstOrFail();
            $this->former->forceFill(['status' => 'left', 'status_reason' => 'moved_class', 'left_on' => null])->save();

            $this->classUlid = $class->ulid;
            $this->periodUlid = $period->ulid;
        });
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    /** The scores exactly as stored: any write, even a no-op rewrite of a version, shows. */
    private function scoresSnapshot(): string
    {
        return (string) json_encode(DB::table('student_item_scores')->orderBy('id')->get());
    }

    #[Test]
    public function the_baseline_scores_of_this_student_really_are_refused(): void
    {
        $before = $this->scoresSnapshot();

        $this->asTenant(function (): void {
            $instrument = Instrument::where('class_id', SchoolClass::where('ulid', $this->classUlid)->firstOrFail()->id)->firstOrFail();
            $item = $instrument->items()->firstOrFail();

            $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/scores", ['cells' => [[
                'enrollment_id' => $this->former->id,
                'instrument_item_id' => $item->id,
                'result_state' => 'assessed',
                'lock_version' => 0,
                'points_earned' => 1,
            ]]])->assertSessionHasErrors('cells');
        });

        $this->assertSame($before, $this->scoresSnapshot());
    }

    #[Test]
    public function an_individual_classification_decision_still_succeeds_and_touches_no_score(): void
    {
        $before = $this->scoresSnapshot();

        $classificationUlid = $this->asTenant(fn (): string => Classification::where('enrollment_id', $this->former->id)
            ->where('academic_period_id', SchoolClass::where('ulid', $this->classUlid)->firstOrFail()->academicYear->periods()->where('sequence', 1)->firstOrFail()->id)
            ->where('scope', ClassificationScope::Period)
            ->firstOrFail()->ulid);

        $this->actingAs($this->teacher)
            ->post("/classes/{$this->classUlid}/classifications/{$this->periodUlid}/{$this->former->ulid}/decide", [])
            ->assertSessionHasNoErrors();

        $this->asTenant(fn () => $this->assertSame(
            ClassificationStatus::Confirmed,
            Classification::where('ulid', $classificationUlid)->firstOrFail()->status,
        ));
        $this->assertSame($before, $this->scoresSnapshot());
    }

    #[Test]
    public function the_private_comment_on_an_instrument_still_saves_and_touches_no_score(): void
    {
        $before = $this->scoresSnapshot();

        $instrumentUlid = $this->asTenant(fn (): string => Instrument::where('class_id', SchoolClass::where('ulid', $this->classUlid)->firstOrFail()->id)->firstOrFail()->ulid);

        $this->actingAs($this->teacher)
            ->put("/instruments/{$instrumentUlid}/students/{$this->former->ulid}/comment", ['body' => 'Entregou a prova em branco.', 'lock_version' => 0])
            ->assertSessionHasNoErrors();

        $this->asTenant(fn () => $this->assertSame(1, InstrumentStudentComment::where('enrollment_id', $this->former->id)->count()));
        $this->assertSame($before, $this->scoresSnapshot());
    }

    #[Test]
    public function an_interim_assessment_and_the_pauta_still_save_and_touch_no_score(): void
    {
        $before = $this->scoresSnapshot();

        $this->actingAs($this->teacher)
            ->post("/classes/{$this->classUlid}/avaliacoes-intercalares", [
                'academic_period_id' => $this->asTenant(fn (): int => SchoolClass::where('ulid', $this->classUlid)->firstOrFail()->academicYear->periods()->where('sequence', 1)->firstOrFail()->id),
                'reference_date' => '2026-11-15',
                'name' => 'Avaliação intercalar de novembro',
            ])
            ->assertSessionHasNoErrors();

        $this->asTenant(fn () => $this->assertSame(1, InterimAssessment::count()));

        $this->actingAs($this->teacher)
            ->post("/classes/{$this->classUlid}/pauta-avaliacao/{$this->periodUlid}/guardar", [
                'moment_label' => 'Pauta de dezembro', 'effective_at' => '2026-12-15', 'scope' => ClassificationScope::Period->value,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame($before, $this->scoresSnapshot());
    }
}

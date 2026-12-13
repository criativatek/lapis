<?php

namespace Tests\Feature\Reports;

use App\Models\Intervention;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Reporting\CreateReport;
use App\Services\Reporting\FinalizeReport;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contributo 3 (2026-12-13) muda como as medidas se DESIGNAM no ecrã (grupo,
 * designação legal, referência). Um relatório finalizado não lê nada disto outra vez:
 * o documento ficou congelado quando foi assinado, e continua byte a byte igual depois
 * de as medidas da turma serem lidas pela nova apresentação.
 */
class FinalizedReportMeasureLabelsTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio primeiro, depois os dados.
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00'));
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->seed(EntitlementsSeeder::class);
        $this->organization = $this->teacher->personalOrganization();

        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->id],
            [
                'plan_id' => Plan::where('key', 'pro')->firstOrFail()->id,
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );

        app(Entitlements::class)->flush();
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    #[Test]
    public function a_finalized_report_is_unchanged_by_the_new_measure_designations(): void
    {
        $class = $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
        $enrollment = $this->asTenant(fn () => $class->enrollments()->orderBy('class_number')->firstOrFail());

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/interventions", [
            'target_type' => 'student',
            'enrollment_ids' => [$enrollment->id],
            'intervention_types' => ['separate_room_assessment', 'measure:subject_by_subject_year_attendance'],
            'domain_relation' => 'none',
            'started_on' => '2026-12-01',
            'available_for_reports' => true,
        ])->assertRedirect();
        $this->assertSame(2, $this->asTenant(fn (): int => Intervention::count()));

        $report = $this->asTenant(function () use ($class): Report {
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            $draft = app(CreateReport::class)->forClass(class: $class, author: $this->teacher, period: $period);

            return app(FinalizeReport::class)->finalize($draft, $this->teacher);
        });

        $frozen = $report->document;
        $this->assertNotNull($frozen);

        // A página das Estratégias e Medidas lê as medidas pela nova apresentação…
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/interventions")->assertOk();

        // …e o relatório finalizado continua exatamente o que foi assinado.
        $after = $this->asTenant(fn () => $report->fresh());
        $this->assertSameJsonPayload($frozen, $after->document);
        $this->assertTrue($after->isIntact());
    }
}

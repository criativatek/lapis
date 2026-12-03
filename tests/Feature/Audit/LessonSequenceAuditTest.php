<?php

namespace Tests\Feature\Audit;

use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\LessonSequence;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\TestCase;

/**
 * Eliminar uma planificação deixa rasto (`lesson_sequence.deleted`), sem o título.
 */
class LessonSequenceAuditTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase;

    private Organization $organization;

    private User $teacher;

    private LessonSequence $sequence;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();

        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'plan_id' => Plan::query()->where('key', 'pro')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();

        $this->sequence = app(CurrentOrganization::class)->runFor($this->organization, function (): LessonSequence {
            $sequence = LessonSequence::create([
                'user_id' => $this->teacher->id,
                'subject_id' => Subject::factory()->recycle($this->organization)->create()->id,
                'academic_year_id' => AcademicYear::factory()->recycle($this->organization)->create()->id,
                'grade_level' => null,
                'name' => 'Título confidencial da sequência',
            ]);

            foreach (['Primeira.', 'Segunda.', 'Terceira.'] as $index => $summary) {
                $sequence->items()->create(['position' => $index + 1, 'summary' => $summary]);
            }

            return $sequence;
        });
    }

    private function as(User $user): self
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->organization->id]);
    }

    #[Test]
    public function deleting_a_sequence_records_one_event_with_the_item_count_and_no_title(): void
    {
        $this->as($this->teacher)->delete("/lessons/sequences/{$this->sequence->ulid}")->assertRedirect();

        $this->assertDatabaseCount('lesson_sequences', 0);

        $row = $this->auditEvent('lesson_sequence.deleted');

        $this->assertSame($this->teacher->getKey(), $row->causer_id);
        $this->assertSame($this->organization->getKey(), $row->organization_id);
        $this->assertSame('LessonSequence', $row->subject_type);
        $this->assertSame($this->sequence->ulid, $row->subject_ulid);
        $this->assertSame(['items_count' => 3], $row->properties);
        $this->assertAuditRowHasNone($row, ['confidencial', 'Primeira', 'Título']);
    }

    #[Test]
    public function a_refused_delete_records_nothing(): void
    {
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);

        $this->as($colleague)->delete("/lessons/sequences/{$this->sequence->ulid}")->assertForbidden();

        $this->as($this->teacher)
            ->withSession(['impersonator_id' => 999])
            ->delete("/lessons/sequences/{$this->sequence->ulid}")
            ->assertForbidden();

        $this->assertDatabaseCount('lesson_sequences', 1);
        $this->assertNoAuditEvent('lesson_sequence.deleted');
    }

    #[Test]
    public function the_event_stays_in_the_owning_organization(): void
    {
        $this->as($this->teacher)->delete("/lessons/sequences/{$this->sequence->ulid}")->assertRedirect();

        $other = User::factory()->create();
        $seen = app(CurrentOrganization::class)->runFor(
            $other->personalOrganization(),
            fn () => AuditEvent::where('event', 'lesson_sequence.deleted')->count(),
        );

        $this->assertSame(0, $seen);
    }
}

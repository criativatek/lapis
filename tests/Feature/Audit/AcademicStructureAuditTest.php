<?php

namespace Tests\Feature\Audit;

use App\Models\AcademicCalendarException;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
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
 * A estrutura do ano letivo deixa rasto: o ano, as exceções do calendário, os
 * feriados acrescentados em lote e a importação do calendário da escola.
 *
 * Datas fixas dentro do ano de teste (2026/2027), nunca relativas a «hoje».
 */
class AcademicStructureAuditTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase;

    private User $owner;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->organization = $this->owner->personalOrganization();

        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'plan_id' => Plan::query()->where('key', 'pro')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();
    }

    /** @return array<string, mixed> */
    private function yearPayload(array $overrides = []): array
    {
        return array_merge([
            'label' => '2026/2027',
            'starts_on' => '2026-09-01',
            'ends_on' => '2027-08-31',
            'status' => 'draft',
            'country_code' => 'PT',
            'region_code' => null,
            'periods' => [
                ['label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2027-01-29'],
                ['label' => '2.º Semestre', 'kind' => 'semester', 'sequence' => 2, 'starts_on' => '2027-02-01', 'ends_on' => '2027-06-16'],
            ],
        ], $overrides);
    }

    private function createYear(): AcademicYear
    {
        $this->actingAs($this->owner)->post('/academic-years', $this->yearPayload())->assertSessionHasNoErrors();

        return AcademicYear::firstOrFail();
    }

    private function tenantSession(AcademicYear $year): array
    {
        return ['organization_id' => $this->organization->id, 'academic_year_id' => $year->id];
    }

    // ------------------------------------------------------------- o ano

    #[Test]
    public function creating_updating_and_deleting_a_year_records_one_event_each(): void
    {
        $year = $this->createYear();

        $created = $this->auditEvent('academic_year.created');
        $this->assertSame($this->owner->getKey(), $created->causer_id);
        $this->assertSame($this->organization->getKey(), $created->organization_id);
        $this->assertSame('AcademicYear', $created->subject_type);
        $this->assertSame($year->ulid, $created->subject_ulid);
        $this->assertSame(self::sortedKeys(['periods_count' => 2, 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31']), self::sortedKeys($created->properties));

        $existing = $year->periods()->orderBy('sequence')->get();
        $this->actingAs($this->owner)->put("/academic-years/{$year->ulid}", $this->yearPayload([
            'ends_on' => '2027-09-15',
            'periods' => [
                ['ulid' => $existing[0]->ulid, 'label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2027-01-29'],
            ],
        ]))->assertSessionHasNoErrors();

        $updated = $this->auditEvent('academic_year.updated');
        $this->assertSame(self::sortedKeys(['periods_count' => 1, 'starts_on' => '2026-09-01', 'ends_on' => '2027-09-15']), self::sortedKeys($updated->properties));

        $this->actingAs($this->owner)->delete("/academic-years/{$year->ulid}")->assertRedirect();

        $deleted = $this->auditEvent('academic_year.deleted');
        $this->assertSame($year->ulid, $deleted->subject_ulid);
        $this->assertSame(1, $deleted->properties['periods_count']);

        $this->assertCount(1, $this->auditEvents('academic_year.created'));
        $this->assertCount(1, $this->auditEvents('academic_year.updated'));
    }

    #[Test]
    public function a_refused_year_operation_records_nothing(): void
    {
        $year = $this->createYear();
        AuditEvent::withoutGlobalScope('organization')->where('event', 'academic_year.created')->delete();

        $stranger = User::factory()->create();

        $this->actingAs($stranger)->put("/academic-years/{$year->ulid}", $this->yearPayload())->assertNotFound();
        $this->actingAs($stranger)->delete("/academic-years/{$year->ulid}")->assertNotFound();
        // Validação falhada (sem períodos).
        $this->actingAs($this->owner)->put("/academic-years/{$year->ulid}", $this->yearPayload(['periods' => []]))->assertSessionHasErrors();

        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'like', 'academic_year.%')->count());
    }

    // ----------------------------------------------------- as exceções

    #[Test]
    public function exception_writes_are_audited_without_the_free_text(): void
    {
        $year = $this->createYear();

        $this->actingAs($this->owner)->post("/academic-years/{$year->ulid}/exceptions", [
            'type' => 'holiday', 'title' => 'Título privado do feriado', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-05', 'note' => 'Nota privada.',
        ])->assertSessionHasNoErrors();

        $exception = AcademicCalendarException::firstOrFail();
        $created = $this->auditEvent('academic_calendar_exception.created');
        $this->assertSame($this->owner->getKey(), $created->causer_id);
        $this->assertSame($exception->ulid, $created->subject_ulid);
        $this->assertSame(self::sortedKeys(['academic_year_id' => $year->id, 'type' => 'holiday', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-05']), self::sortedKeys($created->properties));
        $this->assertAuditRowHasNone($created, ['privado', 'Nota']);

        $this->actingAs($this->owner)->put("/academic-years/{$year->ulid}/exceptions/{$exception->ulid}", [
            'type' => 'school_break', 'title' => 'Outro título', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-07', 'note' => null,
        ])->assertSessionHasNoErrors();

        $updated = $this->auditEvent('academic_calendar_exception.updated');
        $this->assertSame('school_break', $updated->properties['type']);
        $this->assertSame('2026-10-07', $updated->properties['ends_on']);

        $this->actingAs($this->owner)->delete("/academic-years/{$year->ulid}/exceptions/{$exception->ulid}")->assertRedirect();

        $deleted = $this->auditEvent('academic_calendar_exception.deleted');
        $this->assertSame($exception->ulid, $deleted->subject_ulid);
        $this->assertDatabaseCount('academic_calendar_exceptions', 0);
    }

    #[Test]
    public function a_refused_exception_write_records_nothing(): void
    {
        $year = $this->createYear();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->post("/academic-years/{$year->ulid}/exceptions", [
            'type' => 'holiday', 'title' => 'X', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-05',
        ])->assertNotFound();
        $this->actingAs($this->owner)->post("/academic-years/{$year->ulid}/exceptions", [
            'type' => 'holiday', 'title' => '', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-05',
        ])->assertSessionHasErrors('title');

        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'like', 'academic_calendar_exception.%')->count());
    }

    // ------------------------------------------------ feriados em lote

    #[Test]
    public function adding_holidays_records_one_aggregate_event_and_repeating_records_none(): void
    {
        $year = $this->createYear();
        $dates = ['2026-10-05', '2026-12-25', '2027-01-01'];

        $this->actingAs($this->owner)->post("/academic-years/{$year->ulid}/holiday-suggestions", ['dates' => $dates])->assertSessionHasNoErrors();

        $row = $this->auditEvent('academic_calendar.holidays_added');
        $this->assertSame(['created_count' => 3], $row->properties);
        $this->assertSame($year->ulid, $row->subject_ulid);
        $this->assertSame($this->organization->getKey(), $row->organization_id);
        $this->assertNoAuditEvent('academic_calendar_exception.created');

        // Já existem: não cria nada, não grava nada.
        $this->actingAs($this->owner)->post("/academic-years/{$year->ulid}/holiday-suggestions", ['dates' => $dates])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->auditEvents('academic_calendar.holidays_added'));

        // Data fora da lista: recusada, nada novo.
        $this->actingAs($this->owner)->post("/academic-years/{$year->ulid}/holiday-suggestions", ['dates' => ['2026-10-06']])->assertSessionHasErrors('dates');
        $this->assertCount(1, $this->auditEvents('academic_calendar.holidays_added'));
    }

    // ------------------------------------------------- importação

    /** @return array<string, mixed> */
    private function importPayload(AcademicYear $year, bool $include = true): array
    {
        return [
            'academic_year_ulid' => $year->ulid,
            'exceptions' => [
                ['include' => $include, 'type' => 'holiday', 'title' => 'Feriado importado', 'starts_on' => '2026-10-05', 'ends_on' => '2026-10-05', 'note' => null],
                ['include' => $include, 'type' => 'school_break', 'title' => 'Interrupção importada', 'starts_on' => '2026-12-21', 'ends_on' => '2027-01-02', 'note' => null],
            ],
        ];
    }

    #[Test]
    public function a_confirmed_import_records_one_aggregate_event_with_counts_only(): void
    {
        $year = $this->createYear();

        $this->actingAs($this->owner)->withSession($this->tenantSession($year))
            ->post('/academic-calendar-imports/confirm', $this->importPayload($year))
            ->assertRedirect('/calendar');

        $row = $this->auditEvent('academic_calendar.imported');
        $this->assertSame($this->owner->getKey(), $row->causer_id);
        $this->assertSame($year->ulid, $row->subject_ulid);
        $this->assertSame(2, $row->properties['exceptions_created']);
        $this->assertSame(0, $row->properties['periods_created']);
        $this->assertAuditRowHasNone($row, ['Feriado importado', 'Interrupção importada']);
        $this->assertNoAuditEvent('academic_calendar_exception.created');
    }

    #[Test]
    public function an_import_that_writes_nothing_or_is_repeated_records_nothing_more(): void
    {
        $year = $this->createYear();
        $session = $this->tenantSession($year);

        // Nada marcado: não escreve, não grava.
        $this->actingAs($this->owner)->withSession($session)
            ->post('/academic-calendar-imports/confirm', $this->importPayload($year, include: false))->assertRedirect('/calendar');
        $this->assertNoAuditEvent('academic_calendar.imported');

        $this->actingAs($this->owner)->withSession($session)
            ->post('/academic-calendar-imports/confirm', $this->importPayload($year))->assertRedirect('/calendar');
        // Repetida: tudo «já existe», nada escrito.
        $this->actingAs($this->owner)->withSession($session)
            ->post('/academic-calendar-imports/confirm', $this->importPayload($year))->assertRedirect('/calendar');

        $this->assertCount(1, $this->auditEvents('academic_calendar.imported'));
    }

    #[Test]
    public function the_events_are_invisible_to_another_organization(): void
    {
        $this->createYear();

        $other = User::factory()->create();
        $seen = app(CurrentOrganization::class)->runFor(
            $other->personalOrganization(),
            fn () => AuditEvent::where('event', 'like', 'academic_%')->count(),
        );

        $this->assertSame(0, $seen);
    }

    /**
     * O MySQL devolve as chaves de um JSON noutra ordem; o conteúdo e os tipos
     * comparam-se à mesma, a ordem das chaves não é parte do contrato.
     *
     * @param  array<string, mixed>|null  $properties
     * @return array<string, mixed>
     */
    private static function sortedKeys(?array $properties): array
    {
        $properties ??= [];
        ksort($properties);

        return $properties;
    }
}

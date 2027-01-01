<?php

namespace Tests\Feature\Audit;

use App\Actions\Usage\SetUsageOptOut;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\Feature\Usage\Insights\InsightsTestCase;

/**
 * O acesso ao painel de métricas, a autorização de o ver (consola) e a oposição à
 * recolha deixam rasto minimizado. O relógio é o de InsightsTestCase (fixo antes
 * de criar dados).
 */
class UsageInsightsAuditTest extends InsightsTestCase
{
    use ReadsAuditTrail;

    // ------------------------------------------------------------ o painel

    #[Test]
    public function viewing_the_overview_records_one_platform_event_inside_the_window(): void
    {
        $this->visit('admin.usage.overview')->assertOk();
        $this->visit('admin.usage.overview', ['period' => '7'])->assertOk();
        $this->visit('admin.usage.overview')->assertOk();

        $row = $this->auditEvent('admin.usage_insights_viewed');

        $this->assertNull($row->organization_id);
        $this->assertSame($this->operator->getKey(), $row->causer_id);
        $this->assertSame(['view' => 'overview'], $row->properties);
        // Nada sobre os filtros nem sobre o que foi visto.
        $this->assertAuditRowHasNone($row, ['period=7', 'period']);
    }

    #[Test]
    public function the_same_view_is_recorded_again_after_the_window(): void
    {
        $this->visit('admin.usage.overview')->assertOk();

        $this->travelTo(Carbon::parse(self::TODAY.' 10:29:00', 'Europe/Lisbon'));
        $this->visit('admin.usage.overview')->assertOk();
        $this->assertCount(1, $this->auditEvents('admin.usage_insights_viewed'));

        $this->travelTo(Carbon::parse(self::TODAY.' 10:31:00', 'Europe/Lisbon'));
        $this->visit('admin.usage.overview')->assertOk();
        $this->assertCount(2, $this->auditEvents('admin.usage_insights_viewed'));
    }

    #[Test]
    public function each_view_and_each_target_has_its_own_window_and_the_card_names_the_target(): void
    {
        $teacher = $this->person('Professora Alvo');
        $other = $this->person('Professora Outra');
        $state = $this->state($teacher);
        $otherState = $this->state($other);

        $this->visit('admin.usage.overview')->assertOk();
        $this->visit('admin.usage.users.index')->assertOk();
        $this->visit('admin.usage.users.show', parameters: ['usageUser' => $state])->assertOk();
        $this->visit('admin.usage.users.show', parameters: ['usageUser' => $state])->assertOk();
        $this->visit('admin.usage.users.show', parameters: ['usageUser' => $otherState])->assertOk();

        $rows = $this->auditEvents('admin.usage_insights_viewed');
        $this->assertCount(4, $rows);
        $this->assertSame(['overview', 'accounts', 'account', 'account'], $rows->map(fn ($r) => $r->properties['view'])->all());
        $this->assertSame($teacher->getKey(), $rows[2]->properties['target_user_id']);
        $this->assertSame($other->getKey(), $rows[3]->properties['target_user_id']);
        $this->assertArrayNotHasKey('target_user_id', $rows[0]->properties);
        $this->assertAuditRowHasNone($rows[2], ['Professora Alvo', '@exemplo.pt']);
    }

    #[Test]
    public function another_admin_has_a_separate_window(): void
    {
        $second = $this->platformAdmin(usageInsights: true, name: 'Segunda');

        $this->visit('admin.usage.overview')->assertOk();
        $this->visit('admin.usage.overview', as: $second)->assertOk();

        $rows = $this->auditEvents('admin.usage_insights_viewed');
        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing([$this->operator->getKey(), $second->getKey()], $rows->pluck('causer_id')->all());
    }

    #[Test]
    public function a_refused_visit_or_a_failed_validation_records_nothing(): void
    {
        $withoutAuthorisation = $this->platformAdmin(usageInsights: false, name: 'Sem autorização');
        $teacher = $this->person('Professora');

        $this->visit('admin.usage.overview', as: $withoutAuthorisation)->assertForbidden();
        $this->visit('admin.usage.users.index', as: $teacher)->assertForbidden();
        $this->visit('admin.usage.overview', ['period' => 'inválido'])->assertSessionHasErrors();

        $this->assertNoAuditEvent('admin.usage_insights_viewed');
    }

    // --------------------------------------------- a consola (autorização)

    #[Test]
    public function the_console_records_a_grant_and_a_revoke_only_when_the_value_changes(): void
    {
        $admin = $this->platformAdmin(usageInsights: false, name: 'Candidata');

        $this->artisan('lapis:grant-usage-insights', ['email' => $admin->email])->assertSuccessful();
        $this->artisan('lapis:grant-usage-insights', ['email' => $admin->email])->assertSuccessful();

        $granted = $this->auditEvent('admin.usage_insights_granted');
        $this->assertNull($granted->organization_id);
        $this->assertNull($granted->causer_id);
        $this->assertSame(self::sortedKeys(['target_user_id' => $admin->getKey(), 'via' => 'console']), self::sortedKeys($granted->properties));

        $this->artisan('lapis:grant-usage-insights', ['email' => $admin->email, '--revoke' => true])->assertSuccessful();
        $this->artisan('lapis:grant-usage-insights', ['email' => $admin->email, '--revoke' => true])->assertSuccessful();

        $this->assertCount(1, $this->auditEvents('admin.usage_insights_revoked'));
        $this->assertCount(1, $this->auditEvents('admin.usage_insights_granted'));
    }

    #[Test]
    public function a_refused_console_grant_records_nothing(): void
    {
        $teacher = $this->person('Professora');

        $this->artisan('lapis:grant-usage-insights', ['email' => $teacher->email])->assertFailed();

        $this->assertNoAuditEvent('admin.usage_insights_granted');
    }

    // ---------------------------------------------------------- a oposição

    private function optOut(User $user, bool $value): void
    {
        $this->actingAs($user)
            ->withSession(['organization_id' => $user->personalOrganization()->id])
            ->put('/settings/usage-metrics', ['opted_out' => $value])
            ->assertRedirect();
    }

    #[Test]
    public function opting_out_and_back_in_records_one_event_each_in_the_personal_organization(): void
    {
        $teacher = $this->person('Professora Oposição');

        $this->optOut($teacher, true);

        $out = $this->auditEvent('privacy.usage_metrics_opted_out');
        $this->assertSame($teacher->getKey(), $out->causer_id);
        $this->assertSame($teacher->personalOrganization()->getKey(), $out->organization_id);
        // `platform_actor`: a oposição é um ato do próprio, e fica gravado que o é.
        $this->assertSame(['metrics_erased' => true, 'platform_actor' => false], $out->properties);
        $this->assertAuditRowHasNone($out, ['Oposição', '@exemplo.pt']);

        $this->optOut($teacher, false);

        $back = $this->auditEvent('privacy.usage_metrics_opt_out_withdrawn');
        $this->assertSame($teacher->getKey(), $back->causer_id);
        $this->assertSame($teacher->personalOrganization()->getKey(), $back->organization_id);
        $this->assertSame(['platform_actor' => false], $back->properties);
    }

    #[Test]
    public function a_repeated_opposition_records_nothing_more(): void
    {
        $teacher = $this->person('Professora');

        $this->optOut($teacher, true);
        $this->optOut($teacher, true);
        // Retirar sem estar oposto também não muda nada.
        $other = $this->person('Professora Outra');
        $this->optOut($other, false);

        $this->assertCount(1, $this->auditEvents('privacy.usage_metrics_opted_out'));
        $this->assertNoAuditEvent('privacy.usage_metrics_opt_out_withdrawn');
    }

    #[Test]
    public function the_event_never_lands_in_the_institutional_organization_the_person_is_working_in(): void
    {
        $teacher = $this->person('Professora');
        $school = Organization::factory()->create(['type' => OrganizationType::Institutional]);
        $school->members()->attach($teacher, ['joined_at' => now()]);

        $this->actingAs($teacher)
            ->withSession(['organization_id' => $school->id])
            ->put('/settings/usage-metrics', ['opted_out' => true])
            ->assertRedirect();

        $row = $this->auditEvent('privacy.usage_metrics_opted_out');
        $this->assertSame($teacher->personalOrganization()->getKey(), $row->organization_id);
        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('organization_id', $school->id)->count());
    }

    #[Test]
    public function without_a_personal_organization_the_event_goes_to_the_platform_with_the_person_as_causer(): void
    {
        $teacher = $this->person('Professora');
        Organization::query()->whereKey($teacher->personalOrganization()->id)->update(['type' => OrganizationType::Institutional]);
        $this->assertNull($teacher->refresh()->personalOrganization());

        app(SetUsageOptOut::class)->optOut($teacher);

        $row = $this->auditEvent('privacy.usage_metrics_opted_out');
        $this->assertNull($row->organization_id);
        $this->assertSame($teacher->getKey(), $row->causer_id);
    }

    #[Test]
    public function an_objection_executed_on_the_server_is_not_attributed_to_the_person(): void
    {
        $teacher = $this->person('Professora');

        $this->artisan('lapis:usage-opt-out', ['email' => $teacher->email])->assertSuccessful();
        $this->artisan('lapis:usage-opt-out', ['email' => $teacher->email])->assertSuccessful();

        $out = $this->auditEvent('privacy.usage_metrics_opted_out');
        $this->assertNull($out->causer_id, 'Quem executou foi o operador, na consola: não se atribui à pessoa.');
        $this->assertSame($teacher->personalOrganization()->getKey(), $out->organization_id);
        $this->assertSame('console', $out->properties['via']);
        $this->assertAuditRowHasNone($out, [$teacher->email, $teacher->name]);

        $this->artisan('lapis:usage-opt-out', ['email' => $teacher->email, '--undo' => true])->assertSuccessful();

        $back = $this->auditEvent('privacy.usage_metrics_opt_out_withdrawn');
        $this->assertNull($back->causer_id);
        $this->assertSame('console', $back->properties['via']);
    }

    #[Test]
    public function the_dismissal_of_the_privacy_notice_is_not_a_preference_and_records_nothing(): void
    {
        $teacher = $this->person('Professora');

        $this->actingAs($teacher)
            ->withSession(['organization_id' => $teacher->personalOrganization()->id])
            ->post('/avisos/privacidade')
            ->assertRedirect();

        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'like', 'privacy.%')->count());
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

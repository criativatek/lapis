<?php

namespace Tests\Feature\TeachingLevels;

use App\Actions\Entitlements\RevokeCapabilityGrant;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationType;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\ExperimentalPeriod;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

class SelfActivationTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private function account(bool $enabled = true, ?string $until = '2027-08-31'): void
    {
        config([
            'lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => $enabled,
            'lapis.higher_education.experimental_until' => $until,
        ]);
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictícia Autónoma');
        $this->teacher->forceFill(['teaching_levels' => TeachingLevels::Higher])->save();
        $this->actAs($this->teacher, $this->organization);
    }

    private function hasAccess(): bool
    {
        app(Entitlements::class)->flush();

        return app(Entitlements::class)->allowsFor($this->organization, 'higher_education');
    }

    private function grants(): int
    {
        return CapabilityGrant::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())->count();
    }

    private function events(string $event): int
    {
        return AuditEvent::query()->withoutGlobalScopes()
            ->where('organization_id', $this->organization->getKey())->where('event', $event)->count();
    }

    public function test_with_the_key_off_there_is_no_activation(): void
    {
        $this->account(enabled: false);

        $this->get('/ensino-superior/ativar')->assertNotFound();
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertNotFound();
        $this->assertSame(0, $this->grants());
    }

    public function test_without_an_official_end_date_nobody_activates(): void
    {
        foreach ([null, '', '31/08/2027', '2020-01-01', '2027-02-31'] as $until) {
            config(['lapis.higher_education.experimental_until' => $until]);
            $this->assertNull(ExperimentalPeriod::endsAt('Europe/Lisbon'), (string) $until);
        }

        $this->account(until: null);
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->grants());
    }

    public function test_a_personal_account_accepts_the_conditions_and_is_activated_until_the_official_date(): void
    {
        $this->account();

        $this->get('/ensino-superior/ativar')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/ActivateHigherEducation')->where('conditions.items.1.body', '(prevista até 31/08/2027). Não há cobrança automática no fim.'));
        $this->post('/ensino-superior/ativar', [])->assertSessionHasErrors('accept');
        // Aceitar uma versão que já não é a atual não ativa nada.
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => 'anterior'])->assertSessionHasErrors('accept');
        $this->assertFalse($this->hasAccess());

        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertRedirect(route('higher-education.index'));

        $this->assertTrue($this->hasAccess());
        $grant = CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->getKey())->sole();
        $this->assertSame('2027-08-31', $grant->expires_at->setTimezone($this->organization->timezone)->toDateString());
        $this->assertSame($this->teacher->getKey(), $grant->granted_by);
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'higher_education.self_activated')->sole();
        $this->assertSame($this->teacher->getKey(), $event->causer_id);
        $this->assertSame(config('higher_education_conditions.synthetic.version'), $event->properties['conditions_version']);
        // A autoativação deixa a aceitação registada como as outras: não se pede duas vezes.
        $this->assertDatabaseHas('higher_education_condition_acceptances', ['organization_id' => $this->organization->getKey(), 'user_id' => $this->teacher->getKey(), 'mode' => 'synthetic', 'version' => config('higher_education_conditions.synthetic.version')]);

        // Um segundo clique não cria outra concessão.
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertSessionHasErrors('accept');
        $this->assertSame(1, $this->grants());

        $this->get('/superior')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('higherExperiment.syntheticDataOnly', true));
    }

    public function test_in_an_institution_the_administration_decides(): void
    {
        $this->account();
        $this->organization->forceFill(['type' => OrganizationType::Institutional])->save();

        $this->get('/settings/education-levels')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('higherAccess', 'institution'));
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->grants());
    }

    public function test_a_member_who_does_not_own_the_account_cannot_activate_it(): void
    {
        $this->account();
        $guest = User::factory()->create();
        $this->organization->members()->attach($guest->id, ['joined_at' => now()]);

        $this->actAs($guest, $this->organization)->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])
            ->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->grants());
    }

    public function test_during_technical_access_nobody_accepts_for_the_teacher(): void
    {
        $this->account();

        $this->withSession(['impersonator_id' => User::factory()->create()->id])
            ->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertStatus(403);
        $this->assertSame(0, $this->grants());
    }

    public function test_a_later_official_date_extends_the_activation_but_never_a_revoked_one(): void
    {
        $this->account();
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')]);

        $this->artisan('lapis:higher-education-extend')->assertSuccessful();
        $this->assertSame(1, $this->grants());

        config(['lapis.higher_education.experimental_until' => '2028-01-31']);
        $this->artisan('lapis:higher-education-extend')->assertSuccessful();
        $this->artisan('lapis:higher-education-extend')->assertSuccessful();
        $this->assertSame(2, $this->grants());
        $this->assertSame(1, $this->events('higher_education.experiment_extended'));

        CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->getKey())
            ->get()->each(fn (CapabilityGrant $grant) => $grant->forceFill(['revoked_at' => now()])->save());
        config(['lapis.higher_education.experimental_until' => '2028-12-31']);
        $this->artisan('lapis:higher-education-extend')->assertSuccessful();

        $this->assertSame(2, $this->grants());
        $this->assertFalse($this->hasAccess());
        $this->actAs($this->teacher, $this->organization)->get('/settings/education-levels')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('higherAccess', 'unavailable'));
    }

    public function test_the_conditions_screen_follows_the_first_choice_and_the_settings(): void
    {
        $this->account();

        $this->put('/settings/education-levels', ['teaching_levels' => 'both'])->assertRedirect(route('higher-education.activation'));
        $this->teacher->forceFill(['teaching_levels_prompt' => true])->save();
        $this->post('/primeiro-acesso/niveis', ['teaching_levels' => 'higher'])->assertRedirect(route('higher-education.activation'));
    }

    /** A concessão do ensaio passa a ser uma ativação autónoma (só essas têm o limite). */
    private function asSelfActivated(): void
    {
        CapabilityGrant::query()->withoutGlobalScope('organization')->toBase()
            ->where('organization_id', $this->heOrganization->getKey())->update(['reason' => Activation::GRANT_REASON]);
        app(Entitlements::class)->flush();
    }

    public function test_higher_students_have_their_own_experimental_limit(): void
    {
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true, 'lapis.higher_education.experimental_student_limit' => 2]);
        $this->higherUnit(2);
        $this->asSelfActivated();
        $third = fn () => $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => 'Estudante Fictício 3', 'number' => 'F03']);

        $third()->assertSessionHasErrors('limit');

        // O limite anda com a exclusão do limite do plano: desligar a chave não o retira.
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => false]);
        $third()->assertSessionHasErrors('limit');

        config(['lapis.higher_education.experimental_student_limit' => 0]);
        $third()->assertSessionHasNoErrors();
        $this->assertSame(0, app(Limits::class)->usageFor($this->heOrganization, LimitKey::ActiveStudents));
    }

    public function test_a_pasted_list_that_does_not_fit_is_said_so_in_the_preview(): void
    {
        config(['lapis.higher_education.experimental_student_limit' => 2]);
        $this->higherUnit(1);
        $this->asSelfActivated();
        $preview = fn (string $text) => $this->heAct()->postJson("/superior/unidades/{$this->heClass->ulid}/estudantes/lista/pre-visualizar", ['text' => $text]);

        $preview("Número;Nome\nF02;Ana Fictícia\nF03;Bruno Fictício")->assertOk()
            ->assertJsonPath('can_confirm', false)
            ->assertJsonPath('limit_message', fn (?string $message) => str_contains((string) $message, 'só há lugar para 1'));
        $preview("Número;Nome\nF02;Ana Fictícia")->assertOk()->assertJsonPath('can_confirm', true)->assertJsonMissingPath('limit_message');
    }

    public function test_revoking_ends_every_self_activation_in_force(): void
    {
        $this->account();
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')]);
        config(['lapis.higher_education.experimental_until' => '2028-01-31']);
        $this->artisan('lapis:higher-education-extend')->assertSuccessful();
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $newest = CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->getKey())->orderByDesc('expires_at')->firstOrFail();

        app(RevokeCapabilityGrant::class)->handle($newest, $admin);

        $this->assertFalse($this->hasAccess());
        $this->assertSame(0, CapabilityGrant::query()->withoutGlobalScope('organization')->whereNull('revoked_at')->count());
    }

    public function test_an_administration_block_leaves_no_screen_and_no_latent_grant(): void
    {
        $this->account();
        (new OrganizationModuleOverride)->forceFill([
            'organization_id' => $this->organization->getKey(),
            'module_id' => Module::query()->where('key', 'higher_education')->firstOrFail()->getKey(),
            'enabled' => false,
        ])->save();

        $this->get('/ensino-superior/ativar')->assertRedirect(route('settings.education-levels'));
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->grants());
    }

    public function test_dead_or_converted_accounts_are_not_extended(): void
    {
        $this->account();
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')]);
        config(['lapis.higher_education.experimental_until' => '2028-01-31']);

        foreach (['closure_requested_at', 'deactivated_at', 'anonymized_at'] as $column) {
            $this->teacher->forceFill([$column => now()])->save();
            $this->artisan('lapis:higher-education-extend')->assertSuccessful();
            $this->teacher->forceFill([$column => null])->save();
        }
        $this->organization->forceFill(['type' => OrganizationType::Institutional])->save();
        $this->artisan('lapis:higher-education-extend')->assertSuccessful();

        $this->assertSame(1, $this->grants());
    }

    public function test_the_safeguards_follow_the_grant_and_the_end_is_announced_and_explained(): void
    {
        $this->account(until: now()->addDays(10)->toDateString());
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')]);
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => false]);

        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.syntheticDataOnly', true)
            ->where('higherExperiment.endsOn', now()->addDays(10)->setTimezone('Europe/Lisbon')->format('d/m/Y')));

        // A chave dos dados reais não chega à ativação autónoma, que continua com dados fictícios.
        config(['lapis.higher_education.real_data_enabled' => true]);
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page->where('higherExperiment.syntheticDataOnly', true));

        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true, 'lapis.higher_education.experimental_until' => '2020-01-01']);
        $this->travel(20)->days();
        app(Entitlements::class)->flush();
        $this->get('/settings/education-levels')->assertInertia(fn (AssertableInertia $page) => $page->where('higherAccess', 'ended'));
    }

    public function test_the_dashboard_offers_activation_and_both_choose_where_to_start(): void
    {
        $this->account();
        $this->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('teachingLevels.activationAvailable', true));

        $this->teacher->forceFill(['teaching_levels' => TeachingLevels::Both])->save();
        $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')])->assertRedirect(route('teaching-levels.start'));
        $this->get('/primeiro-acesso/onde-comecar')->assertOk();
    }
}

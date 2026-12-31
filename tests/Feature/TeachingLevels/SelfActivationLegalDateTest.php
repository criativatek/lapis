<?php

namespace Tests\Feature\TeachingLevels;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Actions\Fortify\CreateNewUser;
use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\SelfService;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * A AUTOATIVAÇÃO DO ENSINO SUPERIOR SÓ ABRE COM OS TEXTOS QUE A DESCREVEM EM VIGOR.
 *
 * Ligar a chave não basta: com a data dos documentos do ensino superior futura, ou sem data, a
 * autoativação e o que dela depende (alternador, cartão, `/ensino-superior/ativar`, a preferência
 * «Níveis em que leciono») comportam-se como com a chave desligada. O acesso que a plataforma
 * concede a uma organização não depende desta data.
 */
class SelfActivationLegalDateTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private const LEGAL_DATE = '2027-01-04';

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-03 12:00:00', 'Europe/Lisbon'));
        config([
            'lapis.higher_education.self_service_enabled' => true,
            'lapis.higher_education.experimental_until' => '2027-08-31',
            'lapis.legal.higher_education_effective_from' => self::LEGAL_DATE,
        ]);
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictícia Autónoma');
        $this->teacher->forceFill(['teaching_levels' => TeachingLevels::Higher])->save();
        $this->actAs($this->teacher, $this->organization);
    }

    private function activationStatus(): string
    {
        app(Entitlements::class)->flush();

        return app(Activation::class)->status($this->organization->fresh(), $this->teacher->fresh());
    }

    private function grants(): int
    {
        return CapabilityGrant::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())->count();
    }

    private function activate(): TestResponse
    {
        return $this->post('/ensino-superior/ativar', ['accept' => true, 'version' => config('higher_education_conditions.synthetic.version')]);
    }

    #[Test]
    public function with_the_key_on_and_the_legal_date_still_ahead_there_is_no_self_activation(): void
    {
        $this->assertTrue(SelfService::switchedOn());
        $this->assertFalse(SelfService::enabled());
        $this->assertSame(Activation::UNAVAILABLE, $this->activationStatus());

        $this->get('/ensino-superior/ativar')->assertNotFound();
        $this->activate()->assertNotFound();
        $this->assertSame(0, $this->grants());

        // Nada do que a chave abre aparece: nem o alternador, nem o cartão, nem a preferência nova.
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->missing('teachingLevels'));
    }

    #[Test]
    public function on_the_legal_date_and_after_it_the_self_activation_opens(): void
    {
        $this->travelTo(Carbon::parse(self::LEGAL_DATE.' 00:00:00', 'Europe/Lisbon'));

        $this->assertTrue(SelfService::enabled());
        $this->assertSame(Activation::AVAILABLE, $this->activationStatus());

        $this->travelTo(Carbon::parse('2027-01-05 09:00:00', 'Europe/Lisbon'));

        $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->where('teachingLevels.activationAvailable', true));
        $this->assertSame(Activation::AVAILABLE, $this->activationStatus());
        $this->get('/ensino-superior/ativar')->assertOk();
        $this->activate()->assertRedirect(route('higher-education.index'));
        $this->assertSame(1, $this->grants());
        $this->assertSame(Activation::ACTIVE, $this->activationStatus());
    }

    #[Test]
    public function without_a_legal_date_there_is_no_self_activation(): void
    {
        $this->travelTo(Carbon::parse('2027-02-01 09:00:00', 'Europe/Lisbon'));

        foreach ([null, '', '04/01/2027', '2027-02-31'] as $date) {
            config(['lapis.legal.higher_education_effective_from' => $date]);

            $this->assertFalse(SelfService::enabled(), (string) $date);
            $this->assertSame(Activation::UNAVAILABLE, $this->activationStatus(), (string) $date);
        }

        $this->activate()->assertNotFound();
        $this->assertSame(0, $this->grants());
    }

    #[Test]
    public function without_the_key_the_legal_date_alone_opens_nothing(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05 09:00:00', 'Europe/Lisbon'));
        config(['lapis.higher_education.self_service_enabled' => false]);

        $this->assertFalse(SelfService::enabled());
        $this->assertSame(Activation::UNAVAILABLE, $this->activationStatus());
        $this->activate()->assertNotFound();
    }

    /**
     * Uma organização com acesso concedido pela plataforma (como a do piloto) continua com o seu
     * acesso, com a chave ligada ou desligada e antes ou depois da data legal.
     */
    #[Test]
    public function an_access_granted_by_the_platform_does_not_depend_on_the_legal_date(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $admin, ['higher_education'], 240, 'Piloto do ensino superior');

        foreach ([true, false] as $key) {
            foreach (['2027-01-03 12:00:00', '2027-01-05 09:00:00'] as $moment) {
                $this->travelTo(Carbon::parse($moment, 'Europe/Lisbon'));
                config(['lapis.higher_education.self_service_enabled' => $key]);
                app(Entitlements::class)->flush();

                $this->assertTrue(app(Entitlements::class)->allowsFor($this->organization->fresh(), 'higher_education'), "chave {$key}, {$moment}");
                $this->assertSame(Activation::ACTIVE, $this->activationStatus(), "chave {$key}, {$moment}");
                $this->get('/superior')->assertOk();
            }
        }
    }

    #[Test]
    public function the_legal_date_starts_at_midnight_in_lisbon(): void
    {
        $this->travelTo(Carbon::parse('2027-01-03 23:59:59', 'Europe/Lisbon'));
        $this->assertFalse(SelfService::enabled());

        $this->travelTo(Carbon::parse('2027-01-04 00:00:00', 'Europe/Lisbon'));
        $this->assertTrue(SelfService::enabled());
    }

    /**
     * SURFACE BY SURFACE, before the date: everything the key opens behaves as with the key off
     * (the expectations are those of the «key off» cases of the preference, first access and entry tests).
     */
    #[Test]
    public function before_the_legal_date_every_surface_behaves_as_with_the_key_off(): void
    {
        // «Níveis em que leciono».
        $this->get('/settings/education-levels')->assertForbidden();
        $this->put('/settings/education-levels', ['teaching_levels' => 'both'])->assertNotFound();
        $this->get('/settings/profile')->assertInertia(fn ($page) => $page->missing('teachingLevels'));

        // O primeiro acesso: uma conta nova não fica marcada para a pergunta.
        $created = app(CreateNewUser::class)->create([
            'name' => 'Docente Fictícia Nova',
            'email' => 'nova-antes-da-data@example.test',
            'password' => 'Palavra-passe-Ficticia-2026',
            'password_confirmation' => 'Palavra-passe-Ficticia-2026',
        ]);
        $created->forceFill(['email_verified_at' => now()])->save();
        $this->assertFalse((bool) $created->refresh()->teaching_levels_prompt);
        $this->actingAs($created)->get('/primeiro-acesso/niveis')->assertRedirect(route('dashboard'));

        // A entrada no contexto do superior: com acesso e preferência «superior», o Painel é o da escola.
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $admin, ['higher_education'], 240, 'Concessão de ensaio');
        app(Entitlements::class)->flush();
        $this->actAs($this->teacher, $this->organization);
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->missing('teachingLevels'));
        $this->assertNull($this->teacher->refresh()->last_teaching_context);
    }

    #[Test]
    public function before_the_legal_date_the_extension_command_extends_nothing_and_says_why(): void
    {
        $this->artisan('lapis:higher-education-extend')
            ->expectsOutputToContain('ainda não está em vigor')
            ->assertSuccessful();

        config(['lapis.higher_education.self_service_enabled' => false]);
        $this->artisan('lapis:higher-education-extend')
            ->doesntExpectOutputToContain('ainda não está em vigor')
            ->assertSuccessful();
        $this->assertSame(0, $this->grants());
    }
}

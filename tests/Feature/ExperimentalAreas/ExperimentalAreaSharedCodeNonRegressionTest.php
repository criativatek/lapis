<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Actions\Entitlements\RevokeCapabilityGrant;
use App\Http\Middleware\RequireModule;
use App\Models\CapabilityGrant;
use App\Models\CapabilityGrantSource;
use App\Models\Module;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\ExperimentalCapabilities;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\HigherEducation\Activation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * NÃO-REGRESSÃO DO ENSINO SUPERIOR nos quatro pontos de código partilhado que a área experimental
 * toca (`ExperimentalCapabilities`, `Entitlements::resolve()`, `RequireModule`,
 * `RevokeCapabilityGrant`): para `higher_education` os resultados são os mesmos com a área
 * desligada, ligada e com concessões da área presentes.
 *
 * SÓ DADOS FICTÍCIOS. As datas são fictícias e servem só o teste.
 */
class ExperimentalAreaSharedCodeNonRegressionTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        config([
            'lapis.experimental_areas.accompaniment' => ['activation' => 'off', 'until' => null],
            'lapis.higher_education.self_service_enabled' => false,
            'lapis.higher_education.experimental_until' => null,
        ]);
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    private function areaUntil(?string $until, string $activation = 'self_service'): void
    {
        config(['lapis.experimental_areas.accompaniment' => ['activation' => $activation, 'until' => $until]]);
    }

    private function higherEducationUntil(?string $until): void
    {
        config(['lapis.higher_education.experimental_until' => $until]);
    }

    private function grant(Organization $organization, ?string $reason, string $moduleKey, string $startsAt, string $expiresAt): CapabilityGrant
    {
        $grant = new CapabilityGrant;
        $grant->forceFill([
            'organization_id' => $organization->getKey(),
            'source' => CapabilityGrantSource::Direct,
            'capability_voucher_id' => null,
            'granted_by' => null,
            'reason' => $reason,
            'starts_at' => Carbon::parse($startsAt),
            'expires_at' => Carbon::parse($expiresAt),
        ])->save();
        $grant->modules()->attach(Module::query()->where('key', $moduleKey)->firstOrFail()->getKey());
        app(Entitlements::class)->flush();

        return $grant;
    }

    private function campaignReason(): string
    {
        return ExperimentalAreas::for('accompaniment')->grantReason();
    }

    /**
     * @return array<string, AccessState>
     */
    private function states(Organization $organization): array
    {
        app(Entitlements::class)->flush();
        $entitlements = app(Entitlements::class);
        $keys = Module::query()->orderBy('key')->pluck('key')->all();

        return array_combine($keys, array_map(fn (string $key): AccessState => $entitlements->accessStateFor($organization, $key), $keys));
    }

    /**
     * A sugestão e o termo do Backoffice, para as combinações que o Superior usa.
     *
     * @return array<string, int|string>
     */
    private function higherEducationSuggestions(): array
    {
        $now = Carbon::now();

        return [
            'he' => ExperimentalCapabilities::suggestedDays(['higher_education']),
            'he+acc' => ExperimentalCapabilities::suggestedDays(['higher_education', 'accompaniment']),
            'he+other' => ExperimentalCapabilities::suggestedDays(['higher_education', 'calendar_import']),
            'other' => ExperimentalCapabilities::suggestedDays(['calendar_import']),
            'he_ends_on' => ExperimentalCapabilities::higherEducationEndsOn()?->format('d/m/Y') ?? '-',
            'he_expires' => ExperimentalCapabilities::expiresAt(['higher_education'], $now, ExperimentalCapabilities::suggestedDays(['higher_education']))->format('Y-m-d H:i:s'),
            'he_expires_90' => ExperimentalCapabilities::expiresAt(['higher_education'], $now, 90)->format('Y-m-d H:i:s'),
        ];
    }

    #[Test]
    public function experimental_capabilities_keep_the_higher_education_suggestions(): void
    {
        // Os valores que o código anterior dava (hoje fictício: 2026-10-15 10:00, Lisboa).
        $expected = [
            null => ['he' => 90, 'he+acc' => 90, 'he+other' => 90, 'other' => 90, 'he_ends_on' => '-', 'he_expires' => '2027-01-13 10:00:00', 'he_expires_90' => '2027-01-13 10:00:00'],
            '2026-10-25' => ['he' => 10, 'he+acc' => 10, 'he+other' => 10, 'other' => 90, 'he_ends_on' => '25/10/2026', 'he_expires' => '2026-10-25 23:59:59', 'he_expires_90' => '2027-01-13 10:00:00'],
            '2027-08-11' => ['he' => 300, 'he+acc' => 90, 'he+other' => 300, 'other' => 90, 'he_ends_on' => '11/08/2027', 'he_expires' => '2027-08-11 23:59:59', 'he_expires_90' => '2027-01-13 10:00:00'],
        ];

        foreach ($expected as $higherEducationUntil => $values) {
            $this->higherEducationUntil($higherEducationUntil === '' ? null : (string) $higherEducationUntil);

            // Área desligada (omissão).
            $this->areaUntil(null, 'off');
            $this->assertSame($values, $this->higherEducationSuggestions(), "Superior até {$higherEducationUntil}, área desligada");
            $this->assertSame(90, ExperimentalCapabilities::suggestedDays(['accompaniment']));
            $this->assertSame('2027-01-13 10:00:00', ExperimentalCapabilities::expiresAt(['accompaniment'], Carbon::now(), 90)->format('Y-m-d H:i:s'));

            // Área com uma data mais longínqua do que tudo: o Superior sozinho não muda.
            $this->areaUntil('2027-12-31');
            $this->assertSame($values['he'], ExperimentalCapabilities::suggestedDays(['higher_education']));
            $this->assertSame($values['he+other'], ExperimentalCapabilities::suggestedDays(['higher_education', 'calendar_import']));
            $this->assertSame($values['he_ends_on'], ExperimentalCapabilities::higherEducationEndsOn()?->format('d/m/Y') ?? '-');
            $this->assertSame($values['he_expires'], $this->higherEducationSuggestions()['he_expires']);
        }
    }

    #[Test]
    public function an_area_with_an_end_suggests_reaching_it_and_never_gives_more_than_each_capability(): void
    {
        $this->areaUntil('2027-05-03'); // 200 dias depois de hoje (fictício)

        $this->assertSame(200, ExperimentalCapabilities::suggestedDays(['accompaniment']));
        $this->assertSame('2027-05-03 23:59:59', ExperimentalCapabilities::expiresAt(['accompaniment'], Carbon::now(), 200)->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-13 10:00:00', ExperimentalCapabilities::expiresAt(['accompaniment'], Carbon::now(), 90)->format('Y-m-d H:i:s'));

        $this->higherEducationUntil('2027-08-11'); // 300 dias
        $this->assertSame(200, ExperimentalCapabilities::suggestedDays(['higher_education', 'accompaniment']));
        $this->higherEducationUntil('2026-10-25'); // 10 dias
        $this->assertSame(10, ExperimentalCapabilities::suggestedDays(['higher_education', 'accompaniment']));

        // A sugestão depende só da data (como no Superior): também com a ativação desligada.
        $this->areaUntil('2027-05-03', 'off');
        $this->assertSame(200, ExperimentalCapabilities::suggestedDays(['accompaniment']));
    }

    #[Test]
    public function entitlements_resolve_the_higher_education_exactly_as_before(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        // Uma ativação autónoma do Superior já expirada: consulta (regra do Superior).
        $this->grant($organization, Activation::GRANT_REASON, 'higher_education', '2026-09-01 10:00:00', '2026-10-01 10:00:00');
        $before = $this->states($organization);
        $this->assertSame(AccessState::ReadOnly, $before['higher_education']);
        $this->assertSame(AccessState::Locked, $before['accompaniment']);

        // Área ligada, sem concessões: nada muda.
        $this->areaUntil('2027-06-30');
        $this->assertSame($before, $this->states($organization));

        // Uma experimentação da área terminada: só `accompaniment` muda (para consulta).
        $this->grant($organization, $this->campaignReason(), 'accompaniment', '2026-09-01 10:00:00', '2026-10-01 10:00:00');
        $after = $this->states($organization);
        $this->assertSame(AccessState::ReadOnly, $after['accompaniment']);
        unset($before['accompaniment'], $after['accompaniment']);
        $this->assertSame($before, $after);

        // E uma ativação do Superior que nunca existiu não nasce de uma concessão da área.
        $other = User::factory()->create()->personalOrganization();
        $this->grant($other, $this->campaignReason(), 'accompaniment', '2026-09-01 10:00:00', '2026-10-01 10:00:00');
        $this->assertSame(AccessState::Locked, $this->states($other)['higher_education']);
    }

    #[Test]
    public function the_area_step_never_reads_a_higher_education_grant_as_its_own(): void
    {
        // Uma concessão manual do Superior que terminou segue a regra do Superior (conclusão e
        // consulta), com a área desligada ou ligada, e não abre a área.
        $organization = User::factory()->create()->personalOrganization();
        $this->grant($organization, 'Piloto fictício', 'higher_education', '2026-09-01 10:00:00', '2026-10-01 10:00:00');
        $before = $this->states($organization);

        $this->areaUntil('2027-06-30');
        $after = $this->states($organization);

        $this->assertSame($before, $after);
        $this->assertSame(AccessState::ReadOnly, $after['higher_education']);
        $this->assertSame(AccessState::Locked, $after['accompaniment']);
    }

    private function middlewareMessage(Organization $organization, string $module): ?string
    {
        app(Entitlements::class)->flush();

        return $this->inTenant($organization, function () use ($module): ?string {
            try {
                app(RequireModule::class)->handle(Request::create('/qualquer', 'POST'), fn () => new Response('passou'), $module);

                return null;
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());

                return $exception->getMessage();
            }
        });
    }

    #[Test]
    public function require_module_keeps_the_higher_education_message_and_adds_only_the_area_one(): void
    {
        $organization = User::factory()->create()->personalOrganization();
        $this->areaUntil('2027-06-30');
        $this->grant($organization, Activation::GRANT_REASON, 'higher_education', '2026-09-01 10:00:00', '2026-10-01 10:00:00');
        $this->grant($organization, $this->campaignReason(), 'accompaniment', '2026-09-01 10:00:00', '2026-10-01 10:00:00');

        $this->assertSame(
            'A experimentação do ensino superior terminou ou a conta está suspensa: pode consultar e exportar, mas não alterar.',
            $this->middlewareMessage($organization, 'higher_education'),
        );
        $this->assertSame(
            'A experimentação desta área terminou: pode consultar e exportar, mas não alterar.',
            $this->middlewareMessage($organization, 'accompaniment'),
        );

        // Um módulo fechado continua com a mensagem experimental de antes.
        $this->assertSame(
            'Esta área está em fase experimental e o acesso é ativado caso a caso. Fale connosco.',
            $this->middlewareMessage(User::factory()->create()->personalOrganization(), 'accompaniment'),
        );
    }

    #[Test]
    public function revoking_a_higher_education_self_activation_ends_only_the_higher_education_ones(): void
    {
        $organization = User::factory()->create()->personalOrganization();
        $first = $this->grant($organization, Activation::GRANT_REASON, 'higher_education', '2026-10-01 10:00:00', '2027-01-01 10:00:00');
        $second = $this->grant($organization, Activation::GRANT_REASON, 'higher_education', '2026-10-02 10:00:00', '2027-03-01 10:00:00');
        $campaign = $this->grant($organization, $this->campaignReason(), 'accompaniment', '2026-10-01 10:00:00', '2027-06-30 23:59:59');
        $manual = $this->grant($organization, 'Piloto fictício', 'accompaniment', '2026-10-01 10:00:00', '2026-12-30 10:00:00');

        app(RevokeCapabilityGrant::class)->handle($first, $this->admin);

        $this->assertNotNull($first->fresh()?->revoked_at);
        $this->assertNotNull($second->fresh()?->revoked_at);
        $this->assertNull($campaign->fresh()?->revoked_at);
        $this->assertNull($manual->fresh()?->revoked_at);
    }

    #[Test]
    public function revoking_an_area_grant_ends_the_area_ones_of_that_organization_only(): void
    {
        $organization = User::factory()->create()->personalOrganization();
        $otherOrganization = User::factory()->create()->personalOrganization();
        $campaign = $this->grant($organization, $this->campaignReason(), 'accompaniment', '2026-10-01 10:00:00', '2027-06-30 23:59:59');
        $expiredCampaign = $this->grant($organization, $this->campaignReason(), 'accompaniment', '2026-09-01 10:00:00', '2026-10-01 10:00:00');
        $selfActivation = $this->grant($organization, Activation::GRANT_REASON, 'higher_education', '2026-10-01 10:00:00', '2027-01-01 10:00:00');
        $manual = $this->grant($organization, 'Piloto fictício', 'accompaniment', '2026-10-01 10:00:00', '2026-12-30 10:00:00');
        $foreign = $this->grant($otherOrganization, $this->campaignReason(), 'accompaniment', '2026-10-01 10:00:00', '2027-06-30 23:59:59');

        app(RevokeCapabilityGrant::class)->handle($campaign, $this->admin);

        $this->assertNotNull($campaign->fresh()?->revoked_at);
        $this->assertNotNull($expiredCampaign->fresh()?->revoked_at);
        $this->assertNull($selfActivation->fresh()?->revoked_at);
        $this->assertNull($manual->fresh()?->revoked_at);
        $this->assertNull($foreign->fresh()?->revoked_at);

        // Revogar a manual não toca na da área (nem o inverso, acima).
        $campaignAgain = $this->grant($organization, $this->campaignReason(), 'accompaniment', '2026-10-15 10:00:00', '2027-06-30 23:59:59');
        app(RevokeCapabilityGrant::class)->handle($manual, $this->admin);
        $this->assertNull($campaignAgain->fresh()?->revoked_at);
    }
}

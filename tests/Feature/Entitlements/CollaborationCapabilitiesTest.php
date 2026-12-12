<?php

namespace Tests\Feature\Entitlements;

use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\ExtendedToEarlierVersions;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\PublishesPlanVersions;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * COMO A CAPACIDADE «COLABORAÇÃO» CHEGA AOS PLANOS (0.242.0) sem partir o ADR-0008.
 *
 * Em produção o seeder não corre. A migração de dados `2026_12_29_000100` acrescenta as duas
 * chaves ao catálogo e publica a VERSÃO SEGUINTE de cada plano — nunca altera uma versão
 * publicada nem move uma subscrição. Quem contratou uma versão anterior recebe as duas
 * capacidades pela regra de `ExtendedToEarlierVersions`, lida da versão corrente do seu plano.
 *
 * Estes testes reconstituem o estado de produção — planos com uma versão publicada SEM as
 * chaves, e subscrições nessa versão — e provam, com a migração real, que: nada do que
 * estava contratado muda; a versão nova tem exatamente a composição do seeder (o mesmo
 * hash); e os direitos efetivos passam a incluir a colaboração, plano a plano.
 */
class CollaborationCapabilitiesTest extends TestCase
{
    use PublishesPlanVersions;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private const KEYS = ['collaboration', 'collaboration_initiate'];

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_29_000100_publish_collaboration_capabilities.php');
    }

    /**
     * O estado de produção antes da 0.242.0: as duas chaves não existem no catálogo e a
     * única versão de cada plano não as inclui. (A base de testes nasce do seeder, que já
     * as publica na versão 1: desfaz-se isso à mão, com o hash coerente.)
     */
    private function asInProductionBeforeTheRelease(): void
    {
        $ids = DB::table('modules')->whereIn('key', self::KEYS)->pluck('id');
        DB::table('module_plan_version')->whereIn('module_id', $ids)->delete();
        DB::table('modules')->whereIn('id', $ids)->delete();

        foreach (PlanVersion::query()->get() as $version) {
            DB::table('plan_versions')->where('id', $version->id)->update(['composition_hash' => $version->recomputeCompositionHash()]);
        }

        app(Entitlements::class)->flush();
    }

    /**
     * @return list<string>
     */
    private function keysOfVersion(int $versionId): array
    {
        $keys = DB::table('module_plan_version')
            ->join('modules', 'modules.id', '=', 'module_plan_version.module_id')
            ->where('plan_version_id', $versionId)
            ->pluck('modules.key')
            ->map(fn ($key): string => (string) $key)
            ->all();
        sort($keys);

        return array_values($keys);
    }

    private function organizationOn(string $planKey): Organization
    {
        $organization = User::factory()->create()->personalOrganization();
        $this->subscribeOrganizationTo($organization, $planKey);

        return $organization;
    }

    /**
     * @return array<string, AccessState>
     */
    private function states(Organization $organization): array
    {
        app(Entitlements::class)->flush();

        return app(Entitlements::class)->accessStatesFor($organization);
    }

    // ------------------------------------------------------------ o seeder (instalação nova)

    #[Test]
    public function a_fresh_installation_publishes_the_capabilities_in_version_one(): void
    {
        $this->assertSame(1, (int) PlanVersion::query()->max('version'));
        $this->assertContains('collaboration', $this->keysOfVersion($this->currentVersionOf('base')->id));
        $this->assertNotContains('collaboration_initiate', $this->keysOfVersion($this->currentVersionOf('base')->id));

        foreach (['pro', 'institutional'] as $plan) {
            $keys = $this->keysOfVersion($this->currentVersionOf($plan)->id);
            $this->assertContains('collaboration', $keys);
            $this->assertContains('collaboration_initiate', $keys);
        }

        // E a migração, que numa instalação nova corre antes do seeder, não tem nada a fazer.
        $this->migration()->up();
        $this->assertSame(3, PlanVersion::query()->count());
    }

    // ------------------------------------------------------------ a migração (produção)

    #[Test]
    public function the_migration_publishes_the_next_version_of_each_plan_and_touches_no_published_one(): void
    {
        $this->asInProductionBeforeTheRelease();

        $before = [];
        foreach (PlanVersion::query()->orderBy('id')->get() as $version) {
            $before[$version->id] = [$version->composition_hash, $version->limits, $this->keysOfVersion($version->id)];
        }
        $modulesBefore = DB::table('modules')->count();
        $pivotBefore = DB::table('module_plan_version')->count();
        $composition = ['base' => count($before[$this->versionOne('base')][2]), 'pro' => count($before[$this->versionOne('pro')][2]), 'institutional' => count($before[$this->versionOne('institutional')][2])];

        $this->migration()->up();

        // Catálogo: mais duas chaves.
        $this->assertSame($modulesBefore + 2, DB::table('modules')->count());
        $this->assertSame(['Colaboração', 'Colaboração: iniciar pedidos diretos'], DB::table('modules')->whereIn('key', self::KEYS)->orderBy('key')->pluck('name')->all());

        // Uma versão nova por plano, e só isso: três linhas, e a composição anterior mais as
        // chaves de cada plano (Base 1, Pro 2, Institucional 2).
        $this->assertSame(6, PlanVersion::query()->count());
        $this->assertSame(
            $pivotBefore + ($composition['base'] + 1) + ($composition['pro'] + 2) + ($composition['institutional'] + 2),
            DB::table('module_plan_version')->count(),
        );

        foreach (['base' => ['collaboration'], 'pro' => self::KEYS, 'institutional' => self::KEYS] as $plan => $added) {
            $one = $this->versionOne($plan);
            $two = $this->currentVersionOf($plan);

            $this->assertSame(2, $two->version);
            $expected = [...$before[$one][2], ...$added];
            sort($expected);
            $this->assertSame($expected, $this->keysOfVersion($two->id));
            $this->assertSame($before[$one][1], $two->limits, 'Os limites são os da versão anterior.');
            $this->assertSame($two->recomputeCompositionHash(), $two->composition_hash);
            $this->assertNotNull($two->published_at);
            $this->assertNull($two->retired_at);
        }

        // As versões que já estavam publicadas ficam byte a byte como estavam.
        foreach ($before as $id => [$hash, $limits, $keys]) {
            $version = PlanVersion::query()->findOrFail($id);
            $this->assertSame($hash, $version->composition_hash);
            $this->assertSame($limits, $version->limits);
            $this->assertSame($keys, $this->keysOfVersion($id));
        }
    }

    #[Test]
    public function the_migration_is_idempotent_and_the_seeder_publishes_nothing_after_it(): void
    {
        $this->asInProductionBeforeTheRelease();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(6, PlanVersion::query()->count());
        $this->assertSame(2, DB::table('modules')->whereIn('key', self::KEYS)->count());

        // A versão que a migração publicou É a composição do seeder: o mesmo hash, logo
        // correr o seeder depois não cria uma terceira versão.
        $this->seed(EntitlementsSeeder::class);

        $this->assertSame(6, PlanVersion::query()->count());
        $this->assertSame(2, (int) PlanVersion::query()->max('version'));
    }

    #[Test]
    public function no_subscription_moves_and_the_contracted_version_stays_the_proof(): void
    {
        $this->asInProductionBeforeTheRelease();
        $base = $this->organizationOn('base');
        $pro = $this->organizationOn('pro');
        $subscriptions = OrganizationSubscription::withoutGlobalScope('organization')->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all();

        $this->migration()->up();

        $this->assertSame($subscriptions, OrganizationSubscription::withoutGlobalScope('organization')->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all());
        $this->assertSame($this->versionOne('base'), (int) OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $base->id)->value('plan_version_id'));
        $this->assertSame($this->versionOne('pro'), (int) OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $pro->id)->value('plan_version_id'));
    }

    // ------------------------------------------------------------ os direitos efetivos

    #[Test]
    public function existing_subscribers_gain_exactly_the_collaboration_capabilities_of_their_plan(): void
    {
        $this->asInProductionBeforeTheRelease();
        $organizations = ['base' => $this->organizationOn('base'), 'pro' => $this->organizationOn('pro'), 'institutional' => $this->organizationOn('institutional')];
        $before = array_map(fn (Organization $organization): array => $this->states($organization), $organizations);

        foreach ($before as $states) {
            $this->assertArrayNotHasKey('collaboration', $states);
            $this->assertArrayNotHasKey('collaboration_initiate', $states);
        }

        $this->migration()->up();

        $gained = ['base' => ['collaboration'], 'pro' => self::KEYS, 'institutional' => self::KEYS];

        foreach ($organizations as $plan => $organization) {
            $after = $this->states($organization);
            $new = array_keys(array_diff_key($after, $before[$plan]));
            sort($new);

            // Só acrescenta: tudo o que havia continua igual, e o que há de novo são as chaves do plano.
            $this->assertSame($before[$plan], array_intersect_key($after, $before[$plan]));
            $this->assertSame($gained[$plan], $new);

            foreach ($new as $key) {
                $this->assertSame(AccessState::Allowed, $after[$key]);
            }
        }

        $this->assertFalse(app(Entitlements::class)->allowsFor($organizations['base'], 'collaboration_initiate'));
    }

    #[Test]
    public function only_the_named_capabilities_extend_to_earlier_versions(): void
    {
        $this->asInProductionBeforeTheRelease();
        $base = $this->organizationOn('base');
        $this->migration()->up();

        // Uma versão seguinte do Base com uma capacidade Pro: quem contratou a v1 não a recebe.
        $keys = [...$this->keysOfVersion($this->currentVersionOf('base')->id), 'lessons'];
        $this->publishNextVersionOf('base', $keys);

        $states = $this->states($base);
        $this->assertArrayHasKey('collaboration', $states);
        $this->assertArrayNotHasKey('lessons', $states);
        $this->assertFalse(ExtendedToEarlierVersions::includes('lessons'));
    }

    #[Test]
    public function the_extension_follows_the_current_version_and_never_rewrites_the_past(): void
    {
        $this->asInProductionBeforeTheRelease();
        $pro = $this->organizationOn('pro');
        $this->migration()->up();
        $this->assertTrue(app(Entitlements::class)->allowsFor($pro, 'collaboration_initiate'));

        // Suspensa: o que tinha fica só de leitura, a colaboração incluída.
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $pro->id)->update(['status' => 'suspended']);
        $this->assertSame(AccessState::ReadOnly, $this->states($pro)['collaboration']);
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $pro->id)->update(['status' => 'active']);

        // Uma versão futura do Pro sem a capacidade de iniciar: quem só a tinha por
        // alargamento deixa de a ter; a v1 que contratou continua intacta.
        $withoutInitiate = array_values(array_diff($this->keysOfVersion($this->currentVersionOf('pro')->id), ['collaboration_initiate']));
        $this->publishNextVersionOf('pro', $withoutInitiate);

        $states = $this->states($pro);
        $this->assertArrayHasKey('collaboration', $states);
        $this->assertArrayNotHasKey('collaboration_initiate', $states);
        $this->assertNotContains('collaboration', $this->keysOfVersion($this->versionOne('pro')));
    }

    #[Test]
    public function an_organization_with_no_subscription_in_force_gains_nothing(): void
    {
        $this->asInProductionBeforeTheRelease();
        $organization = $this->organizationOn('pro');
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $organization->id)->update(['status' => 'expired']);

        $this->migration()->up();

        $this->assertSame([], $this->states($organization));
    }

    // ------------------------------------------------------------ a reversão

    #[Test]
    public function the_reversal_removes_what_was_published_while_nobody_contracted_it(): void
    {
        $this->asInProductionBeforeTheRelease();
        $this->organizationOn('pro');
        $this->migration()->up();

        $this->migration()->down();

        $this->assertSame(3, PlanVersion::query()->count());
        $this->assertSame(1, (int) PlanVersion::query()->max('version'));
        $this->assertSame(0, Module::query()->whereIn('key', self::KEYS)->count());

        // E volta a aplicar-se.
        $this->migration()->up();
        $this->assertSame(6, PlanVersion::query()->count());
    }

    #[Test]
    public function the_reversal_refuses_once_a_subscription_is_on_a_published_version(): void
    {
        $this->asInProductionBeforeTheRelease();
        $this->migration()->up();
        $this->organizationOn('base');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não é reversível com dados');

        $this->migration()->down();
    }

    private function versionOne(string $planKey): int
    {
        return (int) PlanVersion::query()->where('plan_id', Plan::where('key', $planKey)->value('id'))->where('version', 1)->value('id');
    }
}

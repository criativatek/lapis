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
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\PublishesPlanVersions;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * O RESTAURO EM TODOS OS PLANOS, sem partir o ADR-0008 e sem mexer nas outras diferenças.
 *
 * `data_backup_restore` fechava o restauro e o histórico das cópias. O restauro passa para o
 * Base; o histórico fica no Pro e no Institucional, numa chave própria (`data_backup_history`).
 * Em produção o seeder não corre: a migração `2027_04_05_000100` publica a VERSÃO SEGUINTE de
 * cada plano e quem contratou uma versão anterior recebe as chaves pela regra de
 * `ExtendedToEarlierVersions`.
 *
 * Estes testes reconstituem o estado de produção — o Base sem o restauro, nenhuma chave de
 * histórico, subscrições nessas versões — e provam, com a migração real, que nada do que
 * estava contratado muda, que a versão nova é a composição do seeder e que os direitos
 * efetivos mudam só no restauro (Base) e em nada para o Pro e o Institucional.
 */
class RestoreInEveryPlanTest extends TestCase
{
    use PublishesPlanVersions;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private function migration(): object
    {
        return require base_path('database/migrations/2027_04_05_000100_publish_restore_in_every_plan.php');
    }

    /**
     * Antes desta versão: `data_backup_history` não existe e o Base não tem o restauro. O
     * Pro e o Institucional tinham `data_backup_restore`, que lhes dava também o histórico.
     */
    private function asInProductionBeforeTheRelease(): void
    {
        DB::table('modules')->where('key', 'data_backup_history')->delete();

        $restore = (int) DB::table('modules')->where('key', 'data_backup_restore')->value('id');
        $baseVersions = PlanVersion::query()->whereIn('plan_id', Plan::query()->where('key', 'base')->select('id'))->pluck('id');
        DB::table('module_plan_version')->whereIn('plan_version_id', $baseVersions)->where('module_id', $restore)->delete();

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

    private function versionOne(string $planKey): int
    {
        return (int) PlanVersion::query()
            ->where('plan_id', Plan::query()->where('key', $planKey)->value('id'))
            ->where('version', 1)
            ->value('id');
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

    #[Test]
    public function a_fresh_installation_publishes_the_split_in_version_one(): void
    {
        $this->assertSame(1, (int) PlanVersion::query()->max('version'));

        $base = $this->keysOfVersion($this->currentVersionOf('base')->id);
        $this->assertContains('data_backup_restore', $base);
        $this->assertNotContains('data_backup_history', $base);

        foreach (['pro', 'institutional'] as $plan) {
            $keys = $this->keysOfVersion($this->currentVersionOf($plan)->id);
            $this->assertContains('data_backup_restore', $keys);
            $this->assertContains('data_backup_history', $keys);
        }

        $this->migration()->up();
        $this->assertSame(3, PlanVersion::query()->count());
    }

    #[Test]
    public function the_migration_publishes_the_next_version_of_each_plan_and_touches_no_published_one(): void
    {
        $this->asInProductionBeforeTheRelease();

        $before = [];
        foreach (PlanVersion::query()->orderBy('id')->get() as $version) {
            $before[$version->id] = [$version->composition_hash, $version->limits, $this->keysOfVersion($version->id)];
        }
        $modulesBefore = DB::table('modules')->count();

        $this->migration()->up();

        $this->assertSame($modulesBefore + 1, DB::table('modules')->count());
        $this->assertSame('Histórico de Cópias de Segurança', DB::table('modules')->where('key', 'data_backup_history')->value('name'));
        $this->assertSame(6, PlanVersion::query()->count());

        foreach (['base' => ['data_backup_restore'], 'pro' => ['data_backup_history'], 'institutional' => ['data_backup_history']] as $plan => $added) {
            $one = $this->versionOne($plan);
            $two = $this->currentVersionOf($plan);

            $this->assertSame(2, $two->version);
            $expected = [...$before[$one][2], ...$added];
            sort($expected);
            $this->assertSame($expected, $this->keysOfVersion($two->id), "A versão 2 do plano {$plan} é a anterior mais as chaves dele.");
            $this->assertSame($before[$one][1], $two->limits, 'Os limites são os da versão anterior.');
            $this->assertSame($two->recomputeCompositionHash(), $two->composition_hash);
        }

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

        $this->seed(EntitlementsSeeder::class);

        $this->assertSame(6, PlanVersion::query()->count());
        $this->assertSame(2, (int) PlanVersion::query()->max('version'));
    }

    #[Test]
    public function only_the_restore_changes_for_base_and_nothing_changes_for_pro_or_institutional(): void
    {
        $this->asInProductionBeforeTheRelease();
        $organizations = ['base' => $this->organizationOn('base'), 'pro' => $this->organizationOn('pro'), 'institutional' => $this->organizationOn('institutional')];
        $before = array_map(fn (Organization $organization): array => $this->states($organization), $organizations);
        $subscriptions = OrganizationSubscription::withoutGlobalScope('organization')->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all();

        $this->assertArrayNotHasKey('data_backup_restore', $before['base']);
        $this->assertSame(AccessState::Allowed, $before['pro']['data_backup_restore']);

        $this->migration()->up();

        // Nenhuma subscrição se move: todas continuam na versão que contrataram.
        $this->assertSame($subscriptions, OrganizationSubscription::withoutGlobalScope('organization')->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all());

        $gained = ['base' => ['data_backup_restore'], 'pro' => ['data_backup_history'], 'institutional' => ['data_backup_history']];

        foreach ($organizations as $plan => $organization) {
            $after = $this->states($organization);
            $new = array_keys(array_diff_key($after, $before[$plan]));
            sort($new);

            $this->assertSame($before[$plan], array_intersect_key($after, $before[$plan]), "Nada do que o plano {$plan} dava muda.");
            $this->assertSame($gained[$plan], $new);
        }

        // O Base restaura e continua sem o histórico; o Pro continua com os dois.
        $this->assertTrue(app(Entitlements::class)->allowsFor($organizations['base'], 'data_backup_restore'));
        $this->assertFalse(app(Entitlements::class)->allowsFor($organizations['base'], 'data_backup_history'));
        $this->assertTrue(app(Entitlements::class)->allowsFor($organizations['pro'], 'data_backup_history'));

        // As outras diferenças entre o Base e o Pro ficam onde estavam.
        foreach (['lessons', 'advanced_analytics', 'calendar_import', 'ai_strategies', 'inovar_export'] as $key) {
            $this->assertFalse(app(Entitlements::class)->allowsFor($organizations['base'], $key), "O Base não ganha «{$key}».");
        }
    }

    /** Quem tinha o histórico por uma exceção ou por uma concessão temporária mantém-no. */
    #[Test]
    public function overrides_and_temporary_grants_of_the_restore_carry_the_history_over(): void
    {
        $this->asInProductionBeforeTheRelease();
        $restore = (int) DB::table('modules')->where('key', 'data_backup_restore')->value('id');

        $byOverride = User::factory()->create()->personalOrganization();
        DB::table('organization_module_overrides')->insert([
            'organization_id' => $byOverride->id, 'module_id' => $restore, 'enabled' => true, 'reason' => 'Ensaio',
            'starts_at' => null, 'ends_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $locked = $this->organizationOn('pro');
        DB::table('organization_module_overrides')->insert([
            'organization_id' => $locked->id, 'module_id' => $restore, 'enabled' => false, 'reason' => null,
            'starts_at' => null, 'ends_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $byGrant = User::factory()->create()->personalOrganization();
        $grantId = DB::table('capability_grants')->insertGetId([
            'ulid' => (string) Str::ulid(), 'organization_id' => $byGrant->id, 'source' => 'direct',
            'starts_at' => now()->subDay(), 'expires_at' => now()->addMonth(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('capability_grant_module')->insert(['capability_grant_id' => $grantId, 'module_id' => $restore]);

        app(Entitlements::class)->flush();
        $this->assertTrue(app(Entitlements::class)->allowsFor($byOverride, 'data_backup_restore'));

        $this->migration()->up();
        $this->migration()->up();
        app(Entitlements::class)->flush();

        $this->assertTrue(app(Entitlements::class)->allowsFor($byOverride, 'data_backup_history'));
        $this->assertTrue(app(Entitlements::class)->allowsFor($byGrant, 'data_backup_history'));
        $this->assertSame(AccessState::Locked, $this->states($locked)['data_backup_history'], 'Um bloqueio continua a ser um bloqueio.');
        $this->assertSame(2, DB::table('organization_module_overrides')->where('module_id', DB::table('modules')->where('key', 'data_backup_history')->value('id'))->count(), 'Idempotente: sem exceções repetidas.');

        // A reversão leva também o que a chave nova ganhou.
        $this->migration()->down();
        $this->assertSame(2, DB::table('organization_module_overrides')->count());
        $this->assertSame(1, DB::table('capability_grant_module')->count());
    }

    #[Test]
    public function an_organization_with_no_subscription_in_force_still_cannot_restore(): void
    {
        $this->asInProductionBeforeTheRelease();
        $organization = $this->organizationOn('base');
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $organization->id)->update(['status' => 'expired']);

        $this->migration()->up();

        $this->assertArrayNotHasKey('data_backup_restore', $this->states($organization));
    }

    #[Test]
    public function the_reversal_removes_what_was_published_while_nobody_contracted_it(): void
    {
        $this->asInProductionBeforeTheRelease();
        $this->organizationOn('base');
        $this->migration()->up();

        $this->migration()->down();

        $this->assertSame(3, PlanVersion::query()->count());
        $this->assertSame(0, Module::query()->where('key', 'data_backup_history')->count());
        $this->assertSame(1, Module::query()->where('key', 'data_backup_restore')->count(), 'A chave do restauro é anterior e fica.');

        $this->migration()->up();
        $this->assertSame(6, PlanVersion::query()->count());
    }

    #[Test]
    public function the_reversal_refuses_once_a_subscription_is_on_a_published_version(): void
    {
        $this->asInProductionBeforeTheRelease();
        $this->migration()->up();
        $this->organizationOn('base');

        $this->assertSame($this->currentVersionOf('base')->id, (int) OrganizationSubscription::withoutGlobalScope('organization')->latest('id')->value('plan_version_id'));

        $this->expectException(RuntimeException::class);
        $this->migration()->down();
    }
}

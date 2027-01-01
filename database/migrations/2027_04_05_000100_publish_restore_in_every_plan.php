<?php

use App\Models\PlanVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O restauro de uma cópia de segurança passa a existir em todos os planos.
 *
 * PORQUÊ UMA MIGRAÇÃO DE DADOS. Em produção o `EntitlementsSeeder` não corre; o que muda no
 * catálogo e nas versões de plano tem de vir daqui. Esta migração escreve exatamente o que
 * o seeder escreveria — a mesma composição e o mesmo hash —, pelo que correr o seeder
 * depois não publica mais nada (o mesmo padrão de `2026_12_29_000100`).
 *
 * DUAS CHAVES, PORQUE A MATRIZ TEM DUAS LINHAS. `data_backup_restore` fechava ao mesmo
 * tempo o restauro e o histórico das cópias. O restauro passa para o Base; o histórico das
 * cópias fica no Pro e no Institucional, numa chave própria, `data_backup_history`. Fora
 * disto, nenhuma diferença entre planos muda.
 *
 * O QUE FAZ, e só isto:
 *
 *  1. Catálogo: acrescenta `data_backup_history` a `modules` (se ainda não existir).
 *  2. Para cada plano que já tenha uma versão publicada e cuja ÚLTIMA versão ainda não
 *     inclua as chaves que lhe cabem, publica a VERSÃO SEGUINTE: os mesmos limites, a mesma
 *     composição e mais essas chaves (Base: `data_backup_restore`; Pro e Institucional:
 *     `data_backup_history`).
 *  3. Quem tinha o histórico por uma exceção da organização ou por uma concessão temporária
 *     (e não pelo plano) mantém-no: cada exceção de `data_backup_restore` ganha uma igual de
 *     `data_backup_history` (o mesmo sentido, o mesmo motivo, as mesmas datas), e cada
 *     concessão, voucher ou modelo de concessão que nomeia `data_backup_restore` passa a
 *     nomear também `data_backup_history`. Sem isto, separar o histórico tirá-lo-ia a quem o
 *     tinha por essas vias.
 *
 * O QUE NÃO FAZ. Não altera nenhuma versão publicada (ADR-0008), não move nenhuma
 * subscrição, não toca em preços, limites, concessões nem exceções por organização. Quem
 * contratou uma versão anterior recebe as chaves pela regra de
 * `App\Support\Entitlements\ExtendedToEarlierVersions`: um Base antigo passa a restaurar e
 * um Pro antigo continua a ver o histórico, sem escrever nada na versão que contratou.
 *
 * IDEMPOTENTE. Numa instalação nova, sem planos ainda (as migrações correm antes dos
 * seeders), não faz nada: o seeder publica a versão 1 já com as chaves.
 */
return new class extends Migration
{
    /** @var array<string, string> chave => nome no catálogo */
    private const MODULES = [
        'data_backup_history' => 'Histórico de Cópias de Segurança',
    ];

    /** @var array<string, list<string>> plano => chaves que passa a incluir */
    private const PLANS = [
        'base' => ['data_backup_restore'],
        'pro' => ['data_backup_history'],
        'institutional' => ['data_backup_history'],
    ];

    /** @var array<string, string> tabela de ligação => coluna do dono */
    private const GRANT_PIVOTS = [
        'capability_grant_module' => 'capability_grant_id',
        'capability_voucher_module' => 'capability_voucher_id',
        'capability_grant_preset_module' => 'capability_grant_preset_id',
    ];

    private const NOTE = 'Restauro em todos os planos: composição anterior, o restauro no Base e o histórico das cópias numa chave própria.';

    public function up(): void
    {
        $now = now();

        foreach (self::MODULES as $key => $name) {
            if (! DB::table('modules')->where('key', $key)->exists()) {
                DB::table('modules')->insert(['key' => $key, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        $wanted = array_values(array_unique(array_merge(...array_values(self::PLANS))));
        $moduleIds = DB::table('modules')->whereIn('key', $wanted)->pluck('id', 'key');

        foreach (self::PLANS as $planKey => $newKeys) {
            $planId = DB::table('plans')->where('key', $planKey)->value('id');
            $latest = $planId === null ? null : DB::table('plan_versions')->where('plan_id', $planId)->orderByDesc('version')->first();

            // Sem plano ou sem nenhuma versão publicada: é o seeder que publica a primeira.
            if ($latest === null) {
                continue;
            }

            $current = DB::table('module_plan_version')
                ->join('modules', 'modules.id', '=', 'module_plan_version.module_id')
                ->where('module_plan_version.plan_version_id', $latest->id)
                ->pluck('modules.id', 'modules.key');

            $missing = array_values(array_filter(
                array_diff($newKeys, $current->keys()->all()),
                fn (string $key): bool => $moduleIds->has($key),
            ));

            if ($missing === []) {
                continue;
            }

            /** @var array<string, mixed>|null $limits */
            $limits = $latest->limits === null ? null : (array) json_decode((string) $latest->limits, true);
            $keys = [...array_map('strval', $current->keys()->all()), ...$missing];

            $versionId = DB::table('plan_versions')->insertGetId([
                'plan_id' => $planId,
                'version' => (int) $latest->version + 1,
                'limits' => $latest->limits,
                'composition_hash' => PlanVersion::compositionHash($keys, $limits),
                'published_at' => $now,
                'retired_at' => null,
                'notes' => self::NOTE,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $rows = [];

            foreach ($current->values()->all() as $moduleId) {
                $rows[] = ['plan_version_id' => $versionId, 'module_id' => $moduleId];
            }

            foreach ($missing as $key) {
                $rows[] = ['plan_version_id' => $versionId, 'module_id' => $moduleIds[$key]];
            }

            DB::table('module_plan_version')->insert($rows);
        }

        $this->carryOverridesAndGrants();
    }

    /**
     * Ponto 3: as exceções e as concessões que davam o histórico por `data_backup_restore`
     * passam a dá-lo também pela chave nova. Só acrescenta, e só o que ainda não existe.
     */
    private function carryOverridesAndGrants(): void
    {
        $restore = DB::table('modules')->where('key', 'data_backup_restore')->value('id');
        $history = DB::table('modules')->where('key', 'data_backup_history')->value('id');

        if ($restore === null || $history === null) {
            return;
        }

        $alreadyOverridden = DB::table('organization_module_overrides')->where('module_id', $history)->pluck('organization_id')->all();

        foreach (DB::table('organization_module_overrides')->where('module_id', $restore)->whereNotIn('organization_id', $alreadyOverridden)->get() as $override) {
            DB::table('organization_module_overrides')->insert([
                'organization_id' => $override->organization_id,
                'module_id' => $history,
                'enabled' => $override->enabled,
                'reason' => $override->reason,
                'starts_at' => $override->starts_at,
                'ends_at' => $override->ends_at,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (self::GRANT_PIVOTS as $table => $owner) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $already = DB::table($table)->where('module_id', $history)->pluck($owner)->all();
            $rows = DB::table($table)->where('module_id', $restore)->whereNotIn($owner, $already)->pluck($owner)
                ->map(fn (mixed $id): array => [$owner => $id, 'module_id' => $history])
                ->all();

            if ($rows !== []) {
                DB::table($table)->insert($rows);
            }
        }
    }

    /**
     * Desfaz o que `up()` publicou, enquanto ninguém o contratou: retira as versões que esta
     * migração criou (reconhecidas pela nota), as exceções e as ligações de concessões que a
     * chave nova ganhou, e a chave nova do catálogo. RECUSA-SE se alguma subscrição já estiver
     * numa dessas versões — a versão é então a prova do que foi contratado, e o rollback é só
     * de código (nesse caso, o código anterior volta a ler o histórico por
     * `data_backup_restore`, pelo que um Base na versão nova veria também a lista das
     * exportações anteriores até à reposição desta versão).
     */
    public function down(): void
    {
        $versionIds = DB::table('plan_versions')->where('notes', self::NOTE)->pluck('id')->all();

        if ($versionIds !== [] && DB::table('organization_subscriptions')->whereIn('plan_version_id', $versionIds)->exists()) {
            throw new RuntimeException(
                'Há subscrições nas versões de plano publicadas com o restauro em todos os planos: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        DB::table('module_plan_version')->whereIn('plan_version_id', $versionIds)->delete();
        DB::table('plan_versions')->whereIn('id', $versionIds)->delete();

        $moduleIds = DB::table('modules')->whereIn('key', array_keys(self::MODULES))->pluck('id')->all();

        // A chave nova só existe por esta migração: as exceções e as ligações que tem vieram
        // do ponto 3 (ou de quem a atribuiu depois, o que a reversão de uma chave desfaz).
        DB::table('organization_module_overrides')->whereIn('module_id', $moduleIds)->delete();

        foreach (array_keys(self::GRANT_PIVOTS) as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->whereIn('module_id', $moduleIds)->delete();
            }
        }

        $referenced = DB::table('module_plan_version')->whereIn('module_id', $moduleIds)->exists()
            || DB::table('organization_module_overrides')->whereIn('module_id', $moduleIds)->exists()
            || $this->grantedSomewhere($moduleIds);

        if (! $referenced) {
            DB::table('modules')->whereIn('id', $moduleIds)->delete();
        }
    }

    /**
     * @param  array<mixed>  $moduleIds
     */
    private function grantedSomewhere(array $moduleIds): bool
    {
        foreach (['capability_grant_module', 'capability_voucher_module', 'capability_grant_preset_module'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->whereIn('module_id', $moduleIds)->exists()) {
                return true;
            }
        }

        return false;
    }
};

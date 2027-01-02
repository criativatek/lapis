<?php

namespace Tests\Feature\Admin;

use App\Actions\Admin\RecordFeatureFollowup;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\FeatureFollowup;
use App\Models\Module;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Ai\Budget\AiBudgetPriceBook;
use App\Support\FeatureCatalog\FeatureCatalog;
use App\Support\FeatureCatalog\FeatureStatusResolver;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Backoffice > Funcionalidades: quem entra, que estado se mostra, o que nunca sai, e o
 * acompanhamento manual.
 */
class FeatureManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    /** @return array{state: string, explanation: string, incoherences: list<string>} */
    private function statusFor(string $id): array
    {
        $status = app()->make(FeatureStatusResolver::class)->statusOf($id);

        return ['state' => $status['state']->value, 'explanation' => $status['explanation'], 'incoherences' => $status['incoherences']];
    }

    /** @return array<string, mixed> */
    private function followup(array $overrides = []): array
    {
        return [
            'decision_state' => 'none', 'reason_category' => null, 'reason' => null, 'owner_label' => null,
            'priority' => null, 'next_step' => null, 'review_on' => null, 'notes' => null,
            ...$overrides,
        ];
    }

    private function grant(string $module): void
    {
        $organization = User::factory()->create()->personalOrganization();

        $this->runInOrganization($organization, function () use ($module): void {
            CapabilityGrant::create(['source' => 'direct', 'starts_at' => now()->subDay(), 'expires_at' => now()->addMonth()])
                ->modules()->attach(Module::where('key', $module)->value('id'));
        });
    }

    private function runInOrganization(mixed $organization, \Closure $callback): void
    {
        app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    // ------------------------------------------------------------------ Acesso

    #[Test]
    public function a_guest_is_sent_to_the_login(): void
    {
        $this->get('/admin/features')->assertRedirect('/login');
    }

    #[Test]
    public function a_teacher_is_refused_everywhere(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/features')->assertForbidden();
        $this->get('/admin/features/sala-de-aula')->assertForbidden();
        $this->get('/admin/features/export')->assertForbidden();
        $this->put('/admin/features/sala-de-aula/followup', $this->followup())->assertForbidden();

        $this->assertSame(0, FeatureFollowup::count());
    }

    #[Test]
    public function nothing_is_written_during_a_support_session(): void
    {
        // Em acesso técnico age-se como o professor: a área nem se abre.
        $this->actingAs(User::factory()->create())->withSession(['impersonator_id' => $this->admin()->id])
            ->get('/admin/features')->assertForbidden();

        $this->actingAs($this->admin())->withSession(['impersonator_id' => $this->admin()->id])
            ->put('/admin/features/sala-de-aula/followup', $this->followup(['next_step' => 'x']))->assertForbidden();

        $this->assertSame(0, FeatureFollowup::count());
    }

    #[Test]
    public function an_admin_sees_the_list_and_a_sheet(): void
    {
        $this->actingAs($this->admin())->get('/admin/features')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->component('admin/features/Index')
                ->has('rows')->has('indicators')->where('indicators.0.key', 'total'),
        );

        $this->get('/admin/features/sala-de-aula')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->component('admin/features/Show')
                ->where('feature.id', 'sala-de-aula')->where('feature.published', true)->has('feature.gates', 1),
        );

        $this->get('/admin/features/nao-existe')->assertNotFound();
    }

    // ------------------------------------------------------------------ Estado efetivo

    #[Test]
    public function a_switch_decides_between_off_and_available(): void
    {
        config(['lapis.classroom.enabled' => false, 'lapis.classroom.pilot_user_ids' => []]);
        $this->assertSame('off', $this->statusFor('sala-de-aula')['state']);
        $this->assertStringContainsString('desligado', $this->statusFor('sala-de-aula')['explanation']);

        config(['lapis.classroom.enabled' => true]);
        $this->assertSame('experimental', $this->statusFor('sala-de-aula')['state']);
    }

    #[Test]
    public function an_individual_trial_of_the_classroom_is_a_pilot(): void
    {
        config(['lapis.classroom.enabled' => false, 'lapis.classroom.pilot_user_ids' => [987654]]);

        $this->assertSame('pilot', $this->statusFor('sala-de-aula')['state']);
        $this->assertStringContainsString('(1)', $this->statusFor('sala-de-aula')['explanation']);
    }

    #[Test]
    public function a_future_legal_date_schedules_and_says_the_configuration_is_already_active(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        config([
            'lapis.higher_education.self_service_enabled' => true,
            'lapis.higher_education.experimental_until' => '2027-08-31',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
        ]);

        $status = $this->statusFor('superior-autoativacao');
        $this->assertSame('scheduled', $status['state']);
        $this->assertSame('Disponível a partir de 04/01/2027. A configuração está ativa, aguardando a entrada em vigor das condições.', $status['explanation']);

        $this->travelTo('2027-01-04 00:30:00');
        $this->assertSame('experimental', $this->statusFor('superior-autoativacao')['state']);

        $this->travelTo('2027-09-01 12:00:00');
        $this->assertSame('off', $this->statusFor('superior-autoativacao')['state']);
    }

    #[Test]
    public function a_module_follows_the_plans_and_the_grants(): void
    {
        $this->assertSame('available', $this->statusFor('aulas-sumarios')['state']);
        $this->assertStringContainsString('Pro', $this->statusFor('aulas-sumarios')['explanation']);

        $this->assertSame('off', $this->statusFor('superior-modulo')['state']);

        $this->grant('higher_education');

        $this->assertSame('pilot', $this->statusFor('superior-modulo')['state']);
        $this->assertStringContainsString('(1)', $this->statusFor('superior-modulo')['explanation']);
    }

    #[Test]
    public function an_experimental_area_closed_to_new_accounts_still_counts_who_has_it(): void
    {
        config(['lapis.experimental_areas.accompaniment.activation' => 'off']);
        $this->assertSame('off', $this->statusFor('ee-inclusao')['state']);

        $this->grant('accompaniment');

        $this->assertSame('pilot', $this->statusFor('ee-inclusao')['state']);
        $this->assertStringContainsString('(1)', $this->statusFor('ee-inclusao')['explanation']);
    }

    #[Test]
    public function depending_on_a_pilot_feature_is_also_pilot(): void
    {
        config(['lapis.experimental_areas.accompaniment.activation' => 'off', 'lapis.higher_education.grid_comments' => true]);
        $this->grant('accompaniment');
        $this->grant('higher_education');

        $this->assertSame('pilot', $this->statusFor('evolucao-por-objetivo')['state']);
        $this->assertSame('pilot', $this->statusFor('superior-comentarios-grelha')['state']);
    }

    #[Test]
    public function higher_education_counts_the_teachers_own_activation(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        config([
            'lapis.higher_education.self_service_enabled' => true,
            'lapis.higher_education.experimental_until' => '2027-08-31',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
        ]);
        $this->assertSame('scheduled', $this->statusFor('superior-modulo')['state']);

        $this->travelTo('2027-01-05 12:00:00');
        $this->assertSame('experimental', $this->statusFor('superior-modulo')['state']);
    }

    #[Test]
    public function an_unpriced_model_closes_ai_and_says_why(): void
    {
        config(['lapis.ai.driver' => 'fake']);
        PlatformSetting::current()->forceFill(['ai_enabled_features' => ['help_answer']])->save();
        $this->assertSame('available', $this->statusFor('ia-assistente-ajuda')['state']);

        // O livro de preços verdadeiro, sem entrada para o modelo em uso.
        $this->app->bind(AiBudgetPriceBook::class, AiBudgetPriceBook::class);
        config(['lapis.ai.prices' => []]);

        $this->assertSame('off', $this->statusFor('ia-assistente-ajuda')['state']);
        $this->assertStringContainsString('não tem preço', $this->statusFor('ia-assistente-ajuda')['explanation']);
    }

    /** @return array<string, array{string, string}> */
    public static function budgetSettings(): array
    {
        return [
            'câmbio' => ['lapis.ai.budget.usd_to_eur', 'LAPIS_AI_BUDGET_USD_TO_EUR'],
            'sobretaxa' => ['lapis.ai.budget.surcharge_percent', 'LAPIS_AI_BUDGET_SURCHARGE_PERCENT'],
            'orçamento' => ['lapis.ai.budget.monthly_cents', 'LAPIS_AI_MONTHLY_BUDGET_CENTS'],
        ];
    }

    #[Test]
    #[DataProvider('budgetSettings')]
    public function the_budget_message_names_the_setting_at_fault(string $key, string $variable): void
    {
        config(['lapis.ai.driver' => 'fake', $key => 'muito']);
        PlatformSetting::current()->forceFill(['ai_enabled_features' => ['help_answer']])->save();

        $explanation = $this->statusFor('ia-assistente-ajuda')['explanation'];

        $this->assertStringContainsString($variable, $explanation);
        $this->assertSame(1, substr_count($explanation, 'LAPIS_'));
    }

    /** @return array<string, array{string|null, string|null, string, string}> */
    public static function conditionDates(): array
    {
        $published = 'LAPIS_LEGAL_HIGHER_EDUCATION_CONDITIONS_DATE';
        $general = 'LAPIS_LEGAL_HIGHER_EDUCATION_DATE';

        return [
            'condições mal escritas' => ['ontem', null, $published, $general.')'],
            'textos mal escritos' => [null, 'ontem', $general, $published],
            'nenhuma' => [null, null, $published, $general.')'],
        ];
    }

    #[Test]
    #[DataProvider('conditionDates')]
    public function the_conditions_message_blames_the_date_at_fault(?string $published, ?string $general, string $blamed, string $spared): void
    {
        config([
            'lapis.higher_education.real_data_enabled' => true,
            'lapis.legal.higher_education_conditions_published_on' => $published,
            'lapis.legal.higher_education_effective_from' => $general,
        ]);
        $this->grant('higher_education');

        $explanation = $this->statusFor('superior-dados-reais')['explanation'];

        $this->assertStringContainsString($blamed, $explanation);
        $this->assertStringNotContainsString($spared, $explanation);
    }

    /** @return array<string, array{int|null, int|null, string, string}> */
    public static function pools(): array
    {
        return [
            'zero' => [0, null, 'off', 'plafond a zero'],
            'só por pessoa' => [null, 100, 'available', 'limite mensal por pessoa'],
            'conjunto' => [500, null, 'available', 'Disponível'],
            'nenhum' => [null, null, 'off', 'LAPIS_AI_POOL_ORGANIZATION_MONTHLY'],
        ];
    }

    #[Test]
    #[DataProvider('pools')]
    public function the_pool_states_what_the_application_would_do(?int $organization, ?int $user, string $state, string $says): void
    {
        config(['lapis.ai.pool.organization_monthly' => $organization, 'lapis.ai.pool.user_monthly' => $user]);

        $status = $this->statusFor('ia-pool-institucional');

        $this->assertSame($state, $status['state']);
        $this->assertStringContainsString($says, $status['explanation']);
        $gates = app()->make(FeatureStatusResolver::class)->statusOf('ia-pool-institucional')['gates'];
        $this->assertStringContainsString('versões antigas ou concessões podem diferir', implode(' ', array_column($gates, 'sentence')));
    }

    #[Test]
    public function a_budget_of_zero_is_not_called_a_mistake(): void
    {
        config(['lapis.ai.driver' => 'fake', 'lapis.ai.budget.monthly_cents' => '0']);
        PlatformSetting::current()->forceFill(['ai_enabled_features' => ['help_answer']])->save();

        $explanation = $this->statusFor('ia-assistente-ajuda')['explanation'];

        $this->assertStringContainsString('a zero', $explanation);
        $this->assertStringNotContainsString('mal escrito', $explanation);
    }

    #[Test]
    public function a_switch_that_is_off_names_the_setting_to_change(): void
    {
        config(['lapis.demo_class_enabled' => false]);

        $this->assertStringContainsString('LAPIS_DEMO_CLASS_ENABLED', $this->statusFor('turma-demonstracao')['explanation']);
    }

    #[Test]
    public function every_named_setting_exists_in_the_configuration(): void
    {
        $sources = file_get_contents(config_path('lapis.php')).file_get_contents(config_path('billing.php'));

        foreach (FeatureStatusResolver::VARIABLES as $key => $variable) {
            $this->assertTrue(config()->has($key), $key);
            $this->assertStringContainsString("env('{$variable}'", $sources, $variable);
        }

        foreach (app(FeatureCatalog::class)->all() as $feature) {
            foreach ($feature['gates'] as $gate) {
                foreach (array_intersect_key($gate, ['config' => true, 'list' => true]) as $key) {
                    $this->assertArrayHasKey($key, FeatureStatusResolver::VARIABLES, $feature['id']);
                }
            }
        }
    }

    #[Test]
    public function the_command_reports_errors_in_portuguese(): void
    {
        app()->setLocale('pt_PT');

        $this->assertSame(1, $this->import([['id' => 'sala-de-aula', 'next_step' => str_repeat('a', 501), 'review_on' => '31/12/2027']]));

        $output = Artisan::output();
        $this->assertStringContainsString('próximo passo', $output);
        $this->assertStringContainsString('Indique a data de reapreciação completa.', $output);
        $this->assertStringNotContainsString('must', $output);
    }

    private function individualAnalysisOn(): void
    {
        config(['lapis.ai.driver' => 'fake']);
        PlatformSetting::current()->forceFill(['ai_enabled_features' => ['individual_results_analysis']])->save();
    }

    private function pilot(User $person, bool $enabled, bool $realData = false): void
    {
        config([
            'lapis.ai.pilot.enabled' => $enabled,
            'lapis.ai.pilot.user_ids' => (string) $person->id,
            'lapis.ai.pilot.organization_ids' => (string) $person->personalOrganization()->id,
            'lapis.ai.pilot.real_data' => $realData,
        ]);
    }

    #[Test]
    public function the_individual_analysis_follows_the_pilot(): void
    {
        $this->individualAnalysisOn();
        $person = User::factory()->create();

        $this->pilot($person, enabled: false);
        $this->assertSame('demo_only', $this->statusFor('ia-analise-individual')['state']);
        $this->assertStringContainsString('o piloto está desligado', $this->statusFor('ia-analise-individual')['explanation']);

        $this->pilot($person, enabled: true);
        $status = $this->statusFor('ia-analise-individual');
        $this->assertSame('pilot', $status['state']);
        $this->assertStringContainsString('Piloto: 1 conta.', $status['explanation']);
        $this->assertStringContainsString('alunos fictícios', $status['explanation']);
        $this->assertStringNotContainsString('dados reais autorizados', $status['explanation']);

        $this->pilot($person, enabled: true, realData: true);
        $this->assertStringContainsString('dados reais autorizados', $this->statusFor('ia-analise-individual')['explanation']);
    }

    #[Test]
    public function a_pilot_list_that_admits_nobody_is_not_counted(): void
    {
        $this->individualAnalysisOn();
        $person = User::factory()->create();
        $this->pilot($person, enabled: true);
        config(['lapis.ai.pilot.organization_ids' => '']);

        $this->assertSame('demo_only', $this->statusFor('ia-analise-individual')['state']);
        $this->assertStringContainsString('nenhuma conta reúne as condições', $this->statusFor('ia-analise-individual')['explanation']);
    }

    #[Test]
    public function the_sandbox_counts_only_organizations_still_in_use(): void
    {
        $this->assertSame('off', $this->statusFor('organizacao-de-ensaio')['state']);

        $person = User::factory()->create();
        $organization = $person->personalOrganization()->replicate(['ulid']);
        $organization->forceFill(['sandbox_of_user_id' => $person->id])->save();
        $organization->members()->attach($person, ['joined_at' => now()]);

        $this->assertSame('pilot', $this->statusFor('organizacao-de-ensaio')['state']);
        $this->assertStringContainsString('ativas: 1', $this->statusFor('organizacao-de-ensaio')['explanation']);

        // A retirada tira a pertença.
        $organization->members()->detach($person->id);
        $this->assertSame('off', $this->statusFor('organizacao-de-ensaio')['state']);
    }

    #[Test]
    public function invitations_wait_for_their_own_date_and_for_the_sharing_one(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        config([
            'lapis.personal_collaboration_enabled' => true,
            'lapis.material_sharing_enabled' => true,
            'lapis.legal.material_sharing_effective_from' => '2020-01-01',
            'lapis.legal.material_sharing_invitations_effective_from' => null,
        ]);
        $this->assertSame('off', $this->statusFor('partilha-convites-sem-conta')['state']);

        config(['lapis.legal.material_sharing_invitations_effective_from' => '2027-02-01']);
        $this->assertSame('scheduled', $this->statusFor('partilha-convites-sem-conta')['state']);
        $this->assertStringContainsString('01/02/2027', $this->statusFor('partilha-convites-sem-conta')['explanation']);

        $this->travelTo('2027-02-02 12:00:00');
        $this->assertSame('available', $this->statusFor('partilha-convites-sem-conta')['state']);
        $this->assertSame('available', $this->statusFor('partilha-convites-oposicao')['state']);
    }

    #[Test]
    public function colleague_search_waits_for_the_collaboration_date(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        config([
            'lapis.personal_collaboration_enabled' => true,
            'lapis.legal.personal_collaboration_effective_from' => '2027-03-01',
            'lapis.legal.colleague_search_effective_from' => '2026-12-01',
        ]);

        $status = $this->statusFor('pesquisa-colegas-nome');

        $this->assertSame('scheduled', $status['state']);
        $this->assertStringContainsString('01/03/2027', $status['explanation']);
    }

    #[Test]
    public function the_institution_pool_follows_the_plan_before_the_server(): void
    {
        config(['lapis.ai.pool.organization_monthly' => null]);
        $this->assertSame('off', $this->statusFor('ia-pool-institucional')['state']);

        $version = Plan::query()->where('key', 'institutional')->firstOrFail()->currentVersionOrFail();
        // Uma versão publicada é imutável pela aplicação; o teste escreve-a diretamente.
        DB::table('plan_versions')->where('id', $version->id)->update(['limits' => json_encode(['ai_pool' => ['organization_monthly' => 500]])]);

        $this->assertSame('available', $this->statusFor('ia-pool-institucional')['state']);
    }

    #[Test]
    public function colleague_search_and_ai_follow_every_condition_the_application_checks(): void
    {
        config([
            'lapis.personal_collaboration_enabled' => true,
            'lapis.legal.personal_collaboration_effective_from' => null,
            'lapis.legal.colleague_search_effective_from' => '2020-01-01',
        ]);
        $this->assertSame('off', $this->statusFor('pesquisa-colegas-nome')['state']);

        config(['lapis.legal.personal_collaboration_effective_from' => '2020-01-01']);
        $this->assertSame('available', $this->statusFor('pesquisa-colegas-nome')['state']);
        $this->assertStringContainsString('Pro', $this->statusFor('pesquisa-colegas-nome')['explanation']);

        config(['lapis.ai.driver' => 'fake', 'lapis.ai.budget.monthly_cents' => null]);
        PlatformSetting::current()->forceFill(['ai_enabled_features' => ['help_answer']])->save();
        $this->assertSame('off', $this->statusFor('ia-assistente-ajuda')['state']);
    }

    #[Test]
    public function notes_are_not_copied_into_the_audit_trail(): void
    {
        $this->actingAs($this->admin())->put('/admin/features/sala-de-aula/followup', $this->followup(['notes' => 'texto livre']));

        $event = AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'admin.feature_followup_updated')->sole();
        $this->assertTrue($event->properties['notes_changed']);
        $this->assertStringNotContainsString('texto livre', (string) json_encode($event->properties));
    }

    #[Test]
    public function real_data_can_be_open_to_chosen_accounts_only(): void
    {
        $this->grant('higher_education');
        config([
            'lapis.higher_education.real_data_enabled' => false, 'lapis.higher_education.real_data_organizations' => [987654],
            'lapis.legal.higher_education_conditions_published_on' => '2020-01-01',
        ]);

        $this->assertSame('pilot', $this->statusFor('superior-dados-reais')['state']);

        config(['lapis.higher_education.real_data_organizations' => []]);
        $this->assertSame('off', $this->statusFor('superior-dados-reais')['state']);
    }

    #[Test]
    public function ai_states_come_from_the_switches_and_the_code(): void
    {
        config(['lapis.ai.driver' => 'fake']);
        $this->assertSame('off', $this->statusFor('ia-assistente-ajuda')['state']);

        PlatformSetting::current()->forceFill(['ai_enabled_features' => ['help_answer', 'individual_results_analysis', 'followup_synthesis']])->save();

        $this->assertSame('available', $this->statusFor('ia-assistente-ajuda')['state']);
        $this->assertSame('demo_only', $this->statusFor('ia-analise-individual')['state']);
        // Excluída no código: o que estiver guardado não conta.
        $this->assertSame('blocked', $this->statusFor('ia-sintese-acompanhamento')['state']);

        config(['lapis.ai.driver' => null]);
        $this->assertSame('off', $this->statusFor('ia-assistente-ajuda')['state']);
    }

    #[Test]
    public function a_closed_dependency_closes_and_is_flagged_when_the_switch_is_on(): void
    {
        config([
            'lapis.material_sharing_enabled' => true,
            'lapis.legal.material_sharing_effective_from' => '2020-01-01',
            'lapis.personal_collaboration_enabled' => false,
        ]);

        $status = $this->statusFor('partilha-materiais');
        $this->assertSame('off', $status['state']);
        $this->assertNotEmpty($status['incoherences']);

        config(['lapis.personal_collaboration_enabled' => true]);
        $this->assertSame('available', $this->statusFor('partilha-materiais')['state']);
        $this->assertSame([], $this->statusFor('partilha-materiais')['incoherences']);
    }

    #[Test]
    public function code_disabled_and_unverifiable_features_say_so(): void
    {
        $this->assertSame('blocked', $this->statusFor('registos-recriar-removido')['state']);
        $this->assertSame('unknown', $this->statusFor('plano-institucional')['state']);
        $this->assertSame('platform_only', $this->statusFor('conta-demonstracao-interna')['state']);
    }

    // ------------------------------------------------------------------ O que nunca sai

    #[Test]
    public function no_configured_value_ever_reaches_the_pages_or_the_export(): void
    {
        $secrets = ['PT50-SEGREDO-IBAN', 'ghp_segredo_token', 'dono/repositorio-privado', 'sk-ant-segredo', 987654321];
        config([
            'billing.bank_transfer.iban' => $secrets[0],
            'lapis.support.github.token' => $secrets[1],
            'lapis.support.github.repository' => $secrets[2],
            'lapis.ai.key' => $secrets[3],
            'lapis.higher_education.real_data_organizations' => [$secrets[4]],
            'lapis.classroom.pilot_user_ids' => [$secrets[4]],
        ]);

        $this->actingAs($this->admin());

        $bodies = [
            $this->get('/admin/features')->getContent(),
            $this->get('/admin/features/pagamento-transferencia')->getContent(),
            $this->get('/admin/features/exportar-reporte-github')->getContent(),
            $this->get('/admin/features/superior-dados-reais')->getContent(),
            $this->get('/admin/features/export')->streamedContent(),
        ];

        foreach ($bodies as $body) {
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString((string) $secret, $body);
                $this->assertStringNotContainsString(str_replace('/', '\\/', (string) $secret), $body);
            }
        }
    }

    // ------------------------------------------------------------------ Acompanhamento

    #[Test]
    public function saving_the_follow_up_is_audited_with_before_and_after_and_changes_no_access(): void
    {
        config(['lapis.classroom.enabled' => false, 'lapis.classroom.pilot_user_ids' => []]);
        $admin = $this->admin();

        $this->actingAs($admin)->put('/admin/features/sala-de-aula/followup', $this->followup(['owner_label' => 'Equipa', 'next_step' => 'Ensaiar', 'review_on' => '2027-02-01']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->put('/admin/features/sala-de-aula/followup', $this->followup(['owner_label' => 'Equipa', 'next_step' => 'Decidir', 'review_on' => '2027-02-01']));

        $this->assertSame(1, FeatureFollowup::count());
        $this->assertSame('off', $this->statusFor('sala-de-aula')['state']);

        $events = AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'admin.feature_followup_updated')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertNull($events[1]->organization_id);
        $this->assertSame($admin->id, $events[1]->causer_id);
        $this->assertSame(['next_step' => 'Ensaiar'], $events[1]->properties['before']);
        $this->assertSame(['next_step' => 'Decidir'], $events[1]->properties['after']);

        $this->get('/admin/features/sala-de-aula')->assertInertia(
            fn (AssertableInertia $page) => $page->where('feature.followup.next_step', 'Decidir')
                ->has('history', 2)->where('history.0.author', $admin->name)->where('history.0.changes.0.field', 'Próximo passo'),
        );
    }

    #[Test]
    public function suspending_needs_a_reason_and_unknown_features_are_refused(): void
    {
        $this->actingAs($this->admin());

        $this->put('/admin/features/sala-de-aula/followup', $this->followup(['decision_state' => 'suspended']))->assertSessionHasErrors('reason');
        $this->put('/admin/features/sala-de-aula/followup', $this->followup(['priority' => 'urgente']))->assertSessionHasErrors('priority');
        $this->put('/admin/features/nao-existe/followup', $this->followup())->assertNotFound();

        $this->assertSame(0, FeatureFollowup::count());
    }

    // ------------------------------------------------------------------ Indicadores, filtros, CSV

    /** @return list<string> */
    private function ids(TestResponse $response): array
    {
        return array_column($response->viewData('page')['props']['rows'], 'id');
    }

    #[Test]
    public function the_two_highlighted_filters_and_the_search_narrow_the_list(): void
    {
        config(['lapis.classroom.enabled' => false, 'lapis.classroom.pilot_user_ids' => []]);
        $this->actingAs($this->admin());
        $this->put('/admin/features/sala-de-aula/followup', $this->followup(['decision_state' => 'awaiting_decision']));

        $this->assertSame(['sala-de-aula'], $this->ids($this->get('/admin/features?view=awaiting')));

        $unavailable = $this->ids($this->get('/admin/features?view=unavailable'));
        $this->assertContains('sala-de-aula', $unavailable);
        $this->assertNotContains('aulas-sumarios', $unavailable);

        $this->assertSame(['sala-de-aula', 'modo-projecao'], $this->ids($this->get('/admin/features?q=sala+de+aula')));
        $this->assertContains('aulas-sumarios', $this->ids($this->get('/admin/features?plan=pro')));
        $this->assertNotContains('aulas-sumarios', $this->ids($this->get('/admin/features?plan=base')));
    }

    #[Test]
    public function the_indicator_counts_match_the_filtered_lists(): void
    {
        $this->actingAs($this->admin());
        $indicators = $this->get('/admin/features')->viewData('page')['props']['indicators'];

        foreach ($indicators as $indicator) {
            $view = $indicator['key'] === 'total' ? '' : $indicator['key'];
            $this->assertCount($indicator['count'], $this->ids($this->get('/admin/features?view='.$view)), $indicator['key']);
        }
    }

    #[Test]
    public function a_justified_suspension_is_not_counted_as_forgotten_until_its_review_date(): void
    {
        config(['lapis.classroom.enabled' => false, 'lapis.classroom.pilot_user_ids' => []]);
        $this->travelTo('2027-01-02 12:00:00');
        $this->actingAs($this->admin());
        $this->put('/admin/features/sala-de-aula/followup', $this->followup(['decision_state' => 'suspended', 'reason' => 'Aguarda ensaio', 'review_on' => '2027-06-01']));

        $this->travelTo('2027-04-01 12:00:00');
        $this->assertNotContains('sala-de-aula', $this->ids($this->get('/admin/features?view=stale')));

        $this->travelTo('2027-07-01 12:00:00');
        $this->assertContains('sala-de-aula', $this->ids($this->get('/admin/features?view=stale')));
        $this->assertContains('sala-de-aula', $this->ids($this->get('/admin/features?review=overdue')));
    }

    #[Test]
    public function the_export_carries_the_filtered_rows_and_neutralises_formulas(): void
    {
        $this->actingAs($this->admin());
        $this->put('/admin/features/sala-de-aula/followup', $this->followup(['decision_state' => 'awaiting_decision', 'next_step' => '=HYPERLINK("x")']));

        $response = $this->get('/admin/features/export?view=awaiting')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('Sala de Aula', $lines[1]);
        $this->assertStringContainsString("'=HYPERLINK", $lines[1]);
    }

    // ------------------------------------------------------------------ Importação do acompanhamento

    private function seedFile(array $features): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'acompanhamento');
        file_put_contents($path, (string) json_encode(['version' => 1, 'features' => $features]));

        return $path;
    }

    private ?string $importer = null;

    private function importer(): string
    {
        return $this->importer ??= $this->admin()->email;
    }

    /** @param  array<int, array<string, mixed>>  $features */
    private function import(array $features, bool $overwrite = false): int
    {
        return Artisan::call('lapis:feature-catalog:import-followups', ['file' => $this->seedFile($features), '--author' => $this->importer(), '--overwrite' => $overwrite]);
    }

    private function auditCount(): int
    {
        return AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'admin.feature_followup_updated')->count();
    }

    #[Test]
    public function overwriting_cannot_leave_a_suspension_without_its_reason(): void
    {
        $this->assertSame(0, $this->import([['id' => 'sala-de-aula', 'decision_state' => 'suspended', 'reason' => 'Aguarda ensaio']]));

        $this->assertSame(1, $this->import([['id' => 'sala-de-aula', 'reason' => null]], overwrite: true));
        $this->assertSame('Aguarda ensaio', FeatureFollowup::query()->value('reason'));

        // Situação omitida ou `null`: fica a gravada.
        $this->assertSame(0, $this->import([['id' => 'sala-de-aula', 'decision_state' => null, 'next_step' => 'Rever']], overwrite: true));
        $this->assertSame(['suspended', 'Rever'], [FeatureFollowup::query()->value('decision_state'), FeatureFollowup::query()->value('next_step')]);

        // Mudar a situação para suspensa aproveita a justificação já gravada.
        $this->assertSame(0, $this->import([['id' => 'sala-de-aula', 'decision_state' => 'abandoned']], overwrite: true));
        $this->assertSame(1, $this->import([['id' => 'aulas-sumarios', 'decision_state' => 'abandoned']], overwrite: true));
        $this->assertSame(1, FeatureFollowup::count());
    }

    /** @return array<string, array{string}> */
    public static function invisibleBlanks(): array
    {
        return ['nbsp' => ["\u{00A0}"], 'ideográfico' => ["\u{3000}"], 'em space' => ["\u{2003}"], 'largura zero' => ["\u{200B}"]];
    }

    #[Test]
    #[DataProvider('invisibleBlanks')]
    public function invisible_blanks_are_blank_too(string $blank): void
    {
        $this->assertSame(1, $this->import([['id' => 'sala-de-aula', 'next_step' => $blank]]));
        $this->assertSame(0, FeatureFollowup::count());
    }

    #[Test]
    public function an_orphan_record_cannot_be_overwritten_without_being_described(): void
    {
        FeatureFollowup::query()->insert(['feature_id' => 'saiu-do-catalogo', 'decision_state' => 'none', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(1, $this->import([['id' => 'saiu-do-catalogo', 'next_step' => 'x']], overwrite: true));
        $this->assertStringContainsString('indique name, area e development', Artisan::output());
        $this->assertNull(FeatureFollowup::query()->value('next_step'));

        $this->assertSame(0, $this->import([['id' => 'saiu-do-catalogo', 'name' => 'Antiga', 'area' => 'Avaliação', 'development' => 'partial', 'next_step' => 'x']], overwrite: true));
    }

    #[Test]
    public function blank_or_malformed_values_are_refused_with_a_message(): void
    {
        foreach ([['review_on' => ' '], ['next_step' => "  \t "], ['review_on' => '31/12/2027'], ['review_on' => 20271231]] as $bad) {
            $this->assertSame(1, $this->import([['id' => 'sala-de-aula', ...$bad]]));
            $this->assertStringContainsString('Nada foi gravado', Artisan::output());
        }

        $this->assertSame(0, FeatureFollowup::count());
    }

    #[Test]
    public function only_a_dry_run_goes_without_an_author(): void
    {
        $file = $this->seedFile([['id' => 'sala-de-aula', 'next_step' => 'x']]);

        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $file])->assertFailed();
        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $file, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, FeatureFollowup::count());
    }

    #[Test]
    public function a_record_without_author_is_told_apart_from_a_removed_author(): void
    {
        app(RecordFeatureFollowup::class)->handle('sala-de-aula', ['next_step' => 'x'], null);
        $author = $this->admin();
        app(RecordFeatureFollowup::class)->handle('sala-de-aula', ['next_step' => 'y'], $author);

        $this->actingAs($this->admin())->get('/admin/features/sala-de-aula')->assertInertia(
            fn (AssertableInertia $page) => $page->where('history.0.by_command', false)->where('history.1.by_command', true)->where('history.1.author', null),
        );
    }

    #[Test]
    public function reserved_and_malformed_ids_are_refused(): void
    {
        foreach (['export', "sala-de-aula\n"] as $id) {
            $this->assertSame(1, $this->import([['id' => $id, 'name' => 'x', 'area' => 'y', 'development' => 'study']]), $id);
        }

        $this->assertSame(0, FeatureFollowup::count());
    }

    #[Test]
    public function overwriting_a_line_outside_the_catalogue_needs_only_the_follow_up_fields(): void
    {
        $this->assertSame(1, $this->import([['id' => 'ideia-ficticia', 'next_step' => 'x']], overwrite: true));
        $this->assertStringContainsString('para o criar indique name, area e development', Artisan::output());

        $this->assertSame(0, $this->import([['id' => 'ideia-ficticia', 'name' => 'Ideia', 'area' => 'Avaliação', 'development' => 'study']]));
        $this->assertSame(0, $this->import([['id' => 'ideia-ficticia', 'next_step' => 'Avaliar']], overwrite: true));
        $this->assertSame(['Ideia', 'Avaliar'], [FeatureFollowup::query()->value('name'), FeatureFollowup::query()->value('next_step')]);

        // Nem por `null` se apaga o que descreve a linha.
        $this->assertSame(1, $this->import([['id' => 'ideia-ficticia', 'name' => null]], overwrite: true));
        $this->assertSame('Ideia', FeatureFollowup::query()->value('name'));
    }

    #[Test]
    public function the_person_in_charge_is_not_copied_into_the_audit_trail(): void
    {
        $this->actingAs($this->admin())->put('/admin/features/sala-de-aula/followup', $this->followup(['owner_label' => 'Equipa de ensaio']));

        $event = AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'admin.feature_followup_updated')->sole();
        $this->assertTrue($event->properties['owner_changed']);
        $this->assertStringNotContainsString('Equipa de ensaio', (string) json_encode($event->properties));
        $this->get('/admin/features/sala-de-aula')->assertInertia(fn (AssertableInertia $page) => $page->where('history.0.changes.0.field', 'Responsável'));
    }

    /** Mete uma linha na tabela no instante anterior à primeira inserção, como faria outro pedido. */
    private function raceTheFirstInsert(): void
    {
        $done = false;
        DB::beforeExecuting(function (string $sql) use (&$done): void {
            if (! $done && str_starts_with($sql, 'insert') && str_contains($sql, 'feature_followups')) {
                $done = true;
                DB::table('feature_followups')->insert(['feature_id' => 'sala-de-aula', 'decision_state' => 'none', 'next_step' => 'De outro pedido', 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    #[Test]
    public function a_simultaneous_first_save_does_not_break(): void
    {
        $this->raceTheFirstInsert();

        $this->actingAs($this->admin())->put('/admin/features/sala-de-aula/followup', $this->followup(['next_step' => 'Deste']))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['Deste'], FeatureFollowup::query()->pluck('next_step')->all());
    }

    #[Test]
    public function the_import_never_overwrites_a_record_created_meanwhile(): void
    {
        $this->importer();
        $this->raceTheFirstInsert();

        $this->assertSame(0, $this->import([['id' => 'sala-de-aula', 'next_step' => 'Do ficheiro']]));
        $this->assertSame('De outro pedido', FeatureFollowup::query()->value('next_step'));
        $this->assertSame(0, $this->auditCount());
    }

    /** @return array<string, array{string, string, string}> */
    public static function badDates(): array
    {
        return [
            'colaboração' => ['lapis.legal.personal_collaboration_effective_from', 'pesquisa-colegas-nome', '2020-01-01 '],
            'partilha' => ['lapis.legal.material_sharing_effective_from', 'partilha-materiais', '1/1/2020'],
            'superior, textos' => ['lapis.legal.higher_education_effective_from', 'superior-autoativacao', '2020-01-01T00:00'],
            'superior, período' => ['lapis.higher_education.experimental_until', 'superior-autoativacao', '2027-13-01'],
            'fundador' => ['billing.founder.deadline', 'condicao-fundador', 'trinta de março'],
            'área experimental' => ['lapis.experimental_areas.accompaniment.until', 'ee-inclusao', '31/08/2027'],
            'área, textos' => ['lapis.legal.special_education_effective_from', 'ee-inclusao', '1/1/2027'],
            'condições do superior' => ['lapis.legal.higher_education_conditions_published_on', 'superior-dados-reais', 'ontem'],
        ];
    }

    #[Test]
    #[DataProvider('badDates')]
    public function a_date_the_application_rejects_shows_as_off_and_invalid(string $key, string $feature, string $value): void
    {
        config([
            'lapis.personal_collaboration_enabled' => true,
            'lapis.material_sharing_enabled' => true,
            'lapis.higher_education.self_service_enabled' => true,
            'lapis.higher_education.experimental_until' => '2099-08-31',
            'lapis.legal.higher_education_effective_from' => '2020-01-01',
            'lapis.legal.colleague_search_effective_from' => '2020-01-01',
            'lapis.experimental_areas.accompaniment.activation' => 'self_service',
            'lapis.higher_education.real_data_enabled' => true,
            // Sem data dos textos gerais, para as condições dependerem só da sua.
            ...($feature === 'superior-dados-reais' ? ['lapis.legal.higher_education_effective_from' => null] : []),
            $key => $value,
        ]);

        $status = $this->statusFor($feature);

        $this->assertSame('off', $status['state']);
        $this->assertStringContainsString('data inválida', $status['explanation']);
    }

    #[Test]
    public function the_local_file_brings_decisions_and_what_is_not_in_the_application(): void
    {
        $file = $this->seedFile([
            ['id' => 'sala-de-aula', 'decision_state' => 'awaiting_decision', 'reason_category' => 'product'],
            ['id' => 'ideia-ficticia', 'name' => 'Ideia fictícia', 'area' => 'Avaliação', 'description' => 'Só um exemplo.', 'development' => 'study', 'decision_state' => 'awaiting_decision'],
        ]);
        $admin = $this->admin();

        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $file, '--author' => $admin->email])->assertSuccessful();

        $this->assertSame(2, FeatureFollowup::count());
        $events = AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'admin.feature_followup_updated')->get();
        $this->assertCount(2, $events);
        $this->assertSame([$admin->id, $admin->id], $events->pluck('causer_id')->all());

        $this->actingAs($admin);
        $this->assertEqualsCanonicalizing(['sala-de-aula', 'ideia-ficticia'], $this->ids($this->get('/admin/features?view=awaiting')));
        $this->assertContains('ideia-ficticia', $this->ids($this->get('/admin/features?view=in_development')));
        $this->get('/admin/features/ideia-ficticia')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->where('feature.private', true)->where('feature.state', 'not_published'),
        );
        $this->put('/admin/features/ideia-ficticia/followup', $this->followup(['next_step' => 'Avaliar']))->assertSessionHasNoErrors();
        $this->assertSame('Ideia fictícia', FeatureFollowup::where('feature_id', 'ideia-ficticia')->value('name'));
    }

    #[Test]
    public function importing_again_changes_nothing_and_never_overwrites_unless_asked(): void
    {
        $file = $this->seedFile([['id' => 'sala-de-aula', 'next_step' => 'Do ficheiro']]);
        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $file, '--author' => $this->importer()])->assertSuccessful();
        FeatureFollowup::query()->update(['next_step' => 'Escrito no Backoffice']);

        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $file, '--author' => $this->importer()])->assertSuccessful();
        $this->assertSame('Escrito no Backoffice', FeatureFollowup::query()->value('next_step'));
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'admin.feature_followup_updated')->count());

        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $file, '--overwrite' => true, '--author' => $this->importer()])->assertSuccessful();
        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $file, '--overwrite' => true, '--author' => $this->importer()])->assertSuccessful();
        $this->assertSame('Do ficheiro', FeatureFollowup::query()->value('next_step'));
        $this->assertSame(2, AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'admin.feature_followup_updated')->count());
    }

    #[Test]
    public function a_line_that_has_since_entered_the_catalogue_keeps_only_its_follow_up(): void
    {
        $file = $this->seedFile([
            ['id' => 'sala-de-aula', 'name' => 'Nome antigo', 'area' => 'Antiga', 'development' => 'branch', 'next_step' => 'Ensaiar'],
            ['id' => 'aulas-sumarios', 'name' => 'Só descrição', 'area' => 'Aulas', 'development' => 'study'],
        ]);

        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $file, '--author' => $this->importer()])->assertSuccessful();

        $followup = FeatureFollowup::query()->sole();
        $this->assertSame(['sala-de-aula', null, 'Ensaiar'], [$followup->feature_id, $followup->name, $followup->next_step]);
    }

    #[Test]
    public function one_bad_entry_imports_nothing_and_a_dry_run_writes_nothing(): void
    {
        $good = ['id' => 'sala-de-aula', 'next_step' => 'x'];

        foreach ([['id' => 'aulas-sumarios', 'priority' => ''], ['id' => 'aulas-sumarios', 'review_on' => ''], ['id' => 'sem-nome-nem-catalogo'], ['id' => 'aulas-sumarios', 'decision_state' => 'suspended'], ['id' => 'aulas-sumarios', 'coluna' => 'x']] as $bad) {
            $this->artisan('lapis:feature-catalog:import-followups', ['file' => $this->seedFile([$good, $bad]), '--author' => $this->importer()])->assertFailed();
        }

        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $this->seedFile([$good]), '--author' => 'ninguem@exemplo.test'])->assertFailed();
        $this->artisan('lapis:feature-catalog:import-followups', ['file' => $this->seedFile([$good]), '--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, FeatureFollowup::count());
    }

    #[Test]
    public function colleague_collaboration_says_what_inviting_requires_and_real_data_is_never_for_everyone(): void
    {
        config(['lapis.personal_collaboration_enabled' => true]);
        $this->assertStringContainsString('Convidar exige o plano Pro', $this->statusFor('colaboracao-pessoal')['explanation']);

        $this->grant('higher_education');
        config(['lapis.higher_education.real_data_enabled' => true, 'lapis.legal.higher_education_conditions_published_on' => '2020-01-01']);
        $this->assertSame('pilot', $this->statusFor('superior-dados-reais')['state']);
        $this->assertStringContainsString('não às que se ativaram sozinhas', $this->statusFor('superior-dados-reais')['explanation']);
    }

    // ------------------------------------------------------------------ Custo

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return ['lista' => ['/admin/features'], 'ficha' => ['/admin/features/partilha-materiais']];
    }

    #[Test]
    #[DataProvider('pages')]
    public function the_number_of_queries_does_not_grow_with_the_data(string $url): void
    {
        $admin = $this->admin();
        $count = function () use ($url, $admin): int {
            $this->app->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->put('/admin/features/aulas-sumarios/followup', $this->followup());
        $this->actingAs($admin)->put('/admin/features/aulas-sumarios/followup', $this->followup(['next_step' => 'a']));
        $count();
        $before = $count();

        foreach (['sala-de-aula', 'turma-demonstracao', 'partilha-materiais', 'superior-modulo'] as $feature) {
            $this->put("/admin/features/{$feature}/followup", $this->followup(['next_step' => 'b']));
        }

        $this->grant('higher_education');
        $this->grant('accompaniment');

        $this->assertSame($before, $count());
        $this->assertLessThan(30, $before);
    }
}

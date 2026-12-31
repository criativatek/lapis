<?php

namespace Tests\Feature\Ai;

use App\Actions\Ai\SwitchOrganizationAi;
use App\Http\Controllers\HelpAssistantController;
use App\Models\AiUsageEvent;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUseCase;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\LiftsAiUseCaseLock;
use Tests\TestCase;

/**
 * Desligar toda a IA de uma organização, a pedido dela, e voltar a ligá-la.
 *
 * O que se prova: desligada, cada funcionalidade de IA — o assistente da ajuda
 * incluído — recusa com `not_entitled` para essa organização e continua a
 * funcionar nas outras; ligar outra vez repõe o comportamento e as exceções que
 * lá estavam antes; é idempotente; fica no trilho com motivo e autor, que só o
 * Backoffice mostra; o utilizador lê uma indicação neutra «por Lapispro»; e só a
 * plataforma o pode fazer.
 */
class OrganizationAiSwitchTest extends TestCase
{
    use LiftsAiUseCaseLock;
    use RefreshDatabase;

    // ASCII de propósito: o Inertia serializa a página com `json_encode` sem
    // opções, e um nome com acentos sairia escapado (`\u00ed`), tornando vazia
    // a verificação de que não aparece.
    private const ADMIN_NAME = 'Operadora Ficticia Plataforma Distintiva';

    private const REASON = 'Pedido escrito da direção, motivo interno distintivo.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->liftAiUseCaseLock();

        config(['lapis.ai.driver' => 'fake', 'lapis.ai.model' => 'modelo-de-teste']);
        $this->travelTo(Carbon::parse('2026-06-01 10:00'));
    }

    #[Test]
    public function every_ai_feature_is_refused_with_not_entitled_only_in_the_switched_off_organization(): void
    {
        [$teacher, $organization] = $this->teacherOn('pro');
        [$other, $otherOrganization] = $this->teacherOn('pro');

        $this->assertTrue(app(SwitchOrganizationAi::class)->off($organization, $this->admin(), self::REASON));

        // As funcionalidades que a outra organização tem de facto (as que estão
        // fechadas para toda a gente, por caso de uso, ficam de fora: não são
        // esta regra). Uma por cada capacidade, o assistente da ajuda incluído.
        $this->enter($otherOrganization);
        $useCases = array_values(array_filter(
            $this->engineUseCases(),
            fn (AiUseCase $useCase): bool => app(AiGateway::class)->unavailableReasonFor($useCase, new SchoolClass) === null,
        ));
        $capabilities = array_values(array_unique(array_map(fn (AiUseCase $useCase): string => (string) $useCase->capability()?->value, $useCases)));
        sort($capabilities);
        $this->assertSame(
            ['ai_assessment', 'ai_followup', 'ai_pedagogical_analysis', 'ai_reports', 'ai_strategies', 'help_assistant'],
            $capabilities,
        );

        foreach ($useCases as $useCase) {
            $this->enter($organization);
            $this->assertSame(AiUnavailable::ORGANIZATION_OFF, app(AiGateway::class)->unavailableReasonFor($useCase, new SchoolClass), $useCase->value);

            try {
                app(AiGateway::class)->ask($this->ask($useCase), $teacher);
                $this->fail("A organização desligada fez um pedido de {$useCase->value}.");
            } catch (AiUnavailable $exception) {
                $this->assertSame(AiUnavailable::ORGANIZATION_OFF, $exception->reason(), $useCase->value);
                $this->assertSame('A IA está desligada nesta organização, a pedido.', $exception->publicMessage(), $useCase->value);
            }

            // E na outra organização, a mesma funcionalidade responde.
            $this->enter($otherOrganization);
            $this->assertNull(app(AiGateway::class)->unavailableReasonFor($useCase, new SchoolClass), $useCase->value);
            app(AiGateway::class)->ask($this->ask($useCase), $other);
        }

        $refused = AiUsageEvent::query()->withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->get();
        $this->assertCount(count($useCases), $refused);
        $this->assertSame(['not_entitled'], $refused->pluck('error_category')->unique()->values()->all());
        $this->assertSame(0, AiUsageEvent::query()->withoutGlobalScope('organization')
            ->where('organization_id', $otherOrganization->getKey())->where('error_category', 'not_entitled')->count());
    }

    #[Test]
    public function switching_back_on_restores_the_behaviour_and_the_overrides_that_were_there(): void
    {
        [$teacher, $organization] = $this->teacherOn('base');

        // Uma concessão que já existia numa das chaves: tem de voltar tal como estava.
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'module_id' => Module::where('key', 'ai_assessment')->firstOrFail()->getKey(),
            'enabled' => true,
            'reason' => 'Piloto fictício.',
            'ends_at' => Carbon::parse('2026-12-31 23:59:59'),
        ]);
        app(Entitlements::class)->flush();
        $this->enter($organization);
        $this->assertNull(app(AiGateway::class)->unavailableReasonFor(AiUseCase::AssessmentAnalysis, new SchoolClass));
        $this->assertNull(app(AiGateway::class)->unavailableReasonFor(AiUseCase::HelpAnswer, new SchoolClass));

        $switch = app(SwitchOrganizationAi::class);
        $switch->off($organization, $this->admin(), self::REASON);
        $this->assertSame(7, $this->overridesOf($organization)->count());
        $this->enter($organization);
        $this->assertSame(AiUnavailable::ORGANIZATION_OFF, app(AiGateway::class)->unavailableReasonFor(AiUseCase::AssessmentAnalysis, new SchoolClass));
        $this->assertSame(AiUnavailable::ORGANIZATION_OFF, app(AiGateway::class)->unavailableReasonFor(AiUseCase::HelpAnswer, new SchoolClass));

        $this->assertTrue($switch->on($organization, $this->admin(), 'A organização pediu para voltar a ter IA.'));
        $this->enter($organization);
        $this->assertNull(app(AiGateway::class)->unavailableReasonFor(AiUseCase::AssessmentAnalysis, new SchoolClass));
        $this->assertNull(app(AiGateway::class)->unavailableReasonFor(AiUseCase::HelpAnswer, new SchoolClass));
        app(AiGateway::class)->ask($this->ask(AiUseCase::HelpAnswer), $teacher);

        $left = $this->overridesOf($organization);
        $this->assertCount(1, $left, 'só a concessão anterior');
        $this->assertTrue($left->sole()->enabled);
        $this->assertSame('Piloto fictício.', $left->sole()->reason);
        $this->assertSame('2026-12-31 23:59:59', $left->sole()->ends_at?->toDateTimeString());
    }

    #[Test]
    public function it_is_idempotent_in_both_directions(): void
    {
        [, $organization] = $this->teacherOn('pro');
        $switch = app(SwitchOrganizationAi::class);
        $admin = $this->admin();

        $this->assertFalse($switch->on($organization, $admin, 'Ligar o que não foi desligado.'));
        $this->assertTrue($switch->off($organization, $admin, self::REASON));
        $this->assertFalse($switch->off($organization, $admin, 'Outra vez.'));
        $this->assertTrue($switch->on($organization, $admin, 'Ligar outra vez.'));
        $this->assertFalse($switch->on($organization, $admin, 'E outra vez.'));

        $this->assertSame(1, $this->events($organization, SwitchOrganizationAi::SWITCHED_OFF_EVENT)->count());
        $this->assertSame(1, $this->events($organization, SwitchOrganizationAi::SWITCHED_ON_EVENT)->count());
        $this->assertSame(0, $this->overridesOf($organization)->count());
    }

    #[Test]
    public function the_trail_keeps_reason_and_author_and_the_user_reads_a_neutral_line(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $admin = $this->admin();

        app(SwitchOrganizationAi::class)->off($organization, $admin, self::REASON);

        $event = $this->events($organization, SwitchOrganizationAi::SWITCHED_OFF_EVENT)->sole();
        $this->assertSame($admin->getKey(), $event->causer_id);
        $this->assertSame(self::REASON, $event->properties['reason']);
        $this->assertSame('backoffice', $event->properties['channel']);
        $this->assertSame(SwitchOrganizationAi::SWITCHED_OFF_SUMMARY, $event->summary);

        $response = $this->actingAs($owner)->withSession(['organization_id' => $organization->id])->get('/activity/organization');
        $response->assertOk()->assertInertia(fn (Assert $page) => $page->where('events', fn ($events): bool => collect($events)->contains(
            fn (array $entry): bool => $entry['event'] === SwitchOrganizationAi::SWITCHED_OFF_EVENT
                && $entry['causer'] === SwitchOrganizationAi::PLATFORM_AUTHOR
                && $entry['summary'] === SwitchOrganizationAi::SWITCHED_OFF_SUMMARY,
        )));
        $this->assertStringNotContainsString(self::ADMIN_NAME, $response->getContent());
        $this->assertStringNotContainsString('motivo interno distintivo', $response->getContent());

        // No Backoffice, o estado, o motivo e o autor.
        $this->actingAs($admin)->get('/admin/commercial/'.$organization->ulid)
            ->assertInertia(fn (Assert $page) => $page
                ->where('aiSwitch.off', true)
                ->where('aiSwitch.by', self::ADMIN_NAME)
                ->where('aiSwitch.reason', self::REASON)
                ->where('audit', fn ($events): bool => collect($events)->contains(
                    fn (array $entry): bool => $entry['event'] === SwitchOrganizationAi::SWITCHED_OFF_EVENT && $entry['causer'] === self::ADMIN_NAME,
                )));
    }

    #[Test]
    public function only_a_platform_admin_can_switch_and_a_reason_is_required(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $admin = $this->admin();

        foreach ([$owner, User::factory()->create()] as $user) {
            foreach (['off', 'on'] as $direction) {
                $this->actingAs($user)->post('/admin/commercial/'.$organization->ulid.'/ai/'.$direction, ['reason' => self::REASON])->assertForbidden();
            }

            // E a policy, por si só (para um caminho que não passe pela rota).
            $this->assertFalse($user->can('switchAi', $organization));
        }

        $this->assertTrue($admin->can('switchAi', $organization));

        $this->assertFalse(app(SwitchOrganizationAi::class)->isOff($organization));

        $this->actingAs($admin)->post('/admin/commercial/'.$organization->ulid.'/ai/off', ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertFalse(app(SwitchOrganizationAi::class)->isOff($organization));

        $this->actingAs($admin)->post('/admin/commercial/'.$organization->ulid.'/ai/off', ['reason' => self::REASON])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(app(SwitchOrganizationAi::class)->isOff($organization));

        $this->actingAs($admin)->post('/admin/commercial/'.$organization->ulid.'/ai/on', ['reason' => 'A organização pediu de volta.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse(app(SwitchOrganizationAi::class)->isOff($organization));
    }

    #[Test]
    public function the_command_simulates_applies_and_prints_no_personal_data(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $organization->forceFill(['name' => 'Escola Fictícia Distintiva'])->save();

        $this->assertSame(0, Artisan::call('lapis:organization-ai', ['--organization' => $organization->ulid, '--off' => true, '--reason' => self::REASON]));
        $output = Artisan::output();
        $this->assertStringContainsString('resultado=simulacao acao=off alteraria=1', $output);
        $this->assertFalse(app(SwitchOrganizationAi::class)->isOff($organization));

        $this->assertSame(0, Artisan::call('lapis:organization-ai', ['--organization' => (string) $organization->getKey(), '--off' => true, '--reason' => self::REASON, '--apply' => true]));
        $output .= Artisan::output();
        $this->assertStringContainsString('depois: organizacao_id='.$organization->getKey().' estado=off ia_desligada=1 chaves_fechadas=7 excecoes_ia=7 excecoes_desta_acao=7', $output);
        $this->assertTrue(app(SwitchOrganizationAi::class)->isOff($organization));
        $this->assertNull($this->events($organization, SwitchOrganizationAi::SWITCHED_OFF_EVENT)->sole()->causer_id);

        $this->assertSame(0, Artisan::call('lapis:organization-ai', ['--organization' => $organization->ulid, '--on' => true, '--reason' => 'Ligar outra vez.', '--apply' => true]));
        $output .= Artisan::output();
        $this->assertFalse(app(SwitchOrganizationAi::class)->isOff($organization));

        foreach (['Escola Fictícia Distintiva', $owner->name, $owner->email, self::REASON] as $personal) {
            $this->assertStringNotContainsString($personal, $output);
        }

        $this->assertSame(2, Artisan::call('lapis:organization-ai', ['--organization' => $organization->ulid, '--off' => true, '--on' => true, '--reason' => self::REASON]));
        $this->assertSame(2, Artisan::call('lapis:organization-ai', ['--organization' => $organization->ulid, '--off' => true]));
        $this->assertSame(1, Artisan::call('lapis:organization-ai', ['--organization' => '01ZZZZZZZZZZZZZZZZZZZZZZZZ', '--off' => true, '--reason' => self::REASON]));
    }

    #[Test]
    public function the_module_keys_are_derived_from_the_ai_catalogue(): void
    {
        $this->assertEqualsCanonicalizing(
            ['help_assistant', 'ai_pedagogical_analysis', 'ai_assessment', 'ai_followup', 'ai_strategies', 'ai_reports', 'ai_assistance'],
            SwitchOrganizationAi::moduleKeys(),
        );
    }

    #[Test]
    public function an_organization_switched_off_by_hand_before_shows_partial_and_switching_on_says_so(): void
    {
        [, $organization] = $this->teacherOn('pro');
        $switch = app(SwitchOrganizationAi::class);

        // Antes deste botão, desligava-se à mão, com outro motivo, em todas as chaves.
        foreach (SwitchOrganizationAi::moduleKeys() as $key) {
            OrganizationModuleOverride::withoutGlobalScope('organization')->create([
                'organization_id' => $organization->getKey(),
                'module_id' => Module::where('key', $key)->firstOrFail()->getKey(),
                'enabled' => false,
                'reason' => 'Desligada à mão.',
            ]);
        }
        app(Entitlements::class)->flush();

        $this->assertSame(['state' => 'partial', 'ours' => 0, 'blocked' => 7, 'total' => 7], $switch->state($organization));
        $this->assertFalse($switch->on($organization, $this->admin(), 'Nada desta ação para ligar.'));

        $this->assertTrue($switch->off($organization, $this->admin(), self::REASON));
        $this->assertSame('off', $switch->state($organization)['state']);

        // Ligar repõe as exceções à mão: a IA continua fechada, e o trilho não diz «disponível».
        $this->assertTrue($switch->on($organization, $this->admin(), 'A organização pediu de volta.'));
        $this->assertSame(['state' => 'partial', 'ours' => 0, 'blocked' => 7, 'total' => 7], $switch->state($organization));
        $on = $this->events($organization, SwitchOrganizationAi::SWITCHED_ON_EVENT)->sole();
        $this->assertSame(SwitchOrganizationAi::SWITCHED_ON_PARTIAL_SUMMARY, $on->summary);
        $this->assertCount(7, $on->properties['still_blocked']);
        $this->assertSame(7, $this->overridesOf($organization)->where('reason', 'Desligada à mão.')->count());
    }

    #[Test]
    public function switching_off_twice_after_a_tampered_key_keeps_the_original_grant(): void
    {
        [, $organization] = $this->teacherOn('base');
        $switch = app(SwitchOrganizationAi::class);
        $assessment = Module::where('key', 'ai_assessment')->firstOrFail();

        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'module_id' => $assessment->getKey(),
            'enabled' => true,
            'reason' => 'Concessão fictícia.',
        ]);

        $switch->off($organization, $this->admin(), self::REASON);

        // Alguém apaga à mão uma das outras exceções: o estado passa a parcial.
        OrganizationModuleOverride::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('module_id', Module::where('key', 'ai_reports')->firstOrFail()->getKey())
            ->delete();
        app(Entitlements::class)->flush();
        $this->assertSame('partial', $switch->state($organization)['state']);

        // Desligar outra vez não esquece a concessão que a primeira vez guardou.
        $this->assertTrue($switch->off($organization, $this->admin(), 'Fechar a chave que faltava.'));
        $this->assertTrue($switch->on($organization, $this->admin(), 'Ligar.'));

        $left = $this->overridesOf($organization);
        $this->assertCount(1, $left);
        $this->assertTrue($left->sole()->enabled);
        $this->assertSame('Concessão fictícia.', $left->sole()->reason);
        $this->assertSame('plan', $switch->state($organization)['state']);
    }

    #[Test]
    public function an_exempt_account_and_a_temporary_grant_stay_switched_off(): void
    {
        [$teacher, $organization] = $this->teacherOn('base');

        // Uma concessão temporária da análise pedagógica (fora do Base).
        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            $grant = CapabilityGrant::query()->create([
                'source' => 'direct',
                'reason' => 'Concessão fictícia.',
                'starts_at' => now()->subDay(),
                'expires_at' => now()->addMonth(),
            ]);
            $grant->modules()->attach(Module::where('key', 'ai_pedagogical_analysis')->firstOrFail()->getKey());
            unset($organization);
        });

        $this->actingAs($teacher);
        $this->enter($organization);
        $this->assertNull(app(AiGateway::class)->unavailableReasonFor(AiUseCase::PedagogicalAnalysis, new SchoolClass));

        app(SwitchOrganizationAi::class)->off($organization, $this->admin(), self::REASON);

        $this->actingAs($teacher);
        $this->enter($organization);
        $this->assertSame(AiUnavailable::ORGANIZATION_OFF, app(AiGateway::class)->unavailableReasonFor(AiUseCase::PedagogicalAnalysis, new SchoolClass));
        $this->assertSame(AiUnavailable::ORGANIZATION_OFF, app(AiGateway::class)->unavailableReasonFor(AiUseCase::HelpAnswer, new SchoolClass));

        try {
            app(AiGateway::class)->ask($this->ask(AiUseCase::PedagogicalAnalysis), $teacher);
            $this->fail('a concessão temporária abriu a IA desligada');
        } catch (AiUnavailable $exception) {
            $this->assertSame(AiUnavailable::ORGANIZATION_OFF, $exception->reason());
        }

        // Uma conta excecionada não precisa de plano — mas uma organização que pediu
        // para desligar fica desligada também para ela.
        [$exempt, $exemptOrganization] = $this->teacherOn('base');
        config(['lapis.ai.budget.exempt_user_ids' => (string) $exempt->getKey()]);
        $this->actingAs($exempt);
        $this->enter($exemptOrganization);
        $this->assertNotSame('plan', app(AiGateway::class)->unavailableReasonFor(AiUseCase::AssessmentAnalysis, new SchoolClass), 'a isenção passa o plano');

        app(SwitchOrganizationAi::class)->off($exemptOrganization, $this->admin(), self::REASON);
        $this->actingAs($exempt);
        $this->enter($exemptOrganization);
        $this->assertSame(AiUnavailable::ORGANIZATION_OFF, app(AiGateway::class)->unavailableReasonFor(AiUseCase::AssessmentAnalysis, new SchoolClass));
    }

    #[Test]
    public function a_grant_whose_covering_row_was_deleted_by_hand_comes_back(): void
    {
        [, $organization] = $this->teacherOn('base');
        $switch = app(SwitchOrganizationAi::class);
        $assessment = Module::where('key', 'ai_assessment')->firstOrFail();

        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'module_id' => $assessment->getKey(),
            'enabled' => true,
            'reason' => 'Concessão fictícia.',
        ]);

        $switch->off($organization, $this->admin(), self::REASON);

        // Apagada à mão precisamente a linha que tapava a concessão.
        OrganizationModuleOverride::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('module_id', $assessment->getKey())
            ->delete();
        app(Entitlements::class)->flush();

        // Ligar repõe a concessão, mesmo sem a linha.
        $this->assertTrue($switch->on($organization, $this->admin(), 'Ligar.'));
        $left = $this->overridesOf($organization);
        $this->assertCount(1, $left);
        $this->assertSame('Concessão fictícia.', $left->sole()->reason);
        $this->assertTrue($left->sole()->enabled);

        // E depois de um ligar, um desligar novo guarda o que está agora, sem herdar.
        $switch->off($organization, $this->admin(), 'Outra vez.');
        $switch->on($organization, $this->admin(), 'E ligar.');
        $this->assertSame('Concessão fictícia.', $this->overridesOf($organization)->sole()->reason);
    }

    #[Test]
    public function the_help_assistant_still_points_to_the_articles(): void
    {
        $this->assertSame(
            'A IA está desligada nesta organização, a pedido. Os artigos do Centro de Ajuda continuam disponíveis.',
            HelpAssistantController::unavailableMessage(AiUnavailable::ORGANIZATION_OFF),
        );
        $this->assertSame('A IA está desligada nesta organização, a pedido.', AiUnavailable::personalSentence(AiUnavailable::ORGANIZATION_OFF));
    }

    // ------------------------------------------------------------ fixtures

    /** @return list<AiUseCase> */
    private function engineUseCases(): array
    {
        return array_values(array_filter(
            AiUseCase::cases(),
            fn (AiUseCase $useCase): bool => $useCase->capability()?->isMetered() === true,
        ));
    }

    private function ask(AiUseCase $useCase): AiAsk
    {
        return new AiAsk(
            useCase: $useCase,
            instruction: 'Responde em português.',
            content: app(AiPayloadSanitizer::class)->sanitise('Um texto de exemplo, sem dados pessoais.'),
            promptVersion: 'teste/1',
            class: new SchoolClass,
        );
    }

    private function enter(Organization $organization): void
    {
        app(CurrentOrganization::class)->set($organization);
        app(Entitlements::class)->flush();
    }

    private function admin(): User
    {
        $admin = User::query()->where('name', self::ADMIN_NAME)->first() ?? User::factory()->create(['name' => self::ADMIN_NAME]);
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    /** @return array{User, Organization} */
    private function teacherOn(string $planKey): array
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();

        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $organization->getKey()],
            [
                'plan_id' => Plan::where('key', $planKey)->firstOrFail()->getKey(),
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );
        app(Entitlements::class)->flush();

        return [$user, $organization];
    }

    /** @return array{Organization, User} */
    private function institutionalOrganization(): array
    {
        $owner = User::factory()->withoutOrganization()->create();
        $organization = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $organization->members()->attach($owner, ['joined_at' => now()]);

        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::now(),
        ]);

        return [$organization, $owner];
    }

    /** @return Collection<int, OrganizationModuleOverride> */
    private function overridesOf(Organization $organization)
    {
        return OrganizationModuleOverride::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereHas('module', fn ($query) => $query->whereIn('key', SwitchOrganizationAi::moduleKeys()))
            ->get();
    }

    /** @return Collection<int, AuditEvent> */
    private function events(Organization $organization, string $event)
    {
        return AuditEvent::query()->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('event', $event)
            ->get();
    }
}

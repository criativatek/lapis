<?php

namespace Tests\Feature\Ai\Personal;

use App\Http\Controllers\ClassStatisticsAnalysisController;
use App\Http\Controllers\HelpAssistantController;
use App\Http\Controllers\ResultsController;
use App\Http\Controllers\StudentProgressController;
use App\Models\AiBudgetMonth;
use App\Models\AiBudgetOperation;
use App\Models\AiPersonalConnection;
use App\Models\AiUsageEvent;
use App\Models\PlatformSetting;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\AiExternalCommunication;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Budget\AiBudgetExceeded;
use App\Services\Ai\Budget\AiBudgetLedger;
use App\Services\Ai\Budget\AiFundingSource;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiCapability;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiQuota;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Personal\AiDataPolicy;
use App\Services\Ai\Personal\PersonalAi;
use App\Services\Interventions\Ai\InterventionStrategySuggester;
use App\Services\Reporting\Writing\ReportWritingAssistant;
use App\Support\Navigation\HigherEducationContext;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesPersonalAi;
use Tests\TestCase;

/** Quem paga, o que sai, e o que nunca troca (ADR-0024). */
class AiPersonalFundingTest extends TestCase
{
    use RefreshDatabase;
    use UsesPersonalAi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enablePersonalAi();
        config(['lapis.ai.driver' => 'fake', 'lapis.ai.model' => 'fake-model']);
    }

    private function ask(
        AiUseCase $useCase = AiUseCase::HelpAnswer,
        ?AiFundingSource $funding = null,
        ?SchoolClass $class = null,
        ?int $connectionId = null,
    ): AiAsk {
        return new AiAsk(
            useCase: $useCase,
            instruction: 'Responde a partir dos artigos.',
            content: app(AiPayloadSanitizer::class)->sanitise('Como crio uma turma?'),
            promptVersion: 'teste/1',
            class: $class,
            funding: $funding,
            personalConnectionId: $connectionId,
        );
    }

    private function platformEngineMustNotBeBuilt(): void
    {
        $this->partialMock(AiTextProviders::class, function ($mock): void {
            $mock->shouldNotReceive('make');
            $mock->shouldNotReceive('makeForAdministration');
        });
    }

    private function assertLedgerUntouched(): void
    {
        $this->assertSame(0, AiBudgetOperation::query()->count());
        $this->assertSame(0, AiBudgetMonth::query()->count());
    }

    private function assertRefused(string $reason, AiAsk $ask, $user): void
    {
        try {
            app(AiGateway::class)->ask($ask, $user);
            $this->fail('O pedido devia ter sido recusado.');
        } catch (AiUnavailable $exception) {
            $this->assertSame($reason, $exception->reason());
        }
    }

    #[Test]
    public function a_personal_request_fixes_the_destination_and_is_paid_outside_the_ledger(): void
    {
        $user = $this->entitledTeacher();
        $connection = $this->connectionFor($user);
        $this->platformEngineMustNotBeBuilt();
        Http::fake(['openrouter.ai/api/v1/chat/completions' => Http::response($this->completion())]);

        $answer = app(AiGateway::class)->ask($this->ask(), $user);

        $this->assertSame('Resposta simulada.', $answer->text);
        $this->assertSame('openrouter', $answer->provider);

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->url() === 'https://openrouter.ai/api/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer '.self::FAKE_KEY)
                && ! $request->hasHeader('HTTP-Referer')
                && ! $request->hasHeader('X-Title')
                && $body['model'] === 'anthropic/claude-haiku-5.5'
                && ! array_key_exists('models', $body)
                && $body['provider']['only'] === ['anthropic']
                && $body['provider']['allow_fallbacks'] === false
                && $body['provider']['data_collection'] === 'deny'
                && $body['provider']['zdr'] === true
                && isset($body['provider']['max_price']['prompt'], $body['provider']['max_price']['completion']);
        });

        $event = AiUsageEvent::query()->sole();
        $this->assertSame('personal', $event->funding_source);
        $this->assertSame($connection->id, $event->personal_connection_id);
        $this->assertSame(123, $event->reported_cost_micros);
        $this->assertFalse($event->budget_exempt);
        $this->assertLedgerUntouched();
    }

    /** @return array<string, array{int|null}> */
    public static function failures(): array
    {
        return ['401' => [401], '402' => [402], '403' => [403], '429' => [429], '500' => [500], '503' => [503], 'timeout' => [null]];
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_personal_failure_never_falls_back_to_the_platform(?int $status): void
    {
        $user = $this->entitledTeacher();
        $connection = $this->connectionFor($user);
        $this->platformEngineMustNotBeBuilt();
        Http::fake(function () use ($status) {
            if ($status === null) {
                throw new ConnectionException('Operation timed out');
            }

            return Http::response(['error' => 'x'], $status);
        });

        try {
            app(AiGateway::class)->ask($this->ask(), $user);
            $this->fail('A falha devia terminar o pedido.');
        } catch (AiRequestFailed $exception) {
            $this->assertStringNotContainsString(self::FAKE_KEY, $exception->getMessage().$exception->publicMessage());
        }

        Http::assertSentCount($status === null ? 0 : 1);
        $this->assertSame($status === 401 ? AiPersonalConnection::INVALID : AiPersonalConnection::ACTIVE, $connection->refresh()->status);
        $this->assertSame('personal', AiUsageEvent::query()->sole()->funding_source);
        $this->assertLedgerUntouched();
    }

    #[Test]
    public function an_invalid_connection_refuses_instead_of_switching_to_the_platform(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user, ['status' => AiPersonalConnection::INVALID]);
        $this->platformEngineMustNotBeBuilt();

        $this->assertRefused('connection_invalid', $this->ask(), $user);
        $this->assertLedgerUntouched();
    }

    #[Test]
    public function an_exhausted_platform_budget_never_borrows_the_personal_connection(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user, ['is_default_funding' => false]);
        config(['lapis.ai.budget.monthly_cents' => '0']);
        Http::fake();

        $this->expectException(AiBudgetExceeded::class);

        try {
            app(AiGateway::class)->ask($this->ask(), $user);
        } finally {
            Http::assertNothingSent();
        }
    }

    #[Test]
    public function an_exhausted_platform_budget_does_not_stop_the_personal_path(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        config(['lapis.ai.budget.monthly_cents' => '0']);
        Http::fake(['*' => Http::response($this->completion())]);

        $this->assertSame('Resposta simulada.', app(AiGateway::class)->ask($this->ask(), $user)->text);
        $this->assertLedgerUntouched();
    }

    #[Test]
    public function the_ledger_refuses_personal_money(): void
    {
        $this->expectException(LogicException::class);

        app(AiBudgetLedger::class)->reserve(
            app(AiTextProviders::class)->make(),
            new AiTextRequest('i', 'c', maxOutputTokens: 10),
            $this->ask(),
            null,
            null,
            AiFundingSource::Personal,
        );
    }

    #[Test]
    public function personal_calls_count_against_no_platform_quota(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        Http::fake(['*' => Http::response($this->completion())]);

        app(AiGateway::class)->ask($this->ask(), $user);

        $this->assertSame(0, app(AiQuota::class)->userUsageToday(AiCapability::HelpAssistant, $user));
        $this->assertSame(0, app(AiQuota::class)->userTokensThisMonth($user));
    }

    #[Test]
    public function a_connection_without_the_plan_right_is_refused(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        $this->override($user->personalOrganization(), PersonalAi::MODULE, false);
        Http::fake();

        $this->assertRefused('personal_disallowed_by_organization', $this->ask(funding: AiFundingSource::Personal), $user);
        Http::assertNothingSent();

        // A predefinição não permitida recusa: nunca passa para a plataforma.
        $this->assertRefused('personal_preference_unavailable', $this->ask(), $user);
        $this->actingAs($user);
        $this->assertSame('personal_preference_unavailable', app(AiGateway::class)->unavailableReason(AiCapability::HelpAssistant));
        $this->assertStringContainsString('Pode mudar a preferência', (string) AiUnavailable::personalSentence('personal_preference_unavailable'));
        $this->assertLedgerUntouched();
    }

    #[Test]
    public function a_base_teacher_with_a_connection_is_refused(): void
    {
        $user = User::factory()->create();
        app(CurrentOrganization::class)->set($user->personalOrganization());
        $this->connectionFor($user);
        Http::fake();

        $this->assertRefused('personal_not_entitled', $this->ask(funding: AiFundingSource::Personal), $user);
        Http::assertNothingSent();
    }

    #[Test]
    public function asking_to_pay_personally_without_a_connection_is_refused(): void
    {
        $user = $this->entitledTeacher();
        $this->platformEngineMustNotBeBuilt();

        $this->assertRefused('connection_invalid', $this->ask(funding: AiFundingSource::Personal), $user);
    }

    #[Test]
    public function the_connection_opens_no_capability_the_plan_does_not_have(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        Http::fake();

        $this->assertRefused('plan', $this->ask(AiUseCase::PedagogicalAnalysis, class: new SchoolClass), $user);
        Http::assertNothingSent();
    }

    #[Test]
    public function an_explicit_platform_choice_uses_the_platform_even_with_a_personal_default(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        Http::fake();

        $answer = app(AiGateway::class)->ask($this->ask(funding: AiFundingSource::Platform), $user);

        $this->assertSame('fake', $answer->provider);
        Http::assertNothingSent();
        $this->assertSame('platform', AiUsageEvent::query()->sole()->funding_source);
    }

    /** @return array<string, array{AiUseCase, bool, AiFundingSource}> */
    public static function excludedContent(): array
    {
        $cases = [];

        foreach ([AiFundingSource::Personal, AiFundingSource::Platform] as $funding) {
            $cases["síntese de acompanhamento {$funding->value}"] = [AiUseCase::FollowupSynthesis, false, $funding];
            $cases["turma de apoio {$funding->value}"] = [AiUseCase::ReportSectionRewrite, true, $funding];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('excludedContent')]
    public function special_support_content_is_blocked_whoever_pays(AiUseCase $useCase, bool $supportClass, AiFundingSource $funding): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        $this->override($user->personalOrganization(), $useCase->capability()->value);
        $class = (new SchoolClass)->forceFill(['is_support_class' => $supportClass]);
        Http::fake();

        $this->assertRefused('excluded', $this->ask($useCase, $funding, $class), $user);
        Http::assertNothingSent();
    }

    #[Test]
    public function higher_education_is_blocked_on_the_personal_path(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        $this->mock(HigherEducationContext::class)
            ->shouldReceive('isHigherEducationRequest')->andReturn(true);
        Http::fake();

        $this->assertRefused('excluded', $this->ask(), $user);
        $this->assertFalse(app(AiDataPolicy::class)->allows(AiUseCase::HelpAnswer));
        Http::assertNothingSent();
    }

    #[Test]
    public function a_queued_request_can_only_use_its_own_live_connection(): void
    {
        $user = $this->entitledTeacher();
        $other = User::factory()->create();
        $foreign = $this->connectionFor($other);
        $this->connectionFor($user);
        Http::fake();

        $this->assertRefused('connection_invalid', $this->ask(funding: AiFundingSource::Personal, connectionId: $foreign->id), $user);

        $revoked = $this->connectionFor($user, ['status' => AiPersonalConnection::REVOKED, 'credential' => null, 'is_default_funding' => false]);
        $this->assertRefused('connection_invalid', $this->ask(funding: AiFundingSource::Personal, connectionId: $revoked->id), $user);
        Http::assertNothingSent();
    }

    #[Test]
    public function an_unapproved_destination_is_an_incident_that_suspends_the_connection(): void
    {
        $user = $this->entitledTeacher();
        $connection = $this->connectionFor($user);
        Http::fake(['*' => Http::response($this->completion('Amazon Bedrock'))]);

        try {
            app(AiGateway::class)->ask($this->ask(), $user);
            $this->fail('A resposta devia ter sido rejeitada.');
        } catch (AiRequestFailed) {
        }

        $this->assertSame(AiPersonalConnection::SUSPENDED, $connection->refresh()->status);
        $this->assertDatabaseHas('audit_events', ['event' => 'ai_connection.suspended']);
        $this->assertRefused('connection_invalid', $this->ask(), $user);
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_stored_emergency_switch_stops_the_personal_path_too(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        // Há motor configurado; só o interruptor guardado no backoffice está desligado.
        PlatformSetting::current()->forceFill([
            'ai_enabled' => false,
            'ai_provider' => 'anthropic',
            'ai_model' => 'claude-sonnet-5-5',
        ])->save();
        Http::fake();

        $this->assertSame('switched_off', app(AiExternalCommunication::class)->suspension());
        $this->assertRefused('provider', $this->ask(), $user);
        Http::assertNothingSent();
        $this->assertSame('switched_off', AiUsageEvent::query()->sole()->error_category);
        $this->assertSame('personal', AiUsageEvent::query()->sole()->funding_source);
    }

    #[Test]
    public function a_support_session_never_spends_the_teachers_money(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        session(['impersonator_id' => 999]);
        Http::fake();

        $this->assertRefused('support_session', $this->ask(), $user);
        Http::assertNothingSent();
    }

    #[Test]
    public function switching_the_feature_off_never_moves_the_bill_to_the_platform(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        $this->enablePersonalAi(false);
        $this->platformEngineMustNotBeBuilt();

        $this->assertRefused('personal_preference_unavailable', $this->ask(), $user);
        $this->assertRefused('personal_disabled', $this->ask(funding: AiFundingSource::Personal), $user);
    }

    #[Test]
    public function a_personal_monthly_cap_refuses_once_reached(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user, ['personal_monthly_cap_micros' => 100]);
        Http::fake(['*' => Http::response($this->completion())]);

        app(AiGateway::class)->ask($this->ask(), $user);
        $this->assertRefused('personal_cap_reached', $this->ask(), $user);
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_button_follows_the_personal_connection_and_not_the_platform(): void
    {
        $user = $this->entitledTeacher();
        $connection = $this->connectionFor($user);
        config(['lapis.ai.model' => null, 'lapis.ai.driver' => 'chat-completions']);
        $this->actingAs($user);

        $this->assertNull(app(AiGateway::class)->unavailableReason(AiCapability::HelpAssistant));

        $connection->update(['status' => AiPersonalConnection::INVALID]);

        $this->assertSame('connection_invalid', app(AiGateway::class)->unavailableReason(AiCapability::HelpAssistant));
    }

    #[Test]
    public function an_error_body_is_an_error_even_with_status_200(): void
    {
        $user = $this->entitledTeacher();
        $connection = $this->connectionFor($user);
        Http::fake(['*' => Http::response(['error' => ['code' => 402, 'message' => 'x']])]);

        try {
            app(AiGateway::class)->ask($this->ask(), $user);
            $this->fail();
        } catch (AiRequestFailed $exception) {
            $this->assertSame('refused', $exception->category());
        }

        $this->assertSame(AiPersonalConnection::ACTIVE, $connection->refresh()->status);
    }

    #[Test]
    public function an_answer_without_a_destination_is_refused_without_suspending(): void
    {
        $user = $this->entitledTeacher();
        $connection = $this->connectionFor($user);
        $body = $this->completion();
        unset($body['provider']);
        Http::fake(['*' => Http::response($body)]);

        try {
            app(AiGateway::class)->ask($this->ask(), $user);
            $this->fail();
        } catch (AiRequestFailed $exception) {
            $this->assertSame('unusable_answer', $exception->category());
        }

        $this->assertSame(AiPersonalConnection::ACTIVE, $connection->refresh()->status);
    }

    #[Test]
    public function a_truncated_answer_is_said_as_such_and_its_billed_cost_is_recorded(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        $body = $this->completion();
        $body['choices'][0]['finish_reason'] = 'length';
        Http::fake(['*' => Http::response($body)]);

        try {
            app(AiGateway::class)->ask($this->ask(), $user);
            $this->fail();
        } catch (AiRequestFailed $exception) {
            $this->assertSame('truncated_answer', $exception->category());
        }

        $this->assertSame(123, AiUsageEvent::query()->sole()->reported_cost_micros);
    }

    #[Test]
    public function with_a_cap_only_one_request_runs_at_a_time(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user, ['personal_monthly_cap_micros' => 1_000_000]);
        Http::fake();
        $lock = Cache::lock('ai:personal:cap:'.$user->getKey(), 60);
        $this->assertTrue($lock->get());

        $this->assertRefused('personal_busy', $this->ask(), $user);
        Http::assertNothingSent();
        $lock->release();
    }

    #[Test]
    public function a_pinned_connection_means_personal_funding(): void
    {
        $user = $this->entitledTeacher();
        $connection = $this->connectionFor($user, ['is_default_funding' => false]);
        Http::fake(['*' => Http::response($this->completion())]);

        $this->assertSame('openrouter', app(AiGateway::class)->ask($this->ask(connectionId: $connection->id), $user)->provider);
    }

    #[Test]
    public function an_exempt_account_whose_personal_request_fails_never_uses_the_administration_credential(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        config(['lapis.ai.budget.exempt_user_ids' => (string) $user->id]);
        $this->platformEngineMustNotBeBuilt();
        Http::fake(['*' => Http::response([], 500)]);

        try {
            app(AiGateway::class)->ask($this->ask(), $user);
            $this->fail();
        } catch (AiRequestFailed) {
        }

        Http::assertSentCount(1);
        $this->assertFalse(AiUsageEvent::query()->sole()->budget_exempt);
        $this->assertLedgerUntouched();
    }

    #[Test]
    public function every_personal_refusal_has_its_own_sentence_on_the_screens(): void
    {
        foreach (['connection_invalid', 'personal_cap_reached', 'personal_disallowed_by_organization'] as $reason) {
            $sentence = AiUnavailable::personalSentence($reason);
            $this->assertNotNull($sentence);
            $this->assertSame($sentence, ClassStatisticsAnalysisController::unavailableMessage($reason));
            $this->assertSame($sentence, HelpAssistantController::unavailableMessage($reason));
            $this->assertSame($sentence, ResultsController::unavailableMessage($reason));
            $this->assertSame($sentence, StudentProgressController::synthesisUnavailableMessage($reason));
        }
    }

    #[Test]
    public function a_lost_plan_right_refuses_instead_of_using_the_platform(): void
    {
        // Sem exceção nem plano que dê o direito: a predefinição fica de quando o tinha.
        $user = User::factory()->create();
        app(CurrentOrganization::class)->set($user->personalOrganization());
        $this->connectionFor($user);
        $this->platformEngineMustNotBeBuilt();
        Http::fake();

        $this->assertRefused('personal_preference_unavailable', $this->ask(), $user);
        Http::assertNothingSent();
        $this->assertLedgerUntouched();
    }

    #[Test]
    public function an_exempt_account_is_refused_without_touching_the_administration_credential(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        $this->override($user->personalOrganization(), PersonalAi::MODULE, false);
        config(['lapis.ai.budget.exempt_user_ids' => (string) $user->id]);
        $this->platformEngineMustNotBeBuilt();

        $this->assertRefused('personal_preference_unavailable', $this->ask(), $user);
        $this->assertLedgerUntouched();
    }

    #[Test]
    public function an_explicit_platform_request_ignores_a_pinned_connection(): void
    {
        $user = $this->entitledTeacher();
        $connection = $this->connectionFor($user);
        Http::fake();

        $answer = app(AiGateway::class)->ask($this->ask(funding: AiFundingSource::Platform, connectionId: $connection->id), $user);

        $this->assertSame('fake', $answer->provider);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_partial_answer_with_finish_reason_error_is_refused(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        $body = $this->completion();
        $body['choices'][0]['finish_reason'] = 'error';
        Http::fake(['*' => Http::response($body)]);

        $this->expectException(AiRequestFailed::class);

        app(AiGateway::class)->ask($this->ask(), $user);
    }

    #[Test]
    public function the_report_and_strategy_screens_receive_the_personal_reason(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user, ['status' => AiPersonalConnection::INVALID]);
        $this->override($user->personalOrganization(), 'ai_reports');
        $this->override($user->personalOrganization(), 'ai_strategies');
        $this->actingAs($user);
        $class = new SchoolClass;

        $this->assertSame('connection_invalid', app(ReportWritingAssistant::class)->unavailableReason($class));
        $this->assertSame('connection_invalid', app(InterventionStrategySuggester::class)->unavailableReason($class));
    }
}

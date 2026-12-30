<?php

namespace Tests\Feature\Ai;

use App\Models\AiBudgetOperation;
use App\Models\AiUsageEvent;
use App\Models\User;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAnswer;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Numa sessão de suporte técnico, a inteligência artificial não é usada em
 * nenhuma conta e em nenhum caso de uso: nada é enviado, nada é cobrado, e a
 * recusa diz porquê. Fora da sessão de suporte nada muda.
 *
 * Nenhum motor real é chamado.
 */
class AiSupportSessionTest extends TestCase
{
    use RefreshDatabase;

    private FakeAiTextProvider $engine;

    private User $teacher;

    private User $technician;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'lapis.ai.driver' => 'fake',
            'lapis.ai.model' => 'fake-model',
            'lapis.ai.key' => 'fictitious-production-key-000000',
            'lapis.ai.max_output_tokens' => 1000,
            'lapis.ai.per_minute' => 1000,
            'lapis.ai.organization_per_minute' => 1000,
            'lapis.ai.user_monthly_tokens' => null,
            'lapis.ai.budget.monthly_cents' => '1000',
            'lapis.ai.budget.usd_to_eur' => '1',
            'lapis.ai.budget.surcharge_percent' => '0',
            'lapis.ai.budget.user_daily_share_percent' => 100,
            'lapis.ai.budget.exempt_user_ids' => '',
            'lapis.ai.prices' => ['fake-model' => ['input' => 0, 'output' => 1000]],
        ]);

        $this->engine = app(FakeAiTextProvider::class);
        $this->teacher = User::factory()->create();
        $this->technician = User::factory()->create();
        $this->technician->forceFill(['is_platform_admin' => true, 'is_support_technician' => true])->save();
    }

    private function ask(AiUseCase $useCase): AiAnswer
    {
        app(CurrentOrganization::class)->set($this->teacher->personalOrganization());

        return app(AiGateway::class)->ask(new AiAsk(
            useCase: $useCase,
            instruction: 'Responde OK.',
            content: app(AiPayloadSanitizer::class)->sanitise('Teste.'),
            promptVersion: 'teste/1',
        ), $this->teacher);
    }

    #[Test]
    public function every_use_case_is_refused_in_a_support_session_on_a_regular_account(): void
    {
        $this->actingAs($this->teacher)->withSession(['impersonator_id' => $this->technician->id]);

        foreach (AiUseCase::cases() as $useCase) {
            try {
                $this->ask($useCase);
                $this->fail("{$useCase->value} went through in a support session.");
            } catch (AiUnavailable $exception) {
                $this->assertSame(AiUnavailable::SUPPORT_SESSION, $exception->reason(), $useCase->value);
                $this->assertStringContainsString('sessão de suporte técnico', $exception->publicMessage());
            }
        }

        $this->assertNull($this->engine->lastRequest());
        $this->assertSame(0, AiBudgetOperation::query()->count());

        $withCapability = array_filter(AiUseCase::cases(), fn (AiUseCase $useCase): bool => $useCase->capability() !== null);
        $this->assertSame(
            array_fill(0, count($withCapability), AiUnavailable::SUPPORT_SESSION),
            AiUsageEvent::query()->pluck('error_category')->all(),
        );
    }

    #[Test]
    public function the_help_assistant_says_why_in_a_support_session_on_a_regular_account(): void
    {
        $this->actingAs($this->teacher)->withSession(['impersonator_id' => $this->technician->id]);

        $this->post('/help/assistente', ['question' => 'Como criar uma turma?'])
            ->assertSessionHas('helpAnswerError');

        $this->assertStringContainsString('sessão de suporte técnico', (string) session('helpAnswerError.message'));
        $this->assertNull($this->engine->lastRequest());
        $this->assertSame(0, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function outside_a_support_session_the_same_account_is_answered(): void
    {
        $this->actingAs($this->teacher);

        $this->ask(AiUseCase::HelpAnswer);

        $this->assertNotNull($this->engine->lastRequest());
    }
}

<?php

/*
 * Test helper for AiGlobalBudgetConcurrencyTest: one process that tries to
 * reserve one maximum from the global AI budget. Never calls an engine.
 */

use App\Services\Ai\AiTextRequest;
use App\Services\Ai\Budget\AiBudgetExceeded;
use App\Services\Ai\Budget\AiBudgetLedger;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Support\Privacy\AiPayloadSanitizer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')) {
    exit(1);
}

Carbon::setTestNow(Carbon::parse('2099-01-15 12:00', 'Europe/Lisbon'));
config([
    'lapis.ai.budget.monthly_cents' => '1000',
    'lapis.ai.budget.usd_to_eur' => '1',
    'lapis.ai.budget.surcharge_percent' => '0',
    'lapis.ai.budget.user_daily_share_percent' => 100,
    'lapis.ai.prices' => ['fake-model' => ['input' => 0, 'output' => 1000]],
]);

$ledger = $app->make(AiBudgetLedger::class);
$ask = new AiAsk(
    useCase: AiUseCase::AdminConnectionTest,
    instruction: 'a',
    content: $app->make(AiPayloadSanitizer::class)->sanitise('b'),
    promptVersion: 'teste/1',
);

echo "ready\n";
flush();

try {
    $ledger->reserve(new FakeAiTextProvider, new AiTextRequest('a', 'b', maxOutputTokens: 1000), $ask, null, null);
    echo 'reserved';
} catch (AiBudgetExceeded) {
    echo 'refused';
}

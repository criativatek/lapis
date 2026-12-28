<?php

/*
 * Um comprador, num processo próprio: a concorrência real só existe com várias
 * ligações em paralelo. Lançado por FounderCheckoutConcurrencyMysqlTest, que
 * passa a base de dados pelo ambiente.
 */

use App\Actions\Commercial\RequestBankTransferPayment;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $userId, $startAt] = $argv;

$user = User::query()->findOrFail((int) $userId);
$organization = $user->personalOrganization()->fresh();
$plan = Plan::query()->where('key', 'pro')->firstOrFail();

// Todos arrancam no mesmo instante, depois de a aplicação estar carregada.
while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

try {
    $payment = app(RequestBankTransferPayment::class)->request($organization, $user, $plan, [
        'name' => 'Professora Exemplo', 'tax_number' => null, 'address_line1' => 'Rua Exemplo, 1', 'address_line2' => null,
        'postal_code' => '1000-000', 'city' => 'Lisboa', 'country' => 'PT', 'email' => 'faturacao@exemplo.pt',
    ]);

    echo 'OK '.$payment->provider_reference.' '.($payment->metadata['founder_seat_number'] ?? '-');
} catch (Throwable $exception) {
    echo 'ERRO '.$exception::class.': '.mb_substr($exception->getMessage(), 0, 300);
}

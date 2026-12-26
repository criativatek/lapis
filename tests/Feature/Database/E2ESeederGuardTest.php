<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Database\Seeders\E2ESeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * O E2ESeeder define palavras-passe que estão escritas no repositório: fora do
 * ambiente dos testes no browser tem de recusar antes de tocar na base. Corre
 * com as tabelas criadas, para que sem a guarda ele criasse mesmo as contas.
 */
class E2ESeederGuardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    #[DataProvider('environments')]
    public function it_refuses_to_run_outside_the_browser_tests(string $environment): void
    {
        $this->app['env'] = $environment;

        $this->assertRefused();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function environments(): array
    {
        return [
            'produção' => ['production'],
            'desenvolvimento' => ['local'],
            'staging' => ['staging'],
            'testes PHP' => ['testing'],
        ];
    }

    /**
     * `db:seed --env=e2e` numa instalação sem `.env.e2e`: o ambiente chama-se
     * e2e, mas o ficheiro carregado é o `.env` verdadeiro.
     */
    #[Test]
    public function the_environment_name_given_on_the_command_line_is_not_enough(): void
    {
        $this->app['env'] = 'e2e';
        $this->app->loadEnvironmentFrom('.env');
        // Nem com a autorização posta à mão no ambiente do processo.
        $_SERVER['E2E_SEEDER_ALLOWED'] = '1';

        try {
            $this->assertRefused();
        } finally {
            unset($_SERVER['E2E_SEEDER_ALLOWED']);
        }
    }

    private function assertRefused(): void
    {
        try {
            $this->app->make(E2ESeeder::class)->run();
            $this->fail('O E2ESeeder correu.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('O E2ESeeder só corre', $exception->getMessage());
        }

        $this->assertSame(0, User::query()->count());
    }
}

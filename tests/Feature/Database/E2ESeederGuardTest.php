<?php

namespace Tests\Feature\Database;

use Database\Seeders\E2ESeeder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * O E2ESeeder define palavras-passe que estão escritas no repositório: fora do
 * ambiente dos testes no browser tem de recusar antes de tocar na base.
 */
class E2ESeederGuardTest extends TestCase
{
    #[Test]
    #[DataProvider('environments')]
    public function it_refuses_to_run_outside_the_test_environments(string $environment): void
    {
        $this->app['env'] = $environment;

        $this->expectException(RuntimeException::class);

        $this->app->make(E2ESeeder::class)->run();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function environments(): array
    {
        return ['produção' => ['production'], 'desenvolvimento' => ['local'], 'staging' => ['staging']];
    }
}

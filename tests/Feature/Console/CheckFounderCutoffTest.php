<?php

namespace Tests\Feature\Console;

use App\Support\Commercial\FounderStanding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** O instante que separa os dois regimes: um só formato, sem exceções, e um comando que o verifica. */
class CheckFounderCutoffTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-10 12:00', 'Europe/Lisbon'));
    }

    /** @return array<string, array{mixed}> */
    public static function invalidValues(): array
    {
        return [
            'só data' => ['2026-12-28'],
            'sem segundos' => ['2026-12-28 07:00'],
            'com offset' => ['2026-12-28T07:00:00+00:00'],
            'fuso no fim' => ['2026-12-28 07:00:00 Europe/Lisbon'],
            'dd/mm/aaaa' => ['28/12/2026 07:00:00'],
            'dia impossível' => ['2026-02-30 07:00:00'],
            'mês impossível' => ['2026-13-01 07:00:00'],
            'hora impossível' => ['2026-12-28 24:00:00'],
            'hora saltada pela mudança' => ['2027-03-28 01:30:00'],
            'texto' => ['amanhã'],
            'espaços' => [' 2026-12-28 07:00:00'],
        ];
    }

    #[Test]
    #[DataProvider('invalidValues')]
    public function an_invalid_value_means_absent_is_logged_and_never_throws(mixed $value): void
    {
        Log::spy();
        config(['billing.founder.legacy_until' => $value]);

        $this->assertNull(FounderStanding::legacyUntil());
        $this->assertNull(FounderStanding::legacyUntil());
        Log::shouldHaveReceived('error')->once();

        $this->artisan('lapis:billing-check-founder-cutoff')->expectsOutputToContain('inválido')->assertExitCode(1);
    }

    #[Test]
    public function a_valid_value_is_read_in_lisbon_time_and_printed(): void
    {
        config(['billing.founder.legacy_until' => '2026-12-28 07:00:00']);

        $this->assertSame('2026-12-28T07:00:00+00:00', FounderStanding::legacyUntil()?->toIso8601String());
        $this->artisan('lapis:billing-check-founder-cutoff')
            ->expectsOutputToContain('2026-12-28 07:00:00 (Europe/Lisbon)')
            ->assertExitCode(0);
    }

    #[Test]
    public function an_absent_value_fails_without_logging(): void
    {
        Log::spy();
        config(['billing.founder.legacy_until' => null]);

        $this->assertNull(FounderStanding::legacyUntil());
        $this->artisan('lapis:billing-check-founder-cutoff')->expectsOutputToContain('ausente')->assertExitCode(1);
        Log::shouldNotHaveReceived('error');
    }

    #[Test]
    public function a_future_instant_fails_in_production_only(): void
    {
        config(['billing.founder.legacy_until' => '2027-02-01 00:00:00']);
        $this->artisan('lapis:billing-check-founder-cutoff')->assertExitCode(0);

        $this->app['env'] = 'production';
        $this->artisan('lapis:billing-check-founder-cutoff')->expectsOutputToContain('no futuro')->assertExitCode(1);
    }
}

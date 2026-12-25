<?php

namespace Tests\Feature\Demo;

use App\Models\User;
use App\Support\Demo\DemoGeneratorConnection;
use App\Support\Demo\DemoScenario;
use App\Support\Demo\DemoSnapshot;
use App\Support\Demo\DemoSnapshotBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O gerador `lapis:demo:build`: determinístico, igual ao ficheiro versionado,
 * e sem deixar rasto fora da SQLite em memória que ele próprio cria.
 */
class DemoSnapshotGeneratorTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_is_deterministic_and_equal_to_the_versioned_snapshot(): void
    {
        $builder = app(DemoSnapshotBuilder::class);
        $scenario = DemoScenario::load();

        $first = DemoSnapshot::encode($builder->build($scenario));
        $second = DemoSnapshot::encode($builder->build($scenario));

        $this->assertSame($first, $second, 'Duas execuções do gerador deram snapshots diferentes.');
        $this->assertSame(
            str_replace("\r\n", "\n", (string) file_get_contents(DemoSnapshot::path())),
            $first,
            'O snapshot versionado está desatualizado: regenere com `php artisan lapis:demo:build`.',
        );
    }

    #[Test]
    public function the_check_option_passes_on_the_versioned_snapshot(): void
    {
        $this->artisan('lapis:demo:build', ['--check' => true])->assertSuccessful();
    }

    #[Test]
    public function it_leaves_the_application_database_and_its_side_channels_untouched(): void
    {
        User::factory()->create();
        Queue::fake();
        Bus::fake();
        Notification::fake();
        Mail::fake();

        $tables = ['users', 'organizations', 'students', 'student_identities', 'enrollments', 'classes', 'instruments', 'student_item_scores', 'assessment_profiles', 'reports', 'report_sections', 'audit_events', 'usage_events', 'organization_subscriptions'];
        $count = fn (): array => array_combine($tables, array_map(fn (string $table): int => DB::table($table)->count(), $tables));
        $before = $count();
        $defaultBefore = DB::getDefaultConnection();

        app(DemoSnapshotBuilder::class)->build(DemoScenario::load());

        $this->assertSame($before, $count());
        $this->assertSame($defaultBefore, DB::getDefaultConnection());
        $this->assertSame($defaultBefore, config('database.default'));
        $this->assertNull(config('database.connections.'.DemoGeneratorConnection::NAME), 'A ligação do gerador ficou configurada depois de ele terminar.');
        $this->assertTrue(Schema::hasTable('users'));
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
        Notification::assertNothingSent();
        Mail::assertNothingSent();
    }
}

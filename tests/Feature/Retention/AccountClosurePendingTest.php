<?php

namespace Tests\Feature\Retention;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AccountClosureIncident;
use App\Models\AccountClosureIncidentStatus;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Retention\RetentionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToDeleteFile;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Retention\Concerns\StagesPendingClosures;
use Tests\TestCase;

/**
 * A regra do encerramento quando um ficheiro não sai: o encerramento definitivo fica PENDENTE
 * (estado persistido, `account_closure_incidents`), a conta continua bloqueada, o agendamento
 * volta a tentar sem duplicar trabalho, e só uma tentativa que elimina tudo conclui o
 * encerramento — nunca uma conta dada como encerrada com ficheiros por eliminar.
 */
class AccountClosurePendingTest extends TestCase
{
    use RefreshDatabase;
    use StagesPendingClosures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    #[Test]
    public function a_file_that_will_not_go_leaves_the_closure_pending_and_the_account_shut(): void
    {
        ['user' => $user, 'photo' => $photo, 'identity' => $identity] = $this->dueAccountWithPhoto();
        $this->refuseToDelete([$photo]);

        $this->artisan('retention:execute')
            ->expectsOutputToContain('Encerramento pendente (tentativa 1)')
            ->assertFailed();

        // Não encerrada: nada mudou na conta, que continua devida.
        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertNull($user->deactivated_at);
        $this->assertTrue(app(AnonymiseClosedAccount::class)->isDue($user));
        Storage::disk('local')->assertExists($photo);

        $incident = AccountClosureIncident::query()->sole();
        $this->assertSame(AccountClosureIncidentStatus::Pending, $incident->status);
        $this->assertSame((int) $user->getKey(), $incident->user_id);
        $this->assertSame(1, $incident->attempts);
        $this->assertSame(1, $incident->student_photos_failed);
        $this->assertSame(0, $incident->evaluation_sheet_files_failed);
        // assertEquals: a coluna JSON do MySQL reordena as chaves.
        $this->assertEquals([[
            'kind' => 'student_photo',
            'record_id' => $identity,
            'disk' => 'local',
            'reason' => 'disk_error',
            'error_class' => 'RuntimeException',
        ]], $incident->failures);
        $this->assertNotNull($incident->first_failed_at);
        $this->assertTrue($user->isClosurePending());

        // Nem o caminho nem um nome na linha persistida.
        $stored = (string) json_encode(DB::table('account_closure_incidents')->first());
        $this->assertStringNotContainsString($photo, $stored);
        $this->assertStringNotContainsString('student-photos', $stored);
        $this->assertStringNotContainsString(self::STUDENT_NAME, $stored);

        // Auditoria da falha, na plataforma, sem dados pessoais.
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_files_failed')->sole();
        $this->assertNull($event->organization_id);
        $this->assertNull($event->causer_id);
        $this->assertSame(1, $event->properties['attempt'] ?? null);
        $this->assertSame('scheduler', $event->properties['origin'] ?? null);
        $this->assertSame(['disk_error' => 1], $event->properties['reasons'] ?? null);
        $encoded = (string) json_encode($event->getAttributes());
        $this->assertStringNotContainsString($photo, $encoded);
        $this->assertStringNotContainsString(self::TEACHER_EMAIL, $encoded);

        // A conta não entra: uma sessão aberta é terminada no pedido seguinte.
        $this->actingAs($user)->get('/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => __('O encerramento desta conta, que pediu, está a ser concluído e já não é possível iniciar sessão. Se tiver alguma dúvida, contacte o suporte do Lapispro.')]);
        $this->assertGuest();
    }

    #[Test]
    public function the_next_run_that_removes_everything_concludes_and_resolves_the_closure(): void
    {
        ['user' => $user, 'photo' => $photo] = $this->dueAccountWithPhoto();
        $working = $this->refuseToDelete([$photo]);
        $this->artisan('retention:execute')->assertFailed();

        $this->travel(1)->days();
        Storage::set('local', $working);

        $this->artisan('retention:execute')
            ->expectsOutputToContain('Encerramentos executados: 1. Falhas: 0.')
            ->assertSuccessful();

        $this->assertNotNull($user->refresh()->anonymized_at);
        Storage::disk('local')->assertMissing($photo);
        $this->assertSame(0, DB::table('student_identities')->count());

        $incident = AccountClosureIncident::query()->sole();
        $this->assertSame(AccountClosureIncidentStatus::Resolved, $incident->status);
        $this->assertSame(2, $incident->attempts);
        $this->assertNotNull($incident->resolved_at);
        $this->assertNull($incident->confirmed_at);
        $this->assertFalse($user->isClosurePending());

        $retry = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_retry_started')->sole();
        $this->assertNull($retry->causer_id);
        $this->assertSame(2, $retry->properties['attempt'] ?? null);
        $this->assertSame('scheduler', $retry->properties['origin'] ?? null);
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_incident_resolved')->count());
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_executed')->count());

        // Concluído: a passagem seguinte não volta a esta conta.
        $this->artisan('retention:execute')->expectsOutputToContain('Nenhuma conta')->assertSuccessful();
    }

    #[Test]
    public function a_second_failure_counts_the_attempt_and_keeps_the_first_date(): void
    {
        ['photo' => $photo] = $this->dueAccountWithPhoto();
        $this->refuseToDelete([$photo]);

        $this->artisan('retention:execute')->assertFailed();
        $first = AccountClosureIncident::query()->sole();
        $firstFailedAt = $first->first_failed_at->toIso8601String();

        $this->travel(25)->hours();
        $this->artisan('retention:execute')
            ->expectsOutputToContain('Encerramento pendente (tentativa 2)')
            ->assertFailed();

        $incident = AccountClosureIncident::query()->sole();
        $this->assertSame(AccountClosureIncidentStatus::Pending, $incident->status);
        $this->assertSame(2, $incident->attempts);
        $this->assertSame($firstFailedAt, $incident->first_failed_at->toIso8601String());
        $this->assertTrue($incident->last_failed_at->gt($incident->first_failed_at));
        $this->assertSame(2, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_files_failed')->count());
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_retry_started')->count());
    }

    #[Test]
    public function a_permission_error_from_the_disk_is_named_as_such(): void
    {
        ['photo' => $photo] = $this->dueAccountWithPhoto();
        $this->refuseToDelete([$photo], UnableToDeleteFile::atLocation($photo, 'unlink(): Permission denied'));

        $this->artisan('retention:execute')->assertFailed();

        $failure = AccountClosureIncident::query()->sole()->failures[0] ?? [];
        $this->assertSame('permission_denied', $failure['reason'] ?? null);
        $this->assertSame('UnableToDeleteFile', $failure['error_class'] ?? null);
    }

    #[Test]
    public function a_refusal_in_a_folder_without_write_permission_is_named_as_such(): void
    {
        ['photo' => $photo] = $this->dueAccountWithPhoto();
        $this->refuseToDelete([$photo], answerFalse: true);
        $this->app->bind(AnonymiseClosedAccount::class, fn ($app) => $app->make(AnonymiseWithoutWritableFolders::class));

        $this->artisan('retention:execute')->assertFailed();

        $failure = AccountClosureIncident::query()->sole()->failures[0] ?? [];
        $this->assertSame('permission_denied', $failure['reason'] ?? null);
        $this->assertNull($failure['error_class'] ?? null);
    }

    #[Test]
    public function a_file_behind_a_folder_the_process_cannot_cross_is_not_taken_as_gone(): void
    {
        // O disco local responderia sucesso (o ficheiro parece ausente): não pode concluir.
        ['user' => $user] = $this->dueAccountWithPhoto();
        $this->app->bind(AnonymiseClosedAccount::class, fn ($app) => $app->make(AnonymiseBehindUntraversableFolder::class));

        $this->artisan('retention:execute')->assertFailed();

        $this->assertNull($user->refresh()->anonymized_at);
        $incident = AccountClosureIncident::query()->sole();
        $this->assertSame(AccountClosureIncidentStatus::Pending, $incident->status);
        $this->assertSame('permission_denied', $incident->failures[0]['reason'] ?? null);
    }

    #[Test]
    public function a_pending_closure_whose_account_was_concluded_elsewhere_is_reconciled(): void
    {
        ['user' => $user, 'photo' => $photo] = $this->dueAccountWithPhoto();
        $working = $this->refuseToDelete([$photo]);
        $this->artisan('retention:execute')->assertFailed();

        // Concluído por fora (por exemplo, por código anterior a esta regra), com a linha aberta.
        Storage::set('local', $working);
        app(AnonymiseClosedAccount::class)->execute($user);
        $this->assertSame(AccountClosureIncidentStatus::Pending, AccountClosureIncident::query()->sole()->status);

        $this->artisan('retention:execute')
            ->expectsOutputToContain('marcado(s) como resolvido(s)')
            ->assertSuccessful();

        $this->assertSame(AccountClosureIncidentStatus::Resolved, AccountClosureIncident::query()->sole()->status);
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_incident_resolved')->count());
    }

    #[Test]
    public function a_recent_pending_failure_goes_to_the_back_even_when_the_cache_lost_its_mark(): void
    {
        ['user' => $stuck, 'photo' => $photo] = $this->dueAccountWithPhoto();
        $days = app(RetentionPolicy::class)->personalAccountClosureDays();
        $stuck->forceFill(['closure_requested_at' => now()->subDays($days + 10), 'scheduled_deletion_at' => now()->subDays(10)])->save();
        $this->refuseToDelete([$photo]);

        $recent = User::factory()->create();
        $recent->forceFill(['closure_requested_at' => now()->subDays($days)->subMinute(), 'scheduled_deletion_at' => now()])->save();

        $this->artisan('retention:execute', ['--limit' => 1])->assertFailed();
        $this->assertNull($recent->refresh()->anonymized_at);

        // A marca da cache perdeu-se; a data persistida da pendência chega para a ordenação.
        Cache::flush();
        $this->travel(25)->hours();
        $this->artisan('retention:execute', ['--limit' => 1])->assertSuccessful();

        $this->assertNotNull($recent->refresh()->anonymized_at);
        $this->assertNull($stuck->refresh()->anonymized_at);
    }

    #[Test]
    public function a_resolved_closure_never_goes_back_and_the_row_is_never_deleted(): void
    {
        ['photo' => $photo] = $this->dueAccountWithPhoto();
        $working = $this->refuseToDelete([$photo]);
        $this->artisan('retention:execute')->assertFailed();
        Storage::set('local', $working);
        $this->artisan('retention:execute')->assertSuccessful();

        $incident = AccountClosureIncident::query()->sole();
        $this->assertSame(AccountClosureIncidentStatus::Resolved, $incident->status);

        try {
            $incident->forceFill(['status' => AccountClosureIncidentStatus::Pending])->save();
            $this->fail('Um resolvido não pode voltar a pendente.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $incident->refresh()->delete();
    }

    #[Test]
    public function a_plain_refusal_is_named_as_a_refusal(): void
    {
        ['photo' => $photo] = $this->dueAccountWithPhoto();
        $this->refuseToDelete([$photo], answerFalse: true);

        $this->artisan('retention:execute')->assertFailed();

        $this->assertSame('refused', AccountClosureIncident::query()->sole()->failures[0]['reason'] ?? null);
    }

    #[Test]
    public function an_account_another_process_is_working_on_is_skipped_not_worked_twice(): void
    {
        ['user' => $user] = $this->dueAccountWithPhoto();
        $lock = Cache::lock('account-closure:attempt:'.$user->getKey(), 60);
        $this->assertTrue($lock->get());

        $this->artisan('retention:execute')
            ->expectsOutputToContain('já há uma tentativa em curso')
            ->assertSuccessful();

        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertSame(0, AccountClosureIncident::query()->count());
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_executed')->count());

        $lock->release();
        $this->artisan('retention:execute')->assertSuccessful();
        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    #[Test]
    public function a_closure_that_never_failed_leaves_no_incident_behind(): void
    {
        ['user' => $user] = $this->dueAccountWithPhoto();

        $this->artisan('retention:execute')->assertSuccessful();

        $this->assertNotNull($user->refresh()->anonymized_at);
        $this->assertSame(0, AccountClosureIncident::query()->count());
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScopes()->where('event', 'like', 'account.closure_incident%')->count());
    }

    #[Test]
    public function an_account_still_in_its_window_keeps_reading_access(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['closure_requested_at' => now()->subDay(), 'scheduled_deletion_at' => now()->addDays(59)])->save();

        // O bloqueio total é só para o encerramento pendente; dentro da janela, ler continua possível.
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->assertFalse($user->refresh()->isClosurePending());
    }
}

/** Um encerramento num disco em que a pasta das fotografias não se deixa atravessar. */
class AnonymiseBehindUntraversableFolder extends AnonymiseClosedAccount
{
    protected function directoryIsTraversable(string $directory): bool
    {
        return ! str_ends_with($directory, '/student-photos');
    }
}

/** Um encerramento num disco cujas pastas não permitem escrita ao processo. */
class AnonymiseWithoutWritableFolders extends AnonymiseClosedAccount
{
    protected function pathIsWritable(string $path): bool
    {
        return false;
    }
}

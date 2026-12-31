<?php

namespace Tests\Feature\Admin;

use App\Models\AccountClosureIncident;
use App\Models\AccountClosureIncidentStatus;
use App\Models\AuditEvent;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Retention\Concerns\StagesPendingClosures;
use Tests\TestCase;

/**
 * Admin > Encerramentos: o alerta automático dos encerramentos pendentes, com a causa técnica,
 * o acompanhamento (estado, tentativas, datas) e a confirmação da resolução — só para quem
 * administra a plataforma, e sem dados pessoais no ecrã.
 */
class AdminClosureIncidentsTest extends TestCase
{
    use RefreshDatabase;
    use StagesPendingClosures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['name' => 'Operadora da Plataforma']);
        $admin->forceFill(['is_platform_admin' => true])->save();

        // Um aluno na conta do próprio operador: nada do que o operador faz aqui lhe toca.
        $personal = $admin->personalOrganization();
        $this->assertNotNull($personal);
        app(CurrentOrganization::class)->runFor($personal, function () use ($personal): void {
            $student = Student::factory()->recycle($personal)->create();
            StudentIdentity::create(['student_id' => $student->getKey(), 'organization_id' => $personal->getKey(), 'display_name' => 'Outro Aluno Ficticio']);
        });

        return $admin;
    }

    /**
     * Um encerramento pendente por uma fotografia que não saiu. Devolve o disco que funciona.
     *
     * @return array{user: User, photo: string, incident: AccountClosureIncident, working: FilesystemAdapter}
     */
    private function pendingClosure(): array
    {
        ['user' => $user, 'photo' => $photo] = $this->dueAccountWithPhoto();
        $working = $this->refuseToDelete([$photo], answerFalse: true);
        $this->artisan('retention:execute')->assertFailed();

        return ['user' => $user, 'photo' => $photo, 'incident' => AccountClosureIncident::query()->sole(), 'working' => $working];
    }

    #[Test]
    public function the_backoffice_lists_the_pending_closure_with_its_cause_and_no_personal_data(): void
    {
        ['user' => $user, 'photo' => $photo, 'incident' => $incident] = $this->pendingClosure();
        $admin = $this->admin();

        $payload = '';
        $this->actingAs($admin)->get('/admin/closures')->assertOk()->assertInertia(function (AssertableInertia $page) use ($incident, $user, &$payload): void {
            $page->component('admin/ClosureIncidents')
                ->where('adminAlerts.closureIncidents', 1)
                ->where('counts.pending', 1)
                ->where('counts.resolved', 0)
                ->where('incidents.data.0.ulid', $incident->ulid)
                ->where('incidents.data.0.status', 'pending')
                ->where('incidents.data.0.statusLabel', 'Pendente')
                ->where('incidents.data.0.accountReference', 'Conta n.º '.$user->getKey())
                ->where('incidents.data.0.cause', 'Ficheiro não eliminado: o disco recusou a eliminação')
                ->where('incidents.data.0.filesSummary', '1 fotografia de aluno')
                ->where('incidents.data.0.attempts', 1)
                ->where('incidents.data.0.canRetry', true)
                ->where('incidents.data.0.canConfirm', false)
                ->where('incidents.data.0.references.0.kind', 'Fotografia de aluno');
            $payload = (string) json_encode($page->toArray(), JSON_UNESCAPED_UNICODE);
        });

        // Nem o caminho, nem o aluno, nem o professor.
        $this->assertStringNotContainsString($photo, $payload);
        $this->assertStringNotContainsString('student-photos', $payload);
        $this->assertStringNotContainsString(self::STUDENT_NAME, $payload);
        $this->assertStringNotContainsString(self::TEACHER_NAME, $payload);
        $this->assertStringNotContainsString(self::TEACHER_EMAIL, $payload);
    }

    #[Test]
    public function the_alert_counter_is_on_every_backoffice_page_and_only_there(): void
    {
        ['user' => $user] = $this->pendingClosure();
        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->where('adminAlerts.closureIncidents', 1),
        );

        // Fora do backoffice, e para um professor, a chave não existe.
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->missing('adminAlerts'),
        );
        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->missing('adminAlerts'),
        );
    }

    #[Test]
    public function only_a_platform_admin_reaches_the_list_and_its_actions(): void
    {
        ['incident' => $incident] = $this->pendingClosure();
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->get('/admin/closures')->assertForbidden();
        $this->actingAs($teacher)->post("/admin/closures/{$incident->ulid}/retry", ['expected_attempts' => 1])->assertForbidden();
        $this->actingAs($teacher)->post("/admin/closures/{$incident->ulid}/confirm")->assertForbidden();

        $this->assertSame(1, $incident->refresh()->attempts);
        $this->assertSame(AccountClosureIncidentStatus::Pending, $incident->status);
    }

    #[Test]
    public function a_retry_that_removes_everything_concludes_the_closure_and_awaits_confirmation(): void
    {
        ['user' => $user, 'photo' => $photo, 'incident' => $incident, 'working' => $working] = $this->pendingClosure();
        $admin = $this->admin();
        Storage::set('local', $working);

        $this->actingAs($admin)
            ->post("/admin/closures/{$incident->ulid}/retry", ['expected_attempts' => 1])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull($user->refresh()->anonymized_at);
        Storage::disk('local')->assertMissing($photo);
        $incident->refresh();
        $this->assertSame(AccountClosureIncidentStatus::Resolved, $incident->status);
        $this->assertSame(2, $incident->attempts);

        // A execução não é atribuída ao operador (o ato dele é a nova tentativa, na plataforma)…
        $executed = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_executed')->sole();
        $this->assertNull($executed->causer_id);
        // …e, com a sessão do operador aberta, só a conta encerrada perdeu as identidades dos alunos.
        $this->assertSame(0, DB::table('student_identities')->where('organization_id', $user->personalOrganization()?->getKey())->count());
        $this->assertSame(1, DB::table('student_identities')->where('organization_id', $admin->personalOrganization()?->getKey())->count());

        $retry = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_retry_started')->sole();
        $this->assertSame((int) $admin->getKey(), (int) $retry->causer_id);
        $this->assertSame('backoffice', $retry->properties['origin'] ?? null);
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_incident_resolved')->count());
    }

    #[Test]
    public function a_retry_that_still_fails_keeps_the_closure_pending(): void
    {
        ['user' => $user, 'incident' => $incident] = $this->pendingClosure();

        $this->actingAs($this->admin())
            ->post("/admin/closures/{$incident->ulid}/retry", ['expected_attempts' => 1])
            ->assertRedirect();

        $this->assertNull($user->refresh()->anonymized_at);
        $incident->refresh();
        $this->assertSame(AccountClosureIncidentStatus::Pending, $incident->status);
        $this->assertSame(2, $incident->attempts);
        $this->assertSame(2, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_files_failed')->count());
    }

    #[Test]
    public function a_retry_from_a_stale_page_does_nothing(): void
    {
        ['user' => $user, 'incident' => $incident, 'working' => $working] = $this->pendingClosure();
        Storage::set('local', $working);

        $this->actingAs($this->admin())
            ->post("/admin/closures/{$incident->ulid}/retry", ['expected_attempts' => 5])
            ->assertSessionHasErrors('expected_attempts');

        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertSame(1, $incident->refresh()->attempts);
    }

    #[Test]
    public function a_pending_closure_cannot_be_confirmed(): void
    {
        ['incident' => $incident] = $this->pendingClosure();

        $this->actingAs($this->admin())->post("/admin/closures/{$incident->ulid}/confirm")->assertSessionHasErrors('incident');

        $incident->refresh();
        $this->assertSame(AccountClosureIncidentStatus::Pending, $incident->status);
        $this->assertNull($incident->confirmed_at);
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_incident_confirmed')->count());
    }

    #[Test]
    public function a_resolved_closure_is_confirmed_once_with_who_and_when(): void
    {
        ['incident' => $incident, 'working' => $working] = $this->pendingClosure();
        Storage::set('local', $working);
        $this->travel(1)->days();
        $this->artisan('retention:execute')->assertSuccessful();
        $this->assertSame(AccountClosureIncidentStatus::Resolved, $incident->refresh()->status);

        $admin = $this->admin();
        $this->actingAs($admin)->post("/admin/closures/{$incident->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $incident->refresh();
        $this->assertSame(AccountClosureIncidentStatus::Confirmed, $incident->status);
        $this->assertSame((int) $admin->getKey(), $incident->confirmed_by);
        $this->assertNotNull($incident->confirmed_at);

        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_incident_confirmed')->sole();
        $this->assertSame((int) $admin->getKey(), (int) $event->causer_id);
        $this->assertSame($incident->ulid, $event->properties['incident'] ?? null);

        // Confirmado sai do que pede atenção; uma segunda confirmação, ou uma nova tentativa, recusa-se.
        $this->actingAs($admin)->get('/admin/closures')->assertInertia(
            fn (AssertableInertia $page) => $page->where('adminAlerts.closureIncidents', 0)->where('incidents.data', []),
        );
        $this->actingAs($admin)->get('/admin/closures?status=all')->assertInertia(
            fn (AssertableInertia $page) => $page->where('incidents.data.0.status', 'confirmed')
                ->where('incidents.data.0.confirmerName', 'Operadora da Plataforma'),
        );
        $this->actingAs($admin)->post("/admin/closures/{$incident->ulid}/confirm")->assertSessionHasErrors('incident');
        $this->actingAs($admin)->post("/admin/closures/{$incident->ulid}/retry", ['expected_attempts' => 2])->assertSessionHasErrors('incident');
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_incident_confirmed')->count());
    }

    #[Test]
    public function a_retry_while_another_attempt_is_running_does_nothing(): void
    {
        ['user' => $user, 'incident' => $incident, 'working' => $working] = $this->pendingClosure();
        Storage::set('local', $working);
        $lock = Cache::lock('account-closure:attempt:'.$user->getKey(), 60);
        $this->assertTrue($lock->get());

        $this->actingAs($this->admin())
            ->post("/admin/closures/{$incident->ulid}/retry", ['expected_attempts' => 1])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertSame(1, $incident->refresh()->attempts);
        $lock->release();
    }

    #[Test]
    public function a_support_session_cannot_start_on_an_account_with_a_pending_closure(): void
    {
        ['user' => $user] = $this->pendingClosure();
        $technician = $this->admin();
        $technician->forceFill(['is_support_technician' => true])->save();
        $organization = $user->personalOrganization();
        $this->assertNotNull($organization);

        $this->actingAs($technician)
            ->post("/admin/accounts/{$organization->ulid}/impersonate", ['category' => 'diagnosis'])
            ->assertForbidden();

        $this->assertFalse(session()->has('impersonator_id'));
    }
}

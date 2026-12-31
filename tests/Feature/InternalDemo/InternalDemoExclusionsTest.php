<?php

namespace Tests\Feature\InternalDemo;

use App\Actions\Admin\SetTestAccount;
use App\Actions\Collaboration\CollaborationInvitations;
use App\Actions\Organizations\ActivateProTrial;
use App\Actions\Organizations\AddOrganizationMember;
use App\Actions\Organizations\CreateInstitutionalOrganization;
use App\Actions\Organizations\CreateOrRenewOrganizationInvitation;
use App\Actions\Sharing\CrossAccountShares;
use App\Actions\Support\OpenSupportRequest;
use App\Actions\Usage\SetUsageClassification;
use App\Mail\AccountEmailChangedMail;
use App\Mail\TrialReminderMail;
use App\Models\Instrument;
use App\Models\Organization;
use App\Models\PaymentStatus;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use App\Models\SupportCategory;
use App\Models\SupportNotificationDelivery;
use App\Models\SupportNotificationType;
use App\Models\SupportRecipientRole;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\Usage\AggregateUsage;
use App\Services\Usage\Insights\InsightsScope;
use App\Services\Usage\Insights\OnlineNow;
use App\Services\Usage\Insights\UsageFilters;
use App\Support\Collaboration\ColleagueSearch;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Commercial\CommercialFilters;
use App\Support\Commercial\CommercialListing;
use App\Support\Commercial\CommercialMetrics;
use App\Support\Commercial\CurrentSubscriptions;
use App\Support\Commercial\FounderSeats;
use App\Support\Commercial\PendingTransferRequests;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Sharing\MaterialSharing;
use App\Support\Support\SupportNotifier;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialBackoffice;
use App\Support\Trial\TrialNotices;
use App\Support\Usage\UsageClassification;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageFeature;
use App\Support\Usage\UsageRecorder;
use App\Support\Usage\UsageSegment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Usage\Concerns\SetsUsageCoverage;
use Tests\TestCase;

/**
 * A conta de demonstração interna fica fora dos indicadores comerciais, das métricas de
 * utilização e das comunicações automáticas, e isolada das funcionalidades entre contas.
 *
 * Um teste por ponto de leitura ou de entrada, e em cada um uma conta REAL ao lado, para provar
 * que o ponto continua a contar (ou a deixar passar) o que deve. A conta de demonstração é marcada
 * SÓ com `is_internal_demo`: sem a marca comercial nem a classificação de utilização, para provar
 * que é esta marca, e nenhuma outra, que a exclui. SÓ DADOS FICTÍCIOS.
 */
class InternalDemoExclusionsTest extends TestCase
{
    use RefreshDatabase, SetsUsageCoverage, SubscribesOrganizations;

    private User $demo;

    private User $real;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'billing.bank_transfer.enabled' => true,
            'billing.bank_transfer.iban' => 'PT50000000000000000000000',
            'billing.bank_transfer.window_days' => 15,
            'billing.prices.pro' => 4990,
            'billing.founder.price_cents' => 2990,
            'billing.founder.seats' => 250,
            'billing.founder.deadline' => '2027-03-31',
            'trial.pro_days' => 30,
            'trial.reminders.enabled' => true,
            'trial.reminders.emails_enabled' => true,
            'trial.reminders.active_since' => '2026-01-01',
        ]);

        $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'Europe/Lisbon'));
        $this->withoutVite();

        $this->demo = User::factory()->create(['name' => 'Docente de demonstração', 'email' => 'demo-ficticia@lapispro.invalid']);
        $this->real = User::factory()->create(['name' => 'Professora Real Fictícia', 'email' => 'real-ficticia@example.test']);
        $this->demoOrganization()->forceFill(['is_internal_demo' => true])->save();
    }

    private function demoOrganization(): Organization
    {
        return $this->demo->personalOrganization() ?? $this->fail('Sem organização.');
    }

    private function realOrganization(): Organization
    {
        return $this->real->personalOrganization() ?? $this->fail('Sem organização.');
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    private function paidPayment(Organization $organization, int $cents): void
    {
        SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'amount_cents' => $cents,
            'currency' => 'EUR',
            'status' => PaymentStatus::Paid,
            'paid_at' => Carbon::now(),
        ]);
    }

    private function assertRefused(callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $this->assertContains(InternalDemo::REFUSAL, collect($exception->errors())->flatten()->all());

            return;
        }

        $this->fail('A operação devia ter sido recusada.');
    }

    // ------------------------------------------------------------ indicadores comerciais

    #[Test]
    public function the_commercial_dashboard_counts_and_sums_leave_the_demo_out(): void
    {
        $this->subscribeOrganizationTo($this->demoOrganization(), 'pro');
        $this->subscribeOrganizationTo($this->realOrganization(), 'pro');
        $this->paidPayment($this->demoOrganization(), 9999);
        $this->paidPayment($this->realOrganization(), 4990);

        $snapshot = app(CommercialMetrics::class)->snapshot();

        $this->assertSame(Organization::query()->count() - 1, $snapshot['accounts']['total']);
        $this->assertSame(1, $snapshot['accounts']['by_plan']['pro']);
        $this->assertSame(1, $snapshot['accounts']['paying']);
        $this->assertSame(4990, $snapshot['revenue']['total_cents']);
        $this->assertSame(1, $snapshot['revenue']['paid_count']);
    }

    #[Test]
    public function the_commercial_listing_and_its_csv_leave_the_demo_out(): void
    {
        $this->demoOrganization()->forceFill(['name' => 'Organização Demo Fictícia'])->save();
        $this->realOrganization()->forceFill(['name' => 'Organização Real Fictícia'])->save();

        $listed = app(CommercialListing::class)->query(new CommercialFilters)->pluck('organization_id')->map(fn ($id): int => (int) $id)->all();
        $this->assertContains($this->realOrganization()->id, $listed);
        $this->assertNotContains($this->demoOrganization()->id, $listed);

        $csv = (string) $this->actingAs($this->admin())->get('/admin/commercial/export')->streamedContent();
        $this->assertStringContainsString('Organização Real Fictícia', $csv);
        $this->assertStringNotContainsString('Organização Demo Fictícia', $csv);
    }

    #[Test]
    public function the_demo_never_takes_a_founder_seat_nor_checks_out(): void
    {
        $this->assertNull(app(FounderSeats::class)->claim($this->demoOrganization()));
        $this->assertNotNull(app(FounderSeats::class)->claim($this->realOrganization()));
        $this->assertSame(1, DB::table('founder_seats')->count());

        $checkout = [
            'name' => 'Escola Fictícia de Exemplo',
            'tax_number' => '501234567',
            'address_line1' => 'Rua de Exemplo, 1',
            'postal_code' => '1000-001',
            'city' => 'Lisboa',
            'country' => 'PT',
            'email' => 'faturacao@example.invalid',
            'quoted_price_cents' => 4990,
        ];
        // A conta real pode; a de demonstração não.
        $this->actingAs($this->real)->withSession(['organization_id' => $this->realOrganization()->id])
            ->post('/settings/plan/checkout', $checkout)
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->assertSame(1, SubscriptionPayment::withoutGlobalScope('organization')->where('organization_id', $this->realOrganization()->id)->count());

        $this->actingAs($this->demo)->withSession(['organization_id' => $this->demoOrganization()->id])
            ->post('/settings/plan/checkout', [
                'name' => 'Escola Fictícia de Exemplo',
                'tax_number' => '501234567',
                'address_line1' => 'Rua de Exemplo, 1',
                'postal_code' => '1000-001',
                'city' => 'Lisboa',
                'country' => 'PT',
                'email' => 'faturacao@example.invalid',
                'quoted_price_cents' => 4990,
            ])
            ->assertForbidden();
        $this->assertSame(0, SubscriptionPayment::withoutGlobalScope('organization')->where('organization_id', $this->demoOrganization()->id)->count());
    }

    #[Test]
    public function a_pending_transfer_of_the_demo_raises_no_backoffice_alert(): void
    {
        foreach ([$this->demoOrganization(), $this->realOrganization()] as $organization) {
            SubscriptionPayment::withoutGlobalScope('organization')->create([
                'organization_id' => $organization->getKey(),
                'amount_cents' => 4990,
                'currency' => 'EUR',
                'status' => PaymentStatus::Pending,
                'provider' => 'bank_transfer',
                'provider_reference' => 'LPRO-'.strtoupper(substr(md5((string) $organization->id), 0, 6)),
            ]);
        }

        $organizations = app(PendingTransferRequests::class)->awaiting()->pluck('organization_id')->map(fn ($id): int => (int) $id)->all();
        $this->assertSame([$this->realOrganization()->id], $organizations);
    }

    #[Test]
    public function trial_metrics_and_trial_notices_leave_the_demo_out(): void
    {
        $this->demoOrganization()->forceFill(['is_internal_demo' => false])->save();
        app(ActivateProTrial::class)->activate($this->demo, $this->demoOrganization()->fresh());
        app(ActivateProTrial::class)->activate($this->real, $this->realOrganization()->fresh());
        $this->demoOrganization()->forceFill(['is_internal_demo' => true])->save();

        $this->assertSame(1, app(TrialBackoffice::class)->metrics()['active']);
        $this->assertTrue(TrialNotices::isTestOrInternal($this->demoOrganization()));
        $this->assertFalse(TrialNotices::isTestOrInternal($this->realOrganization()));
    }

    // ------------------------------------------------------------ comunicações automáticas

    #[Test]
    public function the_trial_reminder_run_sends_and_records_nothing_for_the_demo(): void
    {
        Mail::fake();
        $this->demoOrganization()->forceFill(['is_internal_demo' => false])->save();
        $trial = app(ActivateProTrial::class)->activate($this->demo, $this->demoOrganization()->fresh());
        app(ActivateProTrial::class)->activate($this->real, $this->realOrganization()->fresh());
        $this->demoOrganization()->forceFill(['is_internal_demo' => true])->save();

        // Dentro da janela do aviso dos 7 dias, numa hora em que o comando envia.
        $this->travelTo($trial->ends_at->copy()->subDays(6)->setTimezone('Europe/Lisbon')->setTime(10, 30));
        $this->artisan('trial:send-reminders')->assertSuccessful();

        $this->assertSame(0, DB::table('trial_reminders')->where('organization_id', $this->demoOrganization()->id)->count());
        // A conta real, no mesmo instante, recebe o aviso: o comando correu de facto.
        $this->assertSame(1, DB::table('trial_reminders')->where('organization_id', $this->realOrganization()->id)->count());
        Mail::assertNotOutgoing(fn (TrialReminderMail $mail): bool => $mail->hasTo($this->demo->email));
        Mail::assertOutgoingCount(1);
    }

    #[Test]
    public function no_email_leaves_for_the_demo_whatever_sends_it(): void
    {
        config(['mail.default' => 'array']);
        $transport = fn () => app('mailer')->getSymfonyTransport();

        Mail::to($this->demo->email)->send(new AccountEmailChangedMail(now()));
        Mail::to(mb_strtoupper($this->demo->email))->send(new AccountEmailChangedMail(now()));
        $this->demo->sendPasswordResetNotification('token-ficticio');
        $this->assertCount(0, $transport()->messages());

        // Uma mensagem com um destinatário da demonstração não sai para nenhum.
        Mail::to([$this->real->email, $this->demo->email])->send(new AccountEmailChangedMail(now()));
        $this->assertCount(0, $transport()->messages());

        // E as outras contas continuam a receber.
        Mail::to($this->real->email)->send(new AccountEmailChangedMail(now()));
        $this->real->sendPasswordResetNotification('token-ficticio');
        $this->assertCount(2, $transport()->messages());
    }

    // ------------------------------------------------------------ métricas de utilização

    #[Test]
    public function the_recorder_writes_no_usage_event_for_the_demo(): void
    {
        $this->startUsageCollectionAt('2026-10-01 00:00:00');
        Route::middleware(['web', 'auth', 'organization'])->post('/_usage/demo-view', function (UsageRecorder $recorder) {
            $recorder->view(UsageFeature::Lessons);

            return response('ok');
        });

        foreach ([$this->demo, $this->real] as $user) {
            $this->actingAs($user)->withSession(['organization_id' => $user->personalOrganization()?->id])->post('/_usage/demo-view')->assertOk();
        }

        $this->assertSame([$this->real->id], DB::table('usage_events')->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
    }

    #[Test]
    public function the_aggregation_builds_no_rollup_nor_first_steps_for_the_demo(): void
    {
        $this->startUsageCollectionAt('2026-10-01 00:00:00');
        // Eventos que já estivessem lá (de antes da marca, por exemplo) não entram nos agregados.
        $this->seedUsageEvent($this->demo->id, $this->demoOrganization()->id, '2026-10-11', UsageEventType::FeatureViewed, ['feature' => 'lessons']);
        $this->seedUsageEvent($this->real->id, $this->realOrganization()->id, '2026-10-11', UsageEventType::FeatureViewed, ['feature' => 'lessons']);

        app(AggregateUsage::class)->run(CarbonImmutable::now());

        $this->assertSame([$this->realOrganization()->id], DB::table('usage_daily_rollups')->distinct()->pluck('organization_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(0, DB::table('usage_user_states')->where('user_id', $this->demo->id)->count());
        $this->assertSame(1, DB::table('usage_user_states')->where('user_id', $this->real->id)->count());
    }

    #[Test]
    public function the_usage_panels_scope_leaves_the_demo_out_of_every_segment(): void
    {
        foreach ([[$this->demo, $this->demoOrganization()], [$this->real, $this->realOrganization()]] as [$user, $organization]) {
            DB::table('usage_daily_rollups')->insert([
                'day' => '2026-10-11', 'user_id' => $user->id, 'organization_id' => $organization->id, 'feature' => 'lessons',
                'views' => 1, 'actions' => 0, 'useful_actions' => 0, 'items' => 0, 'items_created' => 0, 'items_changed' => 0, 'items_unchanged' => 0, 'failures' => 0,
            ]);
        }

        // Em cada segmento, as duas organizações com a classificação desse segmento: a real entra, a de demonstração não.
        foreach (UsageSegment::cases() as $segment) {
            foreach ([$this->demoOrganization(), $this->realOrganization()] as $organization) {
                $organization->forceFill(['usage_classification' => $segment->value])->save();
            }

            $scope = new InsightsScope(UsageFilters::preset(30, CarbonImmutable::parse('2026-10-12'), $segment), app(CurrentSubscriptions::class));
            $organizations = $scope->rollups()->pluck('r.organization_id')->map(fn ($id): int => (int) $id)->all();

            $this->assertContains($this->realOrganization()->id, $organizations, $segment->value);
            $this->assertNotContains($this->demoOrganization()->id, $organizations, $segment->value);
            $this->assertContains($this->real->id, $scope->userIds(), $segment->value);
            $this->assertNotContains($this->demo->id, $scope->userIds(), $segment->value);
        }
    }

    // ------------------------------------------------------------ isolamento

    #[Test]
    public function collaboration_invitations_never_reach_the_demo_nor_leave_it(): void
    {
        config(['lapis.personal_collaboration_enabled' => true]);
        $this->subscribeOrganizationTo($this->realOrganization(), 'pro');
        $this->subscribeOrganizationTo($this->demoOrganization(), 'pro');
        $invitations = app(CollaborationInvitations::class);

        $this->assertRefused(fn () => $invitations->inviteByEmail($this->real, $this->demo->email, null));
        $this->assertRefused(fn () => $invitations->inviteByEmail($this->real, mb_strtoupper($this->demo->email), null));
        $this->assertRefused(fn () => $invitations->inviteByEmail($this->demo, $this->real->email, null));
        $this->assertRefused(fn () => $invitations->inviteFound($this->real, $this->demo, null));
        $this->assertRefused(fn () => $invitations->createCode($this->demo, null));

        [, $code] = $invitations->createCode($this->real, null);
        $this->assertRefused(fn () => $invitations->redeemCode($this->demo, $code));

        $this->assertSame(0, DB::table('collaboration_relationships')->count());
        $this->assertSame(0, DB::table('collaboration_invitations')->where('inviter_id', $this->demo->id)->count());
        $this->assertFalse(app(PersonalCollaboration::class)->participates($this->demo));
        $this->assertTrue(app(PersonalCollaboration::class)->participates($this->real));
    }

    #[Test]
    public function the_colleague_search_never_finds_anyone_for_the_demo(): void
    {
        config([
            'lapis.personal_collaboration_enabled' => true,
            'lapis.legal.personal_collaboration_effective_from' => '2026-10-01',
            'lapis.legal.colleague_search_effective_from' => '2026-10-01',
        ]);
        $this->subscribeOrganizationTo($this->demoOrganization(), 'pro');
        $this->actingAs($this->real)->withSession(['organization_id' => $this->realOrganization()->id])
            ->post('/colaboracao/colegas/pesquisa/preferencia', ['findable_by_name' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame([], app(ColleagueSearch::class)->search($this->demo, 'Professora')['results']);

        // Quem não é da demonstração encontra a mesma pessoa.
        $other = User::factory()->create(['name' => 'Outra Docente Fictícia', 'email' => 'outra-ficticia@example.test']);
        $this->subscribeOrganizationTo($other->personalOrganization() ?? $this->fail('Sem organização.'), 'pro');
        $this->assertCount(1, app(ColleagueSearch::class)->search($other, 'Professora')['results']);
    }

    #[Test]
    public function material_sharing_neither_sends_to_the_demo_nor_lets_it_take_part(): void
    {
        config(['lapis.personal_collaboration_enabled' => true, 'lapis.material_sharing_enabled' => true]);

        $this->assertRefused(fn () => app(CrossAccountShares::class)->assertMaySend($this->real, new Instrument, $this->demo->email));
        $this->assertRefused(fn () => app(CrossAccountShares::class)->assertMaySend($this->demo, new Instrument, $this->real->email));
        // Com a organização de cada um resolvida e o mesmo plano: só a marca as distingue.
        $this->subscribeOrganizationTo($this->demoOrganization(), 'pro');
        $this->subscribeOrganizationTo($this->realOrganization(), 'pro');
        $tenancy = app(CurrentOrganization::class);
        $this->assertTrue($tenancy->runFor($this->realOrganization(), fn (): bool => app(MaterialSharing::class)->participates($this->real)));
        $this->assertFalse($tenancy->runFor($this->demoOrganization(), fn (): bool => app(MaterialSharing::class)->participates($this->demo)));
    }

    #[Test]
    public function no_organization_invites_the_demo_nor_takes_it_in(): void
    {
        $school = app(CreateInstitutionalOrganization::class)->create('Escola Fictícia de Exemplo', $this->real, Plan::query()->where('key', 'institutional')->first());

        $this->assertRefused(fn () => app(CreateOrRenewOrganizationInvitation::class)->invite($school, $this->real, $this->demo->email));
        $this->assertRefused(fn () => app(AddOrganizationMember::class)->add($school, $this->demo));
        $this->assertRefused(fn () => app(AddOrganizationMember::class)->add($this->demoOrganization(), $this->real));

        $this->assertSame(0, DB::table('organization_invitations')->count());
        $this->assertSame(1, DB::table('organization_memberships')->where('user_id', $this->demo->id)->count());
        $this->assertTrue(app(AddOrganizationMember::class)->add($school, User::factory()->create()));
    }

    #[Test]
    public function the_recorder_write_itself_refuses_the_demo_organization(): void
    {
        $this->startUsageCollectionAt('2026-10-01 00:00:00');
        $write = new \ReflectionMethod(UsageRecorder::class, 'write');

        foreach ([[$this->demo, $this->demoOrganization()], [$this->real, $this->realOrganization()]] as [$user, $organization]) {
            $write->invoke(app(UsageRecorder::class), [
                'user_id' => $user->id, 'organization_id' => $organization->id,
                'occurred_at' => '2026-10-12 10:00:00', 'occurred_on' => '2026-10-12',
                'feature' => 'lessons', 'event' => UsageEventType::FeatureViewed->value, 'kind' => 'view',
                'item_count' => null, 'items_created' => null, 'items_changed' => null, 'items_unchanged' => null,
                'failure_code' => null, 'dedupe_key' => hash('sha256', 'escrita-'.$user->id), 'created_at' => '2026-10-12 10:00:00',
            ]);
        }

        $this->assertSame([$this->real->id], DB::table('usage_events')->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
    }

    #[Test]
    public function online_now_leaves_the_demo_out(): void
    {
        foreach ([$this->demo, $this->real] as $user) {
            DB::table('sessions')->insert([
                'id' => 'sessao-ficticia-'.$user->id,
                'user_id' => $user->id,
                'ip_address' => null,
                'user_agent' => null,
                'payload' => base64_encode(serialize([])),
                'last_activity' => now()->getTimestamp(),
            ]);
        }

        $emails = array_column(app(OnlineNow::class)->build(CarbonImmutable::now())['people'], 'email');

        $this->assertContains($this->real->email, $emails);
        $this->assertNotContains($this->demo->email, $emails);
    }

    #[Test]
    public function the_marks_that_follow_from_it_cannot_be_dropped(): void
    {
        $admin = $this->admin();

        try {
            app(SetUsageClassification::class)->set($this->demoOrganization(), $admin, UsageClassification::Real);
            $this->fail('A classificação devia ter sido recusada.');
        } catch (ValidationException) {
        }

        try {
            app(SetTestAccount::class)->set($this->demoOrganization(), $admin, false);
            $this->fail('A marca de teste devia ter sido recusada.');
        } catch (ValidationException) {
        }

        $this->assertSame('test', app(SetUsageClassification::class)->set($this->demoOrganization(), $admin, UsageClassification::Test)->usage_classification);
        $this->assertSame('real', app(SetUsageClassification::class)->set($this->realOrganization(), $admin, UsageClassification::Real)->usage_classification);
    }

    #[Test]
    public function the_demo_is_never_made_the_owner_of_a_school(): void
    {
        $this->assertRefused(fn () => app(CreateInstitutionalOrganization::class)->create('Escola Fictícia de Exemplo', $this->demo, Plan::query()->where('key', 'institutional')->first()));
        $this->assertSame(1, DB::table('organization_memberships')->where('user_id', $this->demo->id)->count());
    }

    #[Test]
    public function a_support_notice_for_the_demo_is_neither_sent_nor_left_pending(): void
    {
        Mail::fake();
        config(['lapis.support.inbox' => 'suporte-ficticio@example.test']);
        $open = fn (User $user): SupportRequest => app(OpenSupportRequest::class)->open([
            'category' => SupportCategory::Imports->value,
            'subject' => 'A pauta não importa',
            'description' => 'O ficheiro dá erro.',
        ], $user, $user->personalOrganization());

        $demoRequest = $open($this->demo);
        $realRequest = $open($this->real);

        $requester = fn (SupportRequest $request): int => SupportNotificationDelivery::query()
            ->where('support_request_id', $request->getKey())
            ->where('recipient_role', SupportRecipientRole::Requester->value)
            ->count();

        $this->assertFalse(app(SupportNotifier::class)->send($demoRequest, SupportNotificationType::RequestReplied)->exists);
        $this->assertSame(0, $requester($demoRequest));
        $this->assertTrue(app(SupportNotifier::class)->send($realRequest, SupportNotificationType::RequestReplied)->exists);
        $this->assertGreaterThan(0, $requester($realRequest));
        Mail::assertNotOutgoing(fn (Mailable $mail): bool => $mail->hasTo($this->demo->email));
    }

    #[Test]
    public function the_rule_holds_whichever_organization_is_resolved(): void
    {
        $tenancy = app(CurrentOrganization::class);

        // Sem inquilino, e com o inquilino da própria conta (sem consulta: é a dona).
        $this->assertTrue(InternalDemo::involvesUser($this->demo));
        $this->assertTrue($tenancy->runFor($this->demoOrganization(), fn (): bool => InternalDemo::involvesUser($this->demo)));
        $this->assertFalse($tenancy->runFor($this->realOrganization(), fn (): bool => InternalDemo::involvesUser($this->real)));

        // Com o inquilino de OUTRA conta, autenticada ou não: vai à base e continua a saber.
        $this->assertTrue($tenancy->runFor($this->realOrganization(), fn (): bool => InternalDemo::involvesUser($this->demo)));
        $this->actingAs($this->demo);
        $this->assertTrue($tenancy->runFor($this->realOrganization(), fn (): bool => InternalDemo::involvesUser($this->demo)));
        $this->assertFalse($tenancy->runFor($this->demoOrganization(), fn (): bool => InternalDemo::involvesUser($this->real)));
    }
}

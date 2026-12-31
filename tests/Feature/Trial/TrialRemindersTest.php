<?php

namespace Tests\Feature\Trial;

use App\Actions\Organizations\ActivateProTrial;
use App\Mail\TrialReminderMail;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use App\Models\TrialReminder;
use App\Models\TrialReminderEmailStatus;
use App\Models\TrialReminderStage;
use App\Models\User;
use App\Services\Organizations\ChangeOrganizationPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialNotices;
use App\Support\Trial\TrialReminderRecorder;
use App\Support\Trial\TrialReminderSchedule;
use App\Support\Trial\TrialReminderState;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * Os avisos de fim do período experimental Pro: o calendário (7, 3, 1 dia e o
 * fim), nada retroativo, uma vez por etapa (também com falhas e passagens em
 * simultâneo), o cancelamento ao aderir ou perder a elegibilidade, o pedido em
 * validação, a campanha Membro Fundador vinda da configuração, as exclusões,
 * o fuso e o formato DD/MM/AAAA.
 *
 * O relógio é fixo: o período começa a 05/01/2027 às 10:00 (Lisboa) e termina
 * a 04/02/2027 às 10:00 — antes do fim da campanha Fundador da configuração.
 */
class TrialRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'trial.pro_days' => 30,
            'trial.reminders.enabled' => true,
            'trial.reminders.emails_enabled' => true,
            // O mecanismo «corre» desde muito antes: estes testes são sobre o
            // calendário. A ativação tem testes próprios, sem esta data.
            'trial.reminders.active_since' => '2026-01-01',
            'trial.reminders.email_retry_hours' => [1, 4, 12],
            'billing.bank_transfer.enabled' => true,
            'billing.bank_transfer.iban' => 'PT50000000000000000000000',
            'billing.bank_transfer.beneficiary' => 'Exemplo',
            'billing.prices.pro' => 4990,
            'billing.founder.price_cents' => 2990,
            'billing.founder.seats' => 250,
            'billing.founder.deadline' => '2027-03-31',
            'billing.period_months' => 12,
        ]);

        $this->travelTo(Carbon::parse('2027-01-05 10:00', 'Europe/Lisbon'));
    }

    /**
     * @return array{User, Organization, OrganizationSubscription}
     */
    protected function startTrial(?User $user = null): array
    {
        $user ??= User::factory()->create(['email' => 'professora.ficticia@exemplo.test']);
        $organization = $user->personalOrganization();
        $trial = app(ActivateProTrial::class)->activate($user, $organization->fresh());

        return [$user, $organization->fresh(), $trial];
    }

    protected function at(OrganizationSubscription $trial, string $offset): void
    {
        $this->travelTo($trial->ends_at->copy()->modify($offset));
    }

    protected function state(Organization $organization): TrialReminderState
    {
        $notices = app(TrialNotices::class);
        $trial = $notices->trialOf($organization->fresh());
        $this->assertNotNull($trial);

        return $notices->assess($organization->fresh(), $trial);
    }

    /** Autenticado na conta pessoal, como num pedido real. */
    protected function signedIn(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $user->personalOrganization()->id]);
    }

    protected function runCommand(): void
    {
        $this->artisan('trial:send-reminders')->assertSuccessful();
    }

    /**
     * @return Collection<int, TrialReminder>
     */
    protected function reminders(OrganizationSubscription $trial)
    {
        return TrialReminder::withoutGlobalScope('organization')
            ->where('organization_subscription_id', $trial->getKey())
            ->get()
            ->keyBy(fn (TrialReminder $reminder): string => $reminder->stage->value);
    }

    // ------------------------------------------------------------ o calendário

    #[Test]
    public function each_day_has_at_most_one_stage_counted_in_calendar_days_from_the_effective_end(): void
    {
        [, $organization, $trial] = $this->startTrial();

        $expected = [
            '-10 days' => null,
            '-8 days' => null,
            '-7 days' => TrialReminderStage::SevenDays,
            '-5 days' => TrialReminderStage::SevenDays,
            '-4 days' => TrialReminderStage::SevenDays,
            '-3 days' => TrialReminderStage::ThreeDays,
            '-2 days' => TrialReminderStage::ThreeDays,
            '-1 day' => TrialReminderStage::OneDay,
            '-1 hour' => TrialReminderStage::OneDay,
            '+1 second' => TrialReminderStage::Ended,
            '+6 days' => TrialReminderStage::Ended,
            '+8 days' => null,
        ];

        foreach ($expected as $offset => $stage) {
            $this->at($trial, $offset);
            $this->assertSame($stage, $this->state($organization)->stage, "às {$offset} do fim");
        }
    }

    #[Test]
    public function the_texts_are_the_approved_ones_with_the_real_number_of_days_and_the_date_in_dd_mm_yyyy(): void
    {
        [$user, $organization, $trial] = $this->startTrial();
        $notices = app(TrialNotices::class);
        $this->actingAs($user);
        app(CurrentOrganization::class)->set($organization);

        $this->at($trial, '-7 days');
        $notice = $notices->forViewer($organization, $user);
        $this->assertSame('Ainda tem 7 dias para explorar o Lapispro Pro', $notice['title']);
        $this->assertSame('O seu período experimental termina em 04/02/2027. Aproveite os próximos dias para conhecer todas as funcionalidades do plano Pro e descobrir como podem simplificar o seu trabalho enquanto professor.', $notice['paragraphs'][0]);
        $this->assertSame(['Conhecer as vantagens do Pro', 'Aderir ao Pro'], array_column($notice['actions'], 'label'));

        $this->at($trial, '-5 days');
        $this->assertSame('Ainda tem 5 dias para explorar o Lapispro Pro', $notices->forViewer($organization, $user)['title']);

        $this->at($trial, '-3 days');
        $notice = $notices->forViewer($organization, $user);
        $this->assertSame('Faltam 3 dias para terminar o seu período experimental', $notice['title']);
        $this->assertSame(['Continuar com o Pro'], array_column($notice['actions'], 'label'));

        $this->at($trial, '-1 day');
        $notice = $notices->forViewer($organization, $user);
        $this->assertSame('O seu período experimental termina amanhã', $notice['title']);
        $this->assertSame('A partir de 04/02/2027, a sua conta regressará automaticamente ao plano Base, caso não tenha entretanto aderido ao Pro. Os seus registos serão preservados.', $notice['paragraphs'][0]);

        $this->at($trial, '-2 hours');
        $this->assertSame('O seu período experimental termina hoje', $notices->forViewer($organization, $user)['title']);

        $this->at($trial, '+1 minute');
        $notice = $notices->forViewer($organization, $user);
        $this->assertSame('O seu período experimental terminou', $notice['title']);
        $this->assertSame(['Voltar ao Pro', 'Continuar no Base'], array_column($notice['actions'], 'label'));
        $this->assertSame('/settings/plan/checkout', $notice['actions'][0]['href']);
    }

    #[Test]
    public function the_calendar_follows_the_organizations_timezone(): void
    {
        $schedule = app(TrialReminderSchedule::class);
        // Fim a 10/01 às 00:30 de Lisboa — nos Açores ainda é dia 9, às 23:30.
        $endsAt = Carbon::parse('2027-01-10 00:30', 'Europe/Lisbon');
        $now = Carbon::parse('2027-01-09 08:00', 'Europe/Lisbon');

        $this->assertSame(1, $schedule->daysLeft($endsAt, 'Europe/Lisbon', $now));
        $this->assertSame(0, $schedule->daysLeft($endsAt, 'Atlantic/Azores', $now));
        $this->assertSame('10/01/2027', $schedule->date($endsAt, 'Europe/Lisbon'));
        $this->assertSame('09/01/2027', $schedule->date($endsAt, 'Atlantic/Azores'));

        // Nos Açores a hora muda à meia-noite: 28/03/2027 00:00 não existe. A conta
        // faz-se em datas civis e não tropeça nessa meia-noite.
        $azoresEnd = Carbon::parse('2027-03-29 10:00', 'Atlantic/Azores');
        $this->assertSame(2, $schedule->daysLeft($azoresEnd, 'Atlantic/Azores', Carbon::parse('2027-03-27 12:00', 'Atlantic/Azores')));
        $this->assertSame(1, $schedule->daysLeft($azoresEnd, 'Atlantic/Azores', Carbon::parse('2027-03-28 01:30', 'Atlantic/Azores')));
        $this->assertSame('2027-03-28', $schedule->stageStartDate(TrialReminderStage::OneDay, $azoresEnd, 'Atlantic/Azores'));
        $this->assertSame('2027-03-28', $schedule->startsAt(TrialReminderStage::OneDay, $azoresEnd, 'Atlantic/Azores')->format('Y-m-d'));
    }

    // ------------------------------------------------------- no Painel e no topo

    #[Test]
    public function the_owner_sees_the_notice_on_the_dashboard_and_it_disappears_once_dismissed(): void
    {
        [$user, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('trialNotice.stage', 'seven_days')
                ->where('trialNotice.dismissed', false)
                ->where('trialNotice.endsAt', '04/02/2027'));

        $this->signedIn($user)->post('/settings/plan/trial-notice/seven_days/dismissal')->assertRedirect();

        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('trialNotice.dismissed', true));

        // O Plano continua a ter a informação.
        $this->signedIn($user)->get('/settings/plan')
            ->assertInertia(fn (Assert $page) => $page->where('trialNotice.stage', 'seven_days'));

        // A etapa seguinte aparece quando chega, mesmo depois de dispensada a anterior.
        $this->at($trial, '-3 days');
        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('trialNotice.stage', 'three_days')
                ->where('trialNotice.dismissed', false));
    }

    #[Test]
    public function only_the_current_stage_can_be_dismissed(): void
    {
        [$user, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        $this->signedIn($user)->post('/settings/plan/trial-notice/one_day/dismissal')->assertRedirect();

        $this->assertCount(0, $this->reminders($trial));
    }

    #[Test]
    public function a_support_session_neither_sees_nor_dismisses_the_notice(): void
    {
        [$user, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        $this->actingAs($user)->withSession(['organization_id' => $user->personalOrganization()->id, 'impersonator_id' => 999])->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->missing('trialNotice'));

        $this->actingAs($user)->withSession(['organization_id' => $user->personalOrganization()->id, 'impersonator_id' => 999])
            ->post('/settings/plan/trial-notice/seven_days/dismissal')
            ->assertForbidden();

        $this->assertCount(0, $this->reminders($trial));
    }

    #[Test]
    public function without_a_trial_nothing_is_shared_beyond_a_null_notice(): void
    {
        $user = User::factory()->create();

        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('trialNotice', null));
    }

    #[Test]
    public function switched_off_nothing_appears_and_the_command_does_nothing(): void
    {
        config(['trial.reminders.enabled' => false]);
        Mail::fake();
        [$user, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->missing('trialNotice'));

        $this->runCommand();

        Mail::assertNothingSent();
        $this->assertCount(0, $this->reminders($trial));
    }

    // ------------------------------------------------------------------ emails

    #[Test]
    public function the_seven_day_and_the_end_stages_send_one_email_each_and_the_others_none(): void
    {
        Mail::fake();
        [$user, , $trial] = $this->startTrial();

        $this->at($trial, '-7 days');
        $this->runCommand();
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 1);
        Mail::assertSent(TrialReminderMail::class, fn (TrialReminderMail $mail): bool => $mail->hasTo($user->email)
            && $mail->stage === TrialReminderStage::SevenDays
            && $mail->endDate === '04/02/2027');
        $this->assertSame(TrialReminderEmailStatus::Sent, $this->reminders($trial)['seven_days']->email_status);

        $this->at($trial, '-3 days');
        $this->runCommand();
        $this->at($trial, '-1 day');
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 1);
        $this->assertNull($this->reminders($trial)['three_days']->email_status);
        $this->assertNull($this->reminders($trial)['one_day']->email_status);

        $this->at($trial, '+2 hours');
        $this->runCommand();
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 2);
        Mail::assertSent(TrialReminderMail::class, fn (TrialReminderMail $mail): bool => $mail->stage === TrialReminderStage::Ended);
        $this->assertSame(['seven_days', 'three_days', 'one_day', 'ended'], $this->reminders($trial)->keys()->sort(fn ($a, $b) => TrialReminderStage::from($a)->order() <=> TrialReminderStage::from($b)->order())->values()->all());
    }

    #[Test]
    public function a_trial_already_halfway_gets_only_the_current_stage_and_nothing_retroactive(): void
    {
        Mail::fake();
        [, , $trial] = $this->startTrial();

        // O mecanismo liga-se com 2 dias por diante: a etapa dos 7 dias já passou.
        $this->at($trial, '-2 days');
        $this->runCommand();

        Mail::assertNothingSent();
        $this->assertSame(['three_days'], $this->reminders($trial)->keys()->all());
    }

    #[Test]
    public function the_end_email_is_not_sent_late(): void
    {
        Mail::fake();
        [, , $trial] = $this->startTrial();

        $this->at($trial, '+3 days');
        $this->runCommand();

        Mail::assertNothingSent();
        $this->assertSame(TrialReminderEmailStatus::Skipped, $this->reminders($trial)['ended']->email_status);
    }

    #[Test]
    public function an_unsent_email_of_a_past_stage_is_skipped_never_sent_late(): void
    {
        Mail::fake();
        config(['trial.reminders.emails_enabled' => true]);
        [$user, , $trial] = $this->startTrial();

        // Dispensado no próprio dia: a linha nasce pendente, e o comando não chegou a correr nessa etapa.
        $this->at($trial, '-7 days');
        $this->signedIn($user)->post('/settings/plan/trial-notice/seven_days/dismissal');
        $this->assertSame(TrialReminderEmailStatus::Pending, $this->reminders($trial)['seven_days']->email_status);

        $this->at($trial, '-3 days');
        $this->runCommand();

        Mail::assertNothingSent();
        $this->assertSame(TrialReminderEmailStatus::Skipped, $this->reminders($trial)['seven_days']->email_status);
    }

    #[Test]
    public function a_short_smtp_outage_does_not_lose_the_email_and_never_duplicates_it(): void
    {
        [, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        // Duas tentativas falhadas (o servidor de correio em baixo umas horas): o
        // comando termina como falhado, para o `onFailure` do agendamento.
        Mail::shouldReceive('to')->twice()->andThrow(new TransportException('Ligação recusada'));
        $this->artisan('trial:send-reminders')->assertFailed();

        $reminder = $this->reminders($trial)['seven_days'];
        $this->assertSame(TrialReminderEmailStatus::Failed, $reminder->email_status);
        $this->assertSame(1, $reminder->email_attempts);
        $this->assertSame('TransportException', $reminder->email_failure);
        $this->assertNull($reminder->email_sent_at);

        // Antes de passar a espera (1 h), não se tenta de novo.
        $this->travel(30)->minutes();
        $this->runCommand();
        $this->assertSame(1, $this->reminders($trial)['seven_days']->email_attempts);

        $this->travel(31)->minutes();
        $this->artisan('trial:send-reminders')->assertFailed();
        $this->assertSame(2, $this->reminders($trial)['seven_days']->email_attempts);

        // O servidor volta: a 3.ª tentativa, 4 h depois da 2.ª, sai — uma só vez.
        Mail::swap(new MailManager($this->app));
        Mail::fake();
        $this->travel(3)->hours();
        $this->runCommand();
        Mail::assertNothingSent();

        $this->travel(61)->minutes();
        $this->runCommand();
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 1);
        $this->assertSame(TrialReminderEmailStatus::Sent, $this->reminders($trial)['seven_days']->email_status);
        $this->assertSame(3, $this->reminders($trial)['seven_days']->email_attempts);
    }

    #[Test]
    public function after_the_spaced_attempts_the_email_stays_failed_and_visible(): void
    {
        [, $organization, $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        Mail::shouldReceive('to')->times(4)->andThrow(new RuntimeException('SMTP em baixo'));

        foreach ([0, 1, 4, 12, 24] as $hours) {
            $this->travel($hours)->hours();
            $this->artisan('trial:send-reminders');
        }

        $reminder = $this->reminders($trial)['seven_days'];
        $this->assertSame(TrialReminderEmailStatus::Failed, $reminder->email_status);
        $this->assertSame(4, $reminder->email_attempts);

        // Nem a passagem à etapa seguinte nem a adesão o convertem em «sem email».
        $this->at($trial, '-3 days');
        $this->runCommand();
        app(ChangeOrganizationPlan::class)->to($organization, Plan::where('key', 'pro')->firstOrFail());
        $this->runCommand();

        $this->assertSame(TrialReminderEmailStatus::Failed, $this->reminders($trial)['seven_days']->email_status);
    }

    #[Test]
    public function dismissing_while_the_command_runs_does_not_send_the_email_twice(): void
    {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        [, $organization, $trial] = $this->startTrial($user);
        $this->at($trial, '-7 days');
        $this->runCommand();
        $this->assertSame(TrialReminderEmailStatus::Skipped, $this->reminders($trial)['seven_days']->email_status);
        $user->forceFill(['email_verified_at' => Carbon::now()])->save();

        // A passagem agendada (ou uma manual em paralelo) corre entre a leitura e a
        // escrita da dispensa feita no browser.
        $fired = false;
        TrialReminder::retrieved(function () use (&$fired): void {
            if ($fired) {
                return;
            }

            $fired = true;
            $this->artisan('trial:send-reminders')->assertSuccessful();
        });

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            app(TrialReminderRecorder::class)->dismiss($this->state($organization), 'strip');
        });

        $this->travel(1)->hours();
        $this->runCommand();
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 1);
        $this->assertSame(TrialReminderEmailStatus::Sent, $this->reminders($trial)['seven_days']->email_status);
    }

    #[Test]
    public function no_email_for_a_stage_that_began_before_the_mechanism_was_switched_on(): void
    {
        config(['trial.reminders.active_since' => null]);
        Mail::fake();

        // Uma conta já a 5 dias do fim quando o mecanismo corre pela primeira vez, e
        // outra a 10 dias.
        [, , $halfway] = $this->startTrial(User::factory()->create());
        [, , $later] = $this->startTrial(User::factory()->create());
        $this->travelTo($halfway->ends_at->copy()->subDays(5));
        $later->forceFill(['ends_at' => Carbon::now()->addDays(10)])->save();
        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $later->organization_id)
            ->where('status', 'active')
            ->where('starts_at', '>', Carbon::now())
            ->update(['starts_at' => Carbon::now()->addDays(10)]);

        $this->runCommand();

        // A da etapa já começada fica com o aviso na aplicação, sem email.
        Mail::assertNothingSent();
        $this->assertSame(TrialReminderEmailStatus::Skipped, $this->reminders($halfway)['seven_days']->email_status);

        // A outra chega à etapa dos 7 dias depois da ativação: recebe-o.
        $this->travel(3)->days();
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 1);
        Mail::assertSent(TrialReminderMail::class, fn (TrialReminderMail $mail): bool => $mail->stage === TrialReminderStage::SevenDays);
    }

    #[Test]
    public function the_activation_date_can_be_configured(): void
    {
        config(['trial.reminders.active_since' => '2027-02-01']);
        Mail::fake();
        [, , $trial] = $this->startTrial();

        // A etapa dos 7 dias (28/01) começou antes de 01/02: sem email; o fim (04/02), depois: com email.
        $this->at($trial, '-7 days');
        $this->runCommand();
        $this->at($trial, '+1 hour');
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 1);
        Mail::assertSent(TrialReminderMail::class, fn (TrialReminderMail $mail): bool => $mail->stage === TrialReminderStage::Ended);
    }

    #[Test]
    public function an_owner_without_a_trial_costs_no_extra_query(): void
    {
        $user = User::factory()->create();

        $count = function () use ($user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->signedIn($user)->get('/dashboard')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $count();
        config(['trial.reminders.enabled' => false]);
        $without = $count();
        config(['trial.reminders.enabled' => true]);
        $with = $count();

        $this->assertSame($without, $with, 'o aviso do período experimental não pode custar consultas a quem não o tem');
    }

    #[Test]
    public function after_the_end_the_founder_offer_invites_to_come_back(): void
    {
        [$user, $organization, $trial] = $this->startTrial();
        app(CurrentOrganization::class)->set($organization);
        $this->at($trial, '+1 hour');

        $offer = app(TrialNotices::class)->forViewer($organization, $user)['offer'];

        $this->assertSame('founder', $offer['kind']);
        $this->assertStringContainsString('volte ao Lapispro Pro por apenas 29,90 €', $offer['text']);
        $this->assertStringNotContainsString('continue a utilizar', $offer['text']);
    }

    #[Test]
    public function two_simultaneous_runs_claim_the_email_only_once(): void
    {
        Mail::fake();
        [, $organization, $trial] = $this->startTrial();
        $this->at($trial, '-7 days');
        $recorder = app(TrialReminderRecorder::class);

        $reminder = app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $recorder): TrialReminder {
            $state = $this->state($organization);
            // Duas passagens registam a mesma etapa: uma só linha.
            $first = $recorder->record($state, true);
            $second = $recorder->record($state, true);
            $this->assertTrue($first->is($second));

            // E reclamam o mesmo email: só uma ganha.
            $this->assertTrue($recorder->claimEmail($first));
            $this->assertFalse($recorder->claimEmail($second));

            return $first;
        });

        // A que perdeu (ou uma terceira) encontra «em envio» e não envia nada.
        $this->runCommand();
        Mail::assertNothingSent();
        $this->assertSame(TrialReminderEmailStatus::Sending, $reminder->fresh()->email_status);
        $this->assertSame(1, TrialReminder::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function an_unverified_email_gets_the_notice_in_the_app_but_no_email(): void
    {
        Mail::fake();
        [, , $trial] = $this->startTrial(User::factory()->unverified()->create());
        $this->at($trial, '-7 days');

        $this->runCommand();

        Mail::assertNothingSent();
        $this->assertSame(TrialReminderEmailStatus::Skipped, $this->reminders($trial)['seven_days']->email_status);
    }

    #[Test]
    public function the_email_carries_only_service_information_and_a_link_built_from_the_app_url(): void
    {
        config(['app.url' => 'https://app.exemplo.test']);

        foreach ([TrialReminderStage::SevenDays, TrialReminderStage::Ended] as $stage) {
            $html = (new TrialReminderMail($stage, '04/02/2027'))->render();

            $this->assertStringContainsString('04/02/2027', $html);
            $this->assertStringContainsString('href="https://app.exemplo.test/settings/plan"', $html);
            $this->assertStringContainsString('plano Base', $html);
            $this->assertStringContainsString('registos', $html);

            foreach (['€', 'Fundador', 'Aderir', 'Voltar ao Pro', 'apenas', 'desconto'] as $promotional) {
                $this->assertStringNotContainsString($promotional, $html, "o email da etapa {$stage->value} não leva «{$promotional}»");
            }
        }
    }

    // ------------------------------------------------- cancelar e recalcular

    #[Test]
    public function adhering_to_pro_before_the_end_cancels_every_notice(): void
    {
        Mail::fake();
        [$user, $organization, $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        app(ChangeOrganizationPlan::class)->to($organization, Plan::where('key', 'pro')->firstOrFail());

        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('trialNotice', null));

        $this->runCommand();
        $this->at($trial, '+1 hour');
        $this->runCommand();

        Mail::assertNothingSent();
        $this->assertCount(0, $this->reminders($trial));
        $this->assertSame(TrialReminderState::EXCLUDED_CONVERTED, $this->state($organization)->exclusion);
    }

    #[Test]
    public function changing_the_end_date_recalculates_the_stage(): void
    {
        [, $organization, $trial] = $this->startTrial();
        $this->at($trial, '-20 days');
        $this->assertNull($this->state($organization)->stage);

        // O fim antecipa-se para daqui a 3 dias (e a linha do Base com ele).
        $newEnd = Carbon::now()->addDays(3);
        $fallback = OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('starts_at', $trial->ends_at)
            ->firstOrFail();
        $trial->forceFill(['ends_at' => $newEnd])->save();
        $fallback->forceFill(['starts_at' => $newEnd])->save();

        $state = $this->state($organization);
        $this->assertSame(TrialReminderStage::ThreeDays, $state->stage);
        $this->assertSame(3, $state->daysLeft);
    }

    // ------------------------------------------- pedido em validação e Fundador

    #[Test]
    public function a_pending_adhesion_replaces_the_adhere_buttons_by_its_status(): void
    {
        [$user, , $trial] = $this->startTrial();
        // O pedido faz-se dentro da janela de transferência (14 dias por omissão).
        $this->at($trial, '-7 days');
        $this->signedIn($user)->post('/settings/plan/checkout', [
            'name' => 'Pessoa Fictícia',
            'tax_number' => '501234567',
            'address_line1' => 'Rua Fictícia, 1',
            'postal_code' => '1000-001',
            'city' => 'Lisboa',
            'country' => 'PT',
            'email' => 'faturacao@exemplo.test',
            'quoted_price_cents' => 2990,
        ])->assertRedirect();

        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('trialNotice.pending.message', 'O seu pedido de adesão está em validação.')
                // Sem a frase que convida a aderir.
                ->where('trialNotice.paragraphs', fn ($paragraphs) => count($paragraphs) === 1)
                ->where('trialNotice.offer', null)
                ->where('trialNotice.actions', fn ($actions) => collect($actions)->pluck('label')->all() === ['Conhecer as vantagens do Pro']));
    }

    #[Test]
    public function the_founder_reference_comes_from_the_commercial_configuration_while_the_campaign_is_open(): void
    {
        config(['billing.founder.price_cents' => 1999, 'billing.period_months' => 12]);
        [$user, $organization, $trial] = $this->startTrial();
        app(CurrentOrganization::class)->set($organization);
        $this->at($trial, '-7 days');

        $offer = app(TrialNotices::class)->forViewer($organization, $user)['offer'];

        $this->assertSame('founder', $offer['kind']);
        $this->assertSame('Ainda pode tornar-se Membro Fundador', $offer['title']);
        $this->assertSame('Aproveite as condições especiais de lançamento e continue a utilizar o Lapispro Pro por apenas 19,99 € nos primeiros 12 meses, preço final, sem renovação automática.', $offer['text']);
    }

    #[Test]
    public function when_the_campaign_ends_the_regular_offer_replaces_it(): void
    {
        [$user, $organization, $trial] = $this->startTrial();
        app(CurrentOrganization::class)->set($organization);
        $this->at($trial, '-7 days');

        config(['billing.founder.deadline' => '2027-01-01']);
        $offer = app(TrialNotices::class)->forViewer($organization, $user)['offer'];
        $this->assertSame('regular', $offer['kind']);
        $this->assertStringContainsString('49,90 €', $offer['text']);
        $this->assertStringNotContainsString('Fundador', $offer['text']);

        config(['billing.founder.deadline' => '2027-03-31', 'billing.founder.seats' => 0]);
        $this->assertSame('regular', app(TrialNotices::class)->forViewer($organization, $user)['offer']['kind']);
    }

    #[Test]
    public function without_the_existing_checkout_there_is_no_commercial_reference_and_the_button_leads_to_the_plan(): void
    {
        config(['billing.bank_transfer.iban' => null]);
        [$user, $organization, $trial] = $this->startTrial();
        app(CurrentOrganization::class)->set($organization);
        $this->at($trial, '-1 day');

        $notice = app(TrialNotices::class)->forViewer($organization, $user);

        $this->assertNull($notice['offer']);
        $this->assertSame([['label' => 'Ver o plano', 'href' => '/settings/plan', 'primary' => true, 'id' => 'adhere']], $notice['actions']);
    }

    // --------------------------------------------------------------- exclusões

    #[Test]
    public function test_demo_internal_closing_suspended_and_paid_accounts_are_excluded(): void
    {
        Mail::fake();

        [, $test, $testTrial] = $this->startTrial(User::factory()->create());
        $test->forceFill(['is_test_account' => true])->save();

        [, $demo] = $this->startTrial(User::factory()->create());
        $demo->forceFill(['usage_classification' => 'test'])->save();

        [, $internal] = $this->startTrial(User::factory()->create());
        $internal->forceFill(['usage_classification' => 'internal'])->save();

        [$closingUser, $closing] = $this->startTrial(User::factory()->create());
        $closingUser->forceFill(['closure_requested_at' => Carbon::now()])->save();

        [, $closingOrganization] = $this->startTrial(User::factory()->create());
        $closingOrganization->forceFill(['closure_requested_at' => Carbon::now()])->save();

        [$deactivatedUser, $deactivated] = $this->startTrial(User::factory()->create());
        $deactivatedUser->forceFill(['deactivated_at' => Carbon::now()])->save();

        [, $suspended] = $this->startTrial(User::factory()->create());
        [, $paid] = $this->startTrial(User::factory()->create());

        // Já dentro da janela dos 7 dias.
        $this->at($testTrial, '-6 days');
        app(ChangeOrganizationPlan::class)->suspend($suspended);
        // Um pagamento recebido sem a mudança de plano (ainda) feita: já tem o Pro pago.
        SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $paid->getKey(),
            'amount_cents' => 4990,
            'currency' => 'EUR',
            'status' => PaymentStatus::Paid,
            'method' => PaymentMethod::BankTransfer,
            'paid_at' => Carbon::now(),
            'period_starts_at' => Carbon::now(),
            'period_ends_at' => Carbon::now()->addYear(),
        ]);

        $this->assertSame(TrialReminderState::EXCLUDED_TEST_ACCOUNT, $this->state($test)->exclusion);
        $this->assertSame(TrialReminderState::EXCLUDED_TEST_ACCOUNT, $this->state($demo)->exclusion);
        $this->assertSame(TrialReminderState::EXCLUDED_TEST_ACCOUNT, $this->state($internal)->exclusion);
        $this->assertSame(TrialReminderState::EXCLUDED_CLOSING, $this->state($closing)->exclusion);
        $this->assertSame(TrialReminderState::EXCLUDED_CLOSING, $this->state($closingOrganization)->exclusion);
        $this->assertSame(TrialReminderState::EXCLUDED_CLOSING, $this->state($deactivated)->exclusion);
        $this->assertSame(TrialReminderState::EXCLUDED_SUSPENDED, $this->state($suspended)->exclusion);
        $this->assertSame(TrialReminderState::EXCLUDED_PAID, $this->state($paid)->exclusion);

        $this->runCommand();

        Mail::assertNothingSent();
        $this->assertSame(0, TrialReminder::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function closing_the_strip_keeps_the_dashboard_card(): void
    {
        [$user, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        $this->signedIn($user)->post('/settings/plan/trial-notice/seven_days/dismissal', ['channel' => 'strip'])->assertRedirect();

        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('trialNotice.stripDismissed', true)
                ->where('trialNotice.dismissed', false));
    }

    #[Test]
    public function a_new_end_date_brings_the_notice_and_its_email_back(): void
    {
        Mail::fake();
        [$user, $organization, $trial] = $this->startTrial();
        $this->at($trial, '-7 days');
        $this->runCommand();
        $this->signedIn($user)->post('/settings/plan/trial-notice/seven_days/dismissal');
        Mail::assertSent(TrialReminderMail::class, 1);

        // O fim é antecipado um dia: continua a etapa dos 7 dias, com outra data.
        $newEnd = $trial->ends_at->copy()->subDays(1);
        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('starts_at', $trial->ends_at)
            ->firstOrFail()
            ->forceFill(['starts_at' => $newEnd])->save();
        $trial->forceFill(['ends_at' => $newEnd])->save();
        // Uma escrita à mão, fora de ChangeOrganizationPlan: esquece o que o pedido anterior leu.
        app(Entitlements::class)->flush();

        $this->signedIn($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('trialNotice.dismissed', false)
                ->where('trialNotice.endsAt', '03/02/2027'));

        $this->runCommand();
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 2);
        Mail::assertSent(TrialReminderMail::class, fn (TrialReminderMail $mail): bool => $mail->endDate === '03/02/2027');
        $this->assertSame('2027-02-03', $this->reminders($trial)['seven_days']->trial_ends_at->toDateString());
    }

    #[Test]
    public function an_email_skipped_for_an_unconfirmed_address_goes_once_the_address_is_confirmed(): void
    {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        [, , $trial] = $this->startTrial($user);
        $this->at($trial, '-7 days');

        $this->runCommand();
        Mail::assertNothingSent();

        $user->forceFill(['email_verified_at' => Carbon::now()])->save();
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 1);
    }

    #[Test]
    public function the_dry_run_counts_accounts_per_stage_without_writing_or_sending(): void
    {
        Mail::fake();
        [, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        $this->artisan('trial:send-reminders', ['--dry-run' => true])
            ->expectsOutput('7 dias antes: 1')
            ->expectsOutput('3 dias antes: 0')
            ->expectsOutput('Emails a enviar na próxima passagem: 1')
            ->expectsOutput('Ensaio: nada foi registado nem enviado.')
            ->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertCount(0, $this->reminders($trial));
    }

    #[Test]
    public function the_dry_run_counts_what_would_be_sent_even_with_the_switches_off_and_says_so(): void
    {
        Mail::fake();
        [, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');

        config(['trial.reminders.emails_enabled' => false]);
        $this->artisan('trial:send-reminders', ['--dry-run' => true])
            ->expectsOutput('7 dias antes: 1')
            ->expectsOutput('Emails a enviar na próxima passagem: 1')
            ->expectsOutputToContain('Os emails estão desligados')
            ->assertSuccessful();

        config(['trial.reminders.enabled' => false, 'trial.reminders.emails_enabled' => true]);
        $this->artisan('trial:send-reminders', ['--dry-run' => true])
            ->expectsOutput('7 dias antes: 1')
            ->expectsOutput('Emails a enviar na próxima passagem: 1')
            ->expectsOutputToContain('Os avisos estão desligados')
            ->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertCount(0, $this->reminders($trial));
    }

    #[Test]
    public function a_new_hour_on_the_same_end_day_does_not_restart_the_stage_and_a_new_day_keeps_the_proof_of_sending(): void
    {
        Mail::fake();
        [$user, $organization, $trial] = $this->startTrial();
        $this->at($trial, '-7 days');
        $this->runCommand();
        $this->signedIn($user)->post('/settings/plan/trial-notice/seven_days/dismissal');
        $sentAt = $this->reminders($trial)['seven_days']->email_sent_at;
        $this->assertNotNull($sentAt);

        $fallback = OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('starts_at', $trial->ends_at)
            ->firstOrFail();

        // Mesmo dia, outra hora: nada recomeça (nem a dispensa nem o email).
        $sameDay = $trial->ends_at->copy()->addHours(3);
        $fallback->forceFill(['starts_at' => $sameDay])->save();
        $trial->forceFill(['ends_at' => $sameDay])->save();
        app(Entitlements::class)->flush();
        $this->runCommand();

        Mail::assertSent(TrialReminderMail::class, 1);
        $this->signedIn($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('trialNotice.dismissed', true));

        // Outro dia: recomeça, mas a prova do envio anterior fica até ao envio novo.
        $otherDay = $trial->ends_at->copy()->subDay();
        $fallback->forceFill(['starts_at' => $otherDay])->save();
        $trial->forceFill(['ends_at' => $otherDay])->save();
        app(Entitlements::class)->flush();
        config(['trial.reminders.emails_enabled' => false]);
        app(CurrentOrganization::class)->runFor($organization, fn () => app(TrialReminderRecorder::class)->record($this->state($organization), false));

        $reminder = $this->reminders($trial)['seven_days'];
        $this->assertNull($reminder->dismissed_at);
        $this->assertNotNull($reminder->email_sent_at);
        $this->assertSame($sentAt->toDateTimeString(), $reminder->email_sent_at->toDateTimeString());
    }

    #[Test]
    public function a_failed_send_logs_ids_and_the_exception_class_never_the_address(): void
    {
        [$user, , $trial] = $this->startTrial();
        $this->at($trial, '-7 days');
        Log::spy();
        Mail::shouldReceive('to')->once()->andThrow(new TransportException('Recusado para '.$user->email));

        $this->artisan('trial:send-reminders')->assertFailed();

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($user): bool {
            return $message === 'trial_reminders.email_failed'
                && $context['exception'] === TransportException::class
                && ! str_contains((string) json_encode($context), $user->email);
        });
        $this->assertSame('TransportException', $this->reminders($trial)['seven_days']->email_failure);
    }

    #[Test]
    public function the_command_is_scheduled_hourly_in_the_morning_to_evening_window(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'trial:send-reminders'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('25 * * * *', $event->expression);
        $this->assertSame('Europe/Lisbon', $event->timezone);

        // Só entre as 08:00 e as 21:00 de Lisboa: nunca de madrugada. O Laravel fixa o
        // «agora» do filtro quando o agendamento é lido, por isso lê-se de novo a cada hora.
        foreach (['07:25' => false, '08:25' => true, '20:25' => true, '21:25' => false, '03:25' => false] as $time => $runs) {
            $this->travelTo(Carbon::parse("2027-01-10 {$time}", 'Europe/Lisbon'));
            $this->assertSame($runs, $this->freshTrialEvent()->filtersPass($this->app), "às {$time}");
        }
    }

    protected function freshTrialEvent(): Event
    {
        $this->app->instance(Schedule::class, new Schedule('Europe/Lisbon'));
        \Illuminate\Support\Facades\Schedule::clearResolvedInstances();
        require base_path('routes/console.php');

        return collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'trial:send-reminders'));
    }
}

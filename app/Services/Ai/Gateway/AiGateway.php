<?php

namespace App\Services\Ai\Gateway;

use App\Actions\Ai\SwitchOrganizationAi;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\AiExternalCommunication;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Budget\AiBudgetExceeded;
use App\Services\Ai\Budget\AiBudgetLedger;
use App\Services\Ai\Budget\AiExemptAccounts;
use App\Services\Ai\Budget\AiFundingSource;
use App\Services\Ai\Personal\AiFundingDecision;
use App\Services\Ai\Personal\AiFundingResolver;
use App\Services\Ai\Personal\PersonalConnections;
use App\Services\Ai\Personal\PersonalProviderFactory;
use App\Services\Ai\Personal\UnapprovedDestination;
use App\Support\Entitlements\Entitlements;
use App\Support\InternalDemo\InternalDemoSession;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use Throwable;

/**
 * THE ONLY DOOR OUT OF THE BUILDING.
 *
 * Every AI capability built from here on calls `ask()` and nothing else. It does
 * not resolve a provider, it does not read a credential, it does not decide
 * whether a plan allows it, it does not count anything and it does not write an
 * audit row — because if each feature did those things for itself, then «does
 * Lapispro send student data to Google» would be a question with as many answers
 * as there are features, and the honest answer would be «read all of them and
 * hope» (§5, §7 of the AI Core brief).
 *
 * WHAT ONE CALL PASSES THROUGH, IN THIS ORDER AND NOT ANOTHER:
 *
 *   1. entitlement   does this organization's plan include the capability
 *   2. engine        is there one configured at all
 *   3. rate limit    per user and per organization, per minute
 *   4. quota         the user's monthly tokens, per user per day, per
 *                    organization per month, and — for an organization that
 *                    holds `ai_institutional_pool` — the shared pool and the
 *                    member's share of it
 *   5. privacy       the payload is re-checked, not trusted
 *   6. budget        the most the call could cost is reserved from the global
 *                    monthly budget, or nothing is sent
 *   7. the call      instruction and content as separate roles, and the
 *                    reservation is settled with what was charged
 *   8. the meter     one row, whatever happened, with no content in it
 *
 * The order is load-bearing at both ends. Entitlement first because it is the
 * cheapest and the most likely «no», and because a school without the capability
 * should never consume a rate-limit bucket. Rate limit before quota because a
 * bucket is a cache read and a quota is a few aggregate queries. And the
 * privacy check last, immediately before the wire, so that nothing between the
 * sanitiser and the socket can have added anything.
 *
 * EVERY REFUSAL IS RECORDED. A blocked call writes a row with `status =
 * blocked` and the reason, and only then throws. «We refused four hundred
 * requests last month» is the number that says a ceiling is set wrong, and it is
 * invisible if refusals are silent.
 *
 * IT DOES NOT VALIDATE THE ANSWER, ON PURPOSE. `AiAnswer::text` comes back
 * rehydrated and otherwise untouched. What a good answer looks like is a
 * question only the calling feature can answer — Relatórios has `RewriteGuard`
 * for its own version of it — and a gateway that guessed would be either useless
 * or wrong. The contract says this out loud so the AI Experiences branch builds
 * its own guard rather than assuming there is one.
 *
 * THE EXEMPT ACCOUNTS (`AiExemptAccounts`) pass steps 1 and 4 without being
 * asked, call the engine with the administration credential and no other, and
 * reserve in their own account of the ledger. Every other step is the same for
 * them.
 *
 * IT NEVER ACTS. No tools, no function calling, no writes, no reads on the
 * model's behalf. An answer is text returned to a caller, and the caller decides
 * what a human is shown (§6, §13).
 */
class AiGateway
{
    public function __construct(
        protected AiTextProviders $providers,
        protected Entitlements $entitlements,
        protected CurrentOrganization $currentOrganization,
        protected AiQuota $quota,
        protected AiUsageRecorder $usage,
        protected AiPayloadSanitizer $sanitizer,
        protected ?AiExternalCommunication $external = null,
        protected ?AiBudgetLedger $budget = null,
        protected ?AiExemptAccounts $exempt = null,
    ) {}

    /**
     * Whether this capability can be offered at all right now.
     *
     * Screens ask this before drawing a button, so nobody is shown a control
     * that can only fail (§41). It is NOT the access check — `ask()` re-asks
     * every question below on the server, because hiding a control is
     * presentation and this is the answer (CLAUDE.md §8.2).
     */
    public function isAvailable(AiCapability $capability): bool
    {
        return $this->unavailableReason($capability) === null;
    }

    /**
     * Why it cannot be offered, as a slug a screen turns into a sentence.
     *
     * `plan` and everything else are different problems for different people. A
     * school without the capability is being offered an upgrade; an installation
     * with no credential is waiting on whoever administers it, and clicking will
     * never help either of them. Telling one that it is the other wastes an
     * afternoon (§41).
     */
    public function unavailableReason(AiCapability $capability): ?string
    {
        $organization = $this->currentOrganization->isResolved()
            ? $this->currentOrganization->get()
            : null;

        $user = Auth::user();
        $user = $user instanceof User ? $user : null;

        if ($organization === null || ! $this->isEntitled($organization, $capability, $user)) {
            // Desligada a pedido da organização não é «o plano não inclui»: o
            // professor tem de saber que comprar não resolve nada.
            return $organization !== null && $this->switchedOffByOrganization($organization, $capability)
                ? AiUnavailable::ORGANIZATION_OFF
                : 'plan';
        }

        // Quem escolheu pagar com a sua conta é avaliado por ela, e só por ela.
        if ($capability->isMetered() && $user !== null && $this->funding()->isPersonal(null, $user)) {
            try {
                $this->funding()->resolve($organization, $user);
                $engine = $this->externalSwitch()->allowed() ? null : 'provider';
            } catch (AiUnavailable $exception) {
                $engine = $exception->reason();
            }
        } else {
            // Cada conta é avaliada com a sua própria credencial.
            $engine = $capability->isMetered() && $this->exemptAccounts()->includes($user)
                ? $this->providers->administrationUnavailableReason()
                : $this->providers->unavailableReason();
        }

        // As capacidades que nunca chegam a um motor (governação, plafond) não têm interruptor.
        return $engine
            ?? (! $capability->isMetered() || app(AiFeatureSwitches::class)->anyOn($capability) ? null : 'off');
    }

    /** Se esta funcionalidade em concreto pode ser oferecida, para esta turma. */
    public function isAvailableFor(AiUseCase $useCase, ?SchoolClass $class = null): bool
    {
        return $this->unavailableReasonFor($useCase, $class) === null;
    }

    /**
     * `unavailableReason()` mais o que é próprio de UMA funcionalidade: a
     * exclusão no código (`excluded`), o seu interruptor e um limite a zero
     * (`off` — um botão que só pode responder «limite de 0 pedidos» não se
     * desenha).
     */
    public function unavailableReasonFor(AiUseCase $useCase, ?SchoolClass $class = null): ?string
    {
        $capability = $useCase->capability();

        if ($capability === null) {
            throw new LogicException('Platform use cases are not offered on a screen.');
        }

        // Antes do plano: a quem não tem o plano não se propõe comprar o que está fechado a todos.
        if (app(AiExclusions::class)->reasonFor($useCase, $class) !== null) {
            return 'excluded';
        }

        $reason = $this->unavailableReason($capability);

        if ($reason !== null) {
            return $reason;
        }

        if (! app(AiFeatureSwitches::class)->isOn($useCase)) {
            return 'off';
        }

        // Uma conta excecionada não tem limites: um zero do plano não lhe esconde o botão.
        $user = Auth::user();

        if ($this->exemptAccounts()->includes($user instanceof User ? $user : null)) {
            return null;
        }

        // Os limites da plataforma não medem o dinheiro do professor.
        if ($user instanceof User && $this->funding()->isPersonal(null, $user)) {
            return null;
        }

        $organization = $this->currentOrganization->get();

        foreach (AiQuota::CAPABILITY_WINDOWS as $window) {
            if ($this->quota->limit($organization, $capability, $window) === 0) {
                return 'off';
            }
        }

        return null;
    }

    /**
     * Whether this organization holds the capability, under any of the keys
     * that grant it.
     *
     * ONE PLACE, USED BY BOTH THE PREVIEW AND THE ENFORCEMENT, so «why does the
     * button show when the request is refused» cannot happen: `isAvailable()`
     * and `ask()` ask this exact method the exact same question.
     *
     * ANY OF THE KEYS, because a capability can have a historical name that
     * some organizations still hold through an override —
     * `AiCapability::legacyModuleKeys()` explains which and why. It only ever
     * widens: an organization holding the current key is granted regardless of
     * what the legacy key says.
     */
    /**
     * A capacidade está fechada, em TODAS as chaves que a dão, pelo botão
     * «Desligar a IA nesta organização» (`App\Actions\Ai\SwitchOrganizationAi`) —
     * e não pela falta de plano nem por outra exceção administrativa, que
     * continuam a ser «plano». Só corre quando o pedido já foi recusado.
     */
    protected function switchedOffByOrganization(Organization $organization, AiCapability $capability): bool
    {
        return app(SwitchOrganizationAi::class)->closesCapability($organization, $capability);
    }

    protected function isEntitled(Organization $organization, AiCapability $capability, ?User $user): bool
    {
        foreach ($capability->moduleKeys() as $moduleKey) {
            if ($this->entitlements->allowsFor($organization, $moduleKey)) {
                return true;
            }
        }

        // An exempt account needs no plan — for engine capabilities only. A
        // module switched off for the organization is not a matter of plan (it
        // may be the school's own restriction) and stays off.
        if (! $capability->isMetered() || ! $this->exemptAccounts()->includes($user)) {
            return false;
        }

        foreach ($capability->moduleKeys() as $moduleKey) {
            if ($this->entitlements->isSwitchedOffFor($organization, $moduleKey)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ask an engine something.
     *
     * @throws AiUnavailable when the plan does not include it, or nothing is configured
     * @throws AiQuotaExceeded when a ceiling has been reached
     * @throws AiBudgetExceeded when the global budget cannot cover the call
     * @throws AiRequestFailed when the engine refuses, errors, times out or answers with nothing usable
     */
    public function ask(AiAsk $ask, User $user): AiAnswer
    {
        $capability = $ask->capability();

        // The operator's own traffic — the backoffice connection test. It has no
        // tenant, no entitlement and no quota; its authorization is the
        // `platform-admin` middleware on the route that reaches it, because the
        // person running the SaaS is not a customer of the SaaS.
        if ($capability === null) {
            return $this->send($ask, null, $user);
        }

        $organization = $this->currentOrganization->isResolved()
            ? $this->currentOrganization->get()
            : null;

        $this->refuseSupportSession($ask, $organization, $user);

        // Numa sessão de demonstração (conta interna, dados fictícios), cada pedido fica no rasto,
        // sem conteúdo. Não muda nada do que se segue: o caminho é o de um professor.
        app(InternalDemoSession::class)->recordAiRequest($ask, $organization, $user);

        if ($organization === null || ! $this->isEntitled($organization, $capability, $user)) {
            $this->usage->blocked($ask, $organization, $user, 'not_entitled');

            throw $organization !== null && $this->switchedOffByOrganization($organization, $capability)
                ? AiUnavailable::organizationOff($capability->value)
                : AiUnavailable::notEntitled($capability->value);
        }

        // QUEM PAGA, por escolha da pessoa (ADR-0024). Pela via pessoal o motor da
        // plataforma não conta, nem a sua falta; e não há troca em caso de falha.
        // Uma ligação fixada no pedido é, por si, a escolha de pagar com ela; um
        // pedido que diz «plataforma» nunca vai pela via pessoal, traga o que trouxer.
        $isPersonal = $ask->funding !== AiFundingSource::Platform
            && ($ask->personalConnectionId !== null || $this->funding()->isPersonal($ask->funding, $user));

        $administration = ! $isPersonal && $this->exemptAccounts()->includes($user);
        $engine = match (true) {
            $isPersonal => null,
            $administration => $this->providers->administrationUnavailableReason(),
            default => $this->providers->unavailableReason(),
        };

        if ($engine !== null) {
            // Fora da lista em vigor é dito como tal, e não como falta de motor ou de credencial.
            $this->usage->blocked($ask, $organization, $user, $engine === 'provider_not_listed' ? 'provider_not_listed' : 'provider_unavailable');

            throw match (true) {
                $engine === 'provider_not_listed' => AiUnavailable::notListed(),
                $administration && $engine === 'credential_missing' => AiUnavailable::administrationCredential(),
                default => AiUnavailable::notConfigured(),
            };
        }

        // Excluído no código, nenhum interruptor o levanta.
        if (app(AiExclusions::class)->reasonFor($ask->useCase, $ask->class) !== null) {
            $this->usage->blocked($ask, $organization, $user, 'excluded', personalFunding: $isPersonal);

            throw AiUnavailable::excluded();
        }

        if (! app(AiFeatureSwitches::class)->isOn($ask->useCase)) {
            $this->usage->blocked($ask, $organization, $user, 'feature_off', personalFunding: $isPersonal);

            throw AiUnavailable::featureOff();
        }

        $personal = null;

        if ($isPersonal) {
            try {
                $personal = $this->funding()->resolve($organization, $user, $ask);
            } catch (AiUnavailable $exception) {
                $this->usage->blocked($ask, $organization, $user, $exception->reason(), 'openrouter', 'none', personalFunding: true);

                throw $exception;
            }
        }

        // O ritmo por minuto protege o servidor, seja quem for o pagador.
        $this->assertWithinRateLimit($ask, $capability, $organization, $user, $isPersonal);

        if ($personal !== null) {
            return $this->sendPersonal($ask, $organization, $user, $personal);
        }

        try {
            $this->quota->assertWithin($capability, $organization, $user);
        } catch (AiQuotaExceeded $exception) {
            $this->usage->blocked($ask, $organization, $user, $exception->scope());

            throw $exception;
        }

        return $this->send($ask, $organization, $user);
    }

    /**
     * The operator's test of a model that is NOT the configured one, before it
     * replaces it — the same request path as everything else, with `$overrides`
     * in force for this one call.
     *
     * ONLY FOR THE PLATFORM'S OWN USE CASES, and with no user: the row it leaves
     * belongs to no organization and no person, so it counts against nobody's
     * quota.
     *
     * @param  array<string, mixed>  $overrides  config keys
     *
     * @throws AiUnavailable|AiRequestFailed
     */
    public function askCandidate(AiAsk $ask, array $overrides): AiAnswer
    {
        if ($ask->capability() !== null) {
            throw new LogicException('Only a platform use case may try another model.');
        }

        return $this->providers->trying($overrides, fn (): AiAnswer => $this->send($ask, null, null));
    }

    /**
     * Two ceilings per minute, and a request has to pass both (§28 of the
     * Relatórios brief, applied per capability here).
     *
     * PER USER, so one person holding down a button cannot spend the school's
     * budget. PER ORGANIZATION, so thirty people each within their own limit
     * still cannot. The buckets are hit only once both are known to have room,
     * so a request refused by the organization ceiling does not also consume the
     * user's.
     *
     * @throws AiQuotaExceeded
     */
    protected function assertWithinRateLimit(
        AiAsk $ask,
        AiCapability $capability,
        Organization $organization,
        User $user,
        bool $personalFunding = false,
    ): void {
        $perMinute = max(1, (int) config('lapis.ai.per_minute'));
        $organizationPerMinute = max(1, (int) config('lapis.ai.organization_per_minute'));

        $userKey = $capability->rateLimiterKey().':user:'.$user->getKey();
        $organizationKey = $capability->rateLimiterKey().':organization:'.$organization->getKey();

        foreach ([[$userKey, $perMinute, 'user_daily'], [$organizationKey, $organizationPerMinute, 'organization_monthly']] as [$key, $maximum, $scope]) {
            if (RateLimiter::tooManyAttempts($key, $maximum)) {
                $this->usage->blocked($ask, $organization, $user, 'rate_limited', personalFunding: $personalFunding);

                // Reported as a quota because that is what it is to the person
                // reading it — «demasiados pedidos, tente daqui a pouco». The
                // scope tells the meter which bucket it was.
                throw $scope === 'user_daily'
                    ? AiQuotaExceeded::forUser($capability, $maximum)
                    : AiQuotaExceeded::forOrganization($capability, $maximum);
            }
        }

        RateLimiter::hit($userKey);
        RateLimiter::hit($organizationKey);
    }

    /**
     * The operator's proof that the administration credential works. Only an
     * exempt account may use that credential, this test included.
     *
     * @throws AiUnavailable|AiRequestFailed
     */
    public function testAdministrationCredential(AiAsk $ask, User $user): AiAnswer
    {
        if ($ask->capability() !== null) {
            throw new LogicException('Only a platform use case tests a credential.');
        }

        if (! $this->exemptAccounts()->includes($user)) {
            throw AiUnavailable::administrationCredential();
        }

        return $this->send($ask, null, $user, administration: true);
    }

    /**
     * The wire.
     *
     * The privacy check runs HERE, on a payload the gateway was handed rather
     * than one it built, and immediately before the request is made. A caller
     * that constructed a `SanitisedPayload` by hand — the only way to get an
     * unsanitised string this far — is refused at the last possible moment
     * rather than trusted because it had the right type.
     */
    protected function send(AiAsk $ask, ?Organization $organization, ?User $user, ?bool $administration = null): AiAnswer
    {
        $this->sanitizer->assertClean($ask->content);
        $this->refuseSupportSession($ask, $organization, $user);

        // THE GLOBAL SWITCH, ONCE MORE, AT THE WIRE. Every route above already
        // finds no engine while it is off (the boot override nulls the driver),
        // but `askCandidate()` puts a driver of its own in force, and a caller
        // added tomorrow may do the same. The stored switch is read here, from
        // the row, so no override can talk past it.
        $suspension = ($this->external ??= app(AiExternalCommunication::class))->suspension();

        if ($suspension !== null) {
            // A customer's refusal is recorded like every other one (see the class
            // note), with the reason the switch gives (`switched_off`, `no_engine`):
            // nothing was sent. The operator's own traffic (no capability) writes no
            // event here either, as it writes none anywhere else.
            if ($ask->capability() !== null) {
                $this->usage->blocked($ask, $organization, $user, $suspension);
            }

            throw AiUnavailable::notConfigured();
        }

        // WHICH CREDENTIAL, decided here and only here. The platform's own
        // diagnostics test the production engine whoever presses the button.
        $administration ??= $ask->capability() !== null && $this->exemptAccounts()->includes($user);

        if ($administration && ($reason = $this->providers->administrationUnavailableReason()) !== null) {
            $notListed = $reason === 'provider_not_listed';

            if ($ask->capability() !== null) {
                $this->usage->blocked($ask, $organization, $user, $notListed ? 'provider_not_listed' : 'provider_unavailable');
            }

            // Fora da lista em vigor não é uma falha da credencial de administração.
            throw $notListed ? AiUnavailable::notListed() : AiUnavailable::administrationCredential();
        }

        // O mesmo para a credencial de produção, também numa experiência de outro motor
        // (`askCandidate`): o motivo é dito, e o diagnóstico da plataforma não deixa linha.
        if (! $administration && $this->providers->unavailableReason() === 'provider_not_listed') {
            if ($ask->capability() !== null) {
                $this->usage->blocked($ask, $organization, $user, 'provider_not_listed');
            }

            throw AiUnavailable::notListed();
        }

        $provider = $administration ? $this->providers->makeForAdministration() : $this->providers->make();
        // WHO IT COUNTS AGAINST is a separate question: an exempt account's
        // diagnostics use the production credential and are still not the
        // regular users' money.
        $funding = $administration || $this->exemptAccounts()->includes($user)
            ? AiFundingSource::Exempt
            : AiFundingSource::Platform;
        $startedAt = hrtime(true);

        try {
            $request = new AiTextRequest(
                instruction: $ask->instruction,
                content: $ask->content->text,
                temperature: $ask->temperature,
                maxOutputTokens: $this->outputBudgetFor($ask),
            );
        } catch (AiRequestFailed $exception) {
            // Refused here, by this application: nothing to reserve or settle.
            $this->usage->failed(
                $ask,
                $organization,
                $user,
                provider: $provider->name(),
                model: $provider->model(),
                errorCategory: $exception->category(),
                durationMilliseconds: $this->elapsed($startedAt),
            );

            throw $exception;
        }

        // THE GLOBAL MONTHLY BUDGET, at the wire so that no path can skip it,
        // the operator's own tests included. No reservation, no request — and
        // no other provider is tried.
        $ledger = $this->budget ??= app(AiBudgetLedger::class);

        try {
            $reservation = $ledger->reserve($provider, $request, $ask, $organization, $user, $funding);
        } catch (AiBudgetExceeded $exception) {
            $this->usage->blocked($ask, $organization, $user, $exception->scope(), $provider->name(), $provider->model());

            throw $exception;
        }

        $startedAt = hrtime(true);

        try {
            $response = $provider->complete($request);
        } catch (AiRequestFailed $exception) {
            $this->settle(fn () => match (true) {
                $exception->wasNotBilled() => $ledger->release($reservation),
                default => $ledger->settle(
                    $reservation,
                    $exception->answeringModel(),
                    $exception->inputTokens(),
                    $exception->outputTokens(),
                ),
            });

            $this->usage->failed(
                $ask,
                $organization,
                $user,
                provider: $provider->name(),
                model: $exception->answeringModel() ?? $provider->model(),
                errorCategory: $exception->category(),
                durationMilliseconds: $this->elapsed($startedAt),
                // Present when the engine answered and was billed.
                inputTokens: $exception->inputTokens(),
                outputTokens: $exception->outputTokens(),
            );

            // A rejected administration credential is said as such, and no
            // other one is tried.
            throw $administration && $exception->category() === 'unauthorized'
                ? AiUnavailable::administrationCredential()
                : $exception;
        } catch (Throwable $exception) {
            // Something broke after the request may have left: the maximum.
            $this->settle(fn () => $ledger->settleMaximum($reservation));

            throw $exception;
        }

        $this->settle(fn () => $ledger->settle($reservation, $response->model, $response->inputTokens, $response->outputTokens));

        $answer = AiAnswer::from($response, $ask->content, $this->elapsed($startedAt));

        $this->usage->succeeded($ask, $answer, $organization, $user, $this->elapsed($startedAt));

        return $answer;
    }

    /**
     * A via pessoal (ADR-0024): mesmas verificações de privacidade e o mesmo
     * interruptor de emergência; NÃO toca no orçamento da plataforma, não usa
     * nenhuma credencial dela e não tem caminho de recurso: uma falha termina o
     * pedido.
     *
     * @throws AiUnavailable|AiRequestFailed
     */
    protected function sendPersonal(AiAsk $ask, Organization $organization, User $user, AiFundingDecision $decision): AiAnswer
    {
        if ($decision->connection->personal_monthly_cap_micros === null) {
            return $this->callPersonal($ask, $organization, $user, $decision);
        }

        // COM TETO, um pedido de cada vez: o custo só se conhece depois da
        // resposta, e dois em simultâneo passariam ambos pelo mesmo saldo.
        $lock = Cache::lock('ai:personal:cap:'.$user->getKey(), (int) config('lapis.ai.timeout') + 30);
        $refusal = ! $lock->get() ? 'personal_busy' : null;

        try {
            $refusal ??= $this->funding()->capReached($decision->connection, $user) ? 'personal_cap_reached' : null;

            if ($refusal !== null) {
                $this->usage->blocked($ask, $organization, $user, $refusal, 'openrouter', $decision->model['id'], personalFunding: true);

                throw AiUnavailable::personal($refusal);
            }

            return $this->callPersonal($ask, $organization, $user, $decision);
        } finally {
            if ($refusal !== 'personal_busy') {
                $lock->release();
            }
        }
    }

    protected function callPersonal(AiAsk $ask, Organization $organization, User $user, AiFundingDecision $decision): AiAnswer
    {
        $this->sanitizer->assertClean($ask->content);

        $suspension = $this->externalSwitch()->suspension();

        if ($suspension !== null) {
            $this->usage->blocked($ask, $organization, $user, $suspension, 'openrouter', $decision->model['id'], personalFunding: true);

            throw AiUnavailable::notConfigured();
        }

        $provider = app(PersonalProviderFactory::class)->make($decision);
        $startedAt = hrtime(true);

        try {
            $response = $provider->complete(new AiTextRequest(
                instruction: $ask->instruction,
                content: $ask->content->text,
                temperature: $ask->temperature,
                maxOutputTokens: $this->outputBudgetFor($ask),
            ));
        } catch (AiRequestFailed $exception) {
            if ($exception instanceof UnapprovedDestination) {
                app(PersonalConnections::class)->suspend($decision->connection, $user);
                Log::error('AI incident: personal connection answered by an unapproved destination.', [
                    'connection_id' => $decision->connection->getKey(),
                    'model' => $decision->model['id'],
                ]);
            } elseif ($exception->category() === 'unauthorized') {
                app(PersonalConnections::class)->markInvalid($decision->connection, $user);
            }

            $this->usage->failed(
                $ask,
                $organization,
                $user,
                provider: $provider->name(),
                model: $provider->model(),
                errorCategory: $exception->category(),
                durationMilliseconds: $this->elapsed($startedAt),
                inputTokens: $exception->inputTokens(),
                outputTokens: $exception->outputTokens(),
                personal: $decision,
                reportedCostMicros: $exception->reportedCostMicros(),
            );

            throw $exception;
        }

        $answer = AiAnswer::from($response, $ask->content, $this->elapsed($startedAt));

        $this->usage->succeeded($ask, $answer, $organization, $user, $this->elapsed($startedAt), $decision);

        return $answer;
    }

    protected function funding(): AiFundingResolver
    {
        return app(AiFundingResolver::class);
    }

    protected function externalSwitch(): AiExternalCommunication
    {
        return $this->external ??= app(AiExternalCommunication::class);
    }

    /**
     * Numa sessão de suporte técnico não se faz nenhum pedido, em nenhuma conta
     * e em nenhum caso de uso: nem como conta isenta, nem pelo orçamento comum,
     * nem pela ligação pessoal.
     *
     * @throws AiUnavailable
     */
    protected function refuseSupportSession(AiAsk $ask, ?Organization $organization, ?User $user): void
    {
        if (! session()->has('impersonator_id')) {
            return;
        }

        if ($ask->capability() !== null) {
            $this->usage->blocked($ask, $organization, $user, AiUnavailable::SUPPORT_SESSION);
        }

        throw AiUnavailable::supportSession();
    }

    protected function exemptAccounts(): AiExemptAccounts
    {
        return $this->exempt ??= app(AiExemptAccounts::class);
    }

    /**
     * A settlement that fails leaves the reservation committed, to be
     * reconciled; it never takes the answer away from whoever asked.
     */
    protected function settle(Closure $settlement): void
    {
        try {
            $settlement();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The output ceiling for one ask, in tokens — resolved here and nowhere
     * else.
     *
     * THREE NUMBERS, AND THE ORDER MATTERS. The installation's configured
     * default (`max_output_tokens`) is the floor under everything. A use case
     * may declare that its answer does not fit in that default —
     * `AiUseCase::minimumOutputTokens()`, an application-authored constant on a
     * closed enum — and the larger of the two is taken. The installation's hard
     * ceiling (`max_output_tokens_ceiling`) is then applied over the result, so
     * the raise is bounded by a number an operator controls.
     *
     * WHY THE CLAMP IS NOT DECORATION. Without it, «a use case may ask for
     * more» would be a licence for the next use case to ask for a great deal
     * more, and the output ceiling is the one setting in this file that is
     * directly a bill. With it, the worst a new enum case can do is reach a
     * limit the installation already agreed to.
     *
     * A CEILING BELOW THE DEFAULT WINS, and that is deliberate rather than a
     * missing guard: an operator who lowers the hard ceiling is lowering the
     * most a call may cost, and a default that quietly overrode it would make
     * the hard ceiling the soft one.
     *
     * A CEILING BELOW A DECLARED MINIMUM REFUSES, and that is the one case the
     * clamp above must not be allowed to swallow. A use case's minimum is not a
     * preference — it is this application saying «below this number the answer
     * cannot be produced at all», and the síntese de acompanhamento's parser
     * proves it by rejecting anything shorter. Clamping 3072 down to a 2048
     * ceiling therefore does not produce a cheaper answer; it produces
     * `truncated_answer`, every single time, while the operator reads a
     * truncation error on one screen and a setting they chose on another with
     * nothing linking them. So the contradiction is named where it is created:
     * the call fails before it is made, deterministically, and the message
     * points at the ceiling.
     *
     * @throws AiRequestFailed when the hard ceiling is below a declared minimum
     */
    protected function outputBudgetFor(AiAsk $ask): int
    {
        $default = max(1, (int) config('lapis.ai.max_output_tokens'));
        $ceiling = max(1, (int) config('lapis.ai.max_output_tokens_ceiling'));
        $minimum = $ask->useCase->minimumOutputTokens();

        if ($minimum !== null && $minimum > $ceiling) {
            throw AiRequestFailed::misconfiguredBudget($ask->useCase->value, $minimum, $ceiling);
        }

        return min($ceiling, max($default, $minimum ?? 0));
    }

    protected function elapsed(float|int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}

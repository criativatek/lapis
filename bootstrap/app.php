<?php

use App\Http\Controllers\DataImportController;
use App\Http\Middleware\EndDueClassSubstitutions;
use App\Http\Middleware\EnforceInternalDemoSession;
use App\Http\Middleware\EnforceSupportSessionAccountBoundaries;
use App\Http\Middleware\EnforceSupportSessionReservedAreas;
use App\Http\Middleware\EnsureAccountIsOperational;
use App\Http\Middleware\EnsureClassroomEnabled;
use App\Http\Middleware\EnsureClassroomScope;
use App\Http\Middleware\EnsureLearningsEnabled;
use App\Http\Middleware\EnsurePersonalAiEnabled;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSchoolAcademicYear;
use App\Http\Middleware\EnsureSchoolClass;
use App\Http\Middleware\EnsureSupportTechnician;
use App\Http\Middleware\EnsureUsageCollectionControl;
use App\Http\Middleware\EnsureUsageInsightsAccess;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepSignedInPagesPrivate;
use App\Http\Middleware\RecordUsage;
use App\Http\Middleware\RequireCurrentLegalAcceptance;
use App\Http\Middleware\RequireDemoClass;
use App\Http\Middleware\RequireHigherEducationConditions;
use App\Http\Middleware\RequireHigherEducationCreation;
use App\Http\Middleware\RequireMaterialSharing;
use App\Http\Middleware\RequireModule;
use App\Http\Middleware\RequireOrganization;
use App\Http\Middleware\RequirePersonalCollaboration;
use App\Http\Middleware\ResolveOrganization;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Inertia\Inertia;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // The password of a protected copy and the secret that opens one are used byte for byte
        // by 7-Zip outside the Lapispro: spaces at the ends are part of them, never trimmed.
        $middleware->trimStrings(except: ['backup_password', 'backup_password_confirmation', 'secret']);

        $middleware->web(append: [
            HandleAppearance::class,
            // Signed-in pages stay out of the browser caches and encrypted in its history, so
            // that «Atrás» after «Terminar sessão» on a shared computer redraws nothing. Ahead of the
            // account and tenant checks below, so that a refusal by one of them is covered too.
            // What is answered before it runs (a 419 from the CSRF check, a 404 from route binding,
            // the redirect of a guest to the login) does not pass through it and carries no data.
            KeepSignedInPagesPrivate::class,
            // Before ResolveOrganization: a deactivated account is shown the door
            // rather than given a tenant.
            EnsureUserIsActive::class,
            // Antes de qualquer leitura de `class_teachers`: uma substituição cujo fim efetivo
            // já passou perde a ligação aqui, mesmo que o agendador não tenha corrido.
            EndDueClassSubstitutions::class,
            // A sessão de demonstração, conferida em cada pedido; fecha-se aqui se alguma condição falhar.
            EnforceInternalDemoSession::class,
            ResolveOrganization::class,
            // After ResolveOrganization: needs the resolved tenant (if any) to
            // check whether IT is in closure, on top of the account itself.
            EnsureAccountIsOperational::class,
            // Numa sessão de suporte técnico, a segurança da conta do professor não se toca.
            EnforceSupportSessionAccountBoundaries::class,
            // E as áreas reservadas (Educação Especial e Inclusão) não se leem: 403 também nos GET.
            EnforceSupportSessionReservedAreas::class,
            // As condições de utilização atualizadas aceitam-se uma vez, na primeira utilização depois da data; sem a
            // data não faz nada (TransversalAcceptance). Depois da sessão de suporte: aceitar numa é recusado antes.
            RequireCurrentLegalAcceptance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'organization' => RequireOrganization::class,
            'school-class' => EnsureSchoolClass::class,
            'higher-education-conditions' => RequireHigherEducationConditions::class,
            'higher-education-creation' => RequireHigherEducationCreation::class,
            'school-year' => EnsureSchoolAcademicYear::class,
            'module' => RequireModule::class,
            'platform-admin' => EnsurePlatformAdmin::class,
            'support-technician' => EnsureSupportTechnician::class,
            'usage-insights' => EnsureUsageInsightsAccess::class,
            'usage-collection-control' => EnsureUsageCollectionControl::class,
            'usage' => RecordUsage::class,
            'personal-collaboration' => RequirePersonalCollaboration::class,
            'material-sharing' => RequireMaterialSharing::class,
            'classroom' => EnsureClassroomEnabled::class,
            'learnings' => EnsureLearningsEnabled::class,
            'classroom-scope' => EnsureClassroomScope::class,
            'demo-class' => RequireDemoClass::class,
            'ai-personal' => EnsurePersonalAiEnabled::class,
        ]);

        // Resolve the tenant BEFORE route-model binding runs. Otherwise
        // SubstituteBindings queries with whatever organization was last resolved
        // (or none), and a scoped binding could load — or fail to load — the wrong
        // organization's record. Priority ordering guarantees auth runs first,
        // then ResolveOrganization, then bindings. RequireOrganization follows so
        // a missing tenant is a clean 403 rather than a binding-time surprise.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveOrganization::class);
        // A sessão de demonstração confere-se (e fecha-se) antes de qualquer resolução de inquilino ou de
        // modelos: um 403 ou um 404 mais à frente não a deixa passar sem ser vista.
        $middleware->prependToPriorityList(ResolveOrganization::class, EnforceInternalDemoSession::class);
        $middleware->appendToPriorityList(ResolveOrganization::class, RequireOrganization::class);
        // A recusa das rotas de segurança da conta numa sessão de suporte vem antes dos bindings.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnforceSupportSessionAccountBoundaries::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnforceSupportSessionReservedAreas::class);
        // A guarda das turmas da escola lê a turma JÁ resolvida: depois dos bindings.
        $middleware->appendToPriorityList(SubstituteBindings::class, EnsureSchoolClass::class);
        $middleware->appendToPriorityList(SubstituteBindings::class, EnsureSchoolAcademicYear::class);
        // A Sala de Aula desligada é 404 ANTES dos bindings: um item existente não se distingue
        // de um que não existe.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureClassroomEnabled::class);
        // As aprendizagens desligadas também: 404 antes dos bindings.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureLearningsEnabled::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
         * Never flashed back to the session when validation fails.
         *
         * THIS IS THE ONLY PLACE THAT WORKS, and it is worth saying so: a
         * `$dontFlash` property on a FormRequest looks exactly like it does
         * this and does nothing at all. The list lives on the exception
         * handler, which is what actually runs
         * `Arr::except($request->input(), $this->dontFlash)` on the way to the
         * redirect. Without this line a rejected AI credential would sit in the
         * session store in the clear and be redrawn into the form.
         *
         * `dontFlash()` MERGES with Laravel's three password defaults rather
         * than replacing them.
         */
        $exceptions->dontFlash('ai_credential');
        // A palavra-passe de uma cópia protegida, a chave de recuperação e o segredo com que se
        // abre uma cópia no restauro: nunca guardados, também não numa validação falhada.
        $exceptions->dontFlash(['backup_password', 'backup_password_confirmation', 'recovery_key', 'secret']);

        // Uma GRAVAÇÃO do Inertia com a sessão terminada não se redireciona para a entrada: o
        // ecrã de login substituía a página e levava o que o professor tinha escrito. Com 401,
        // o cliente mantém a página e pede para entrar (lib/httpErrorDialog.ts). Navegar (GET)
        // e terminar sessão continuam a ir para a entrada.
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->hasHeader('X-Inertia') || $request->isMethodSafe() || $request->is('logout')) {
                return null;
            }

            return response()->view('errors.401', [], 401);
        });

        // A request whose body outgrew post_max_size never reaches Laravel's own
        // validation — ValidatePostSize throws this from the GLOBAL middleware
        // group, before the "web" group (and StartSession within it) ever runs.
        // $request->hasSession() is therefore always false here: there is no
        // shortcut, the session has to be started by hand, the same way
        // StartSession itself does (read the id off the existing cookie —
        // never create a new session for a request that isn't really there).
        // Without this, the teacher sees a raw Laravel error page (a stack
        // trace under APP_DEBUG=true, a bare "Server Error" otherwise) instead
        // of the same friendly toast every other upload failure uses.
        $exceptions->render(function (PostTooLargeException $exception, Request $request) {
            $manager = app('session');

            if ($manager->getSessionConfig()['driver'] === null) {
                return null;
            }

            $session = $manager->driver();
            $session->setId($request->cookies->get($session->getName()));
            $session->start();
            $request->setLaravelSession($session);

            // A backup copy bigger than the server takes: back to the import page, which says why
            // and what to do (`DataImportController::tooLargeMessage`), never a 413.
            if ($request->is('data-imports')) {
                // In the address, not the session: this handler runs before the cookies are
                // decrypted, so a session flashed here would not be the teacher's.
                $session->save();

                return redirect()->route('data-imports.create', [DataImportController::TOO_LARGE_QUERY => DataImportController::TOO_LARGE_VALUE]);
            }

            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'O ficheiro é demasiado grande para ser enviado. Reduza o tamanho e tente novamente.',
            ]);

            // Nothing downstream will call this: the "web" group's own
            // StartSession middleware, which normally saves the session on
            // its way out, never runs for a request that failed this early.
            $session->save();

            return redirect($request->headers->get('referer', route('dashboard')));
        });
    })->create();

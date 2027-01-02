<?php

namespace App\Http\Middleware;

use App\Actions\Sharing\CrossAccountShares;
use App\Models\AcademicYear;
use App\Models\AccountClosureIncident;
use App\Models\SchoolClass;
use App\Models\SupportCategory;
use App\Models\SupportRequest;
use App\Models\SupportRequestStatus;
use App\Models\TeachingLevels;
use App\Models\User;
use App\Services\Ai\Personal\PersonalAi;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Classes\ClassAccess;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Entitlements\Entitlements;
use App\Support\Help\LapisCharacterContext;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\ExperimentNotice;
use App\Support\HigherEducation\SelfService;
use App\Support\InternalDemo\InternalDemoSession;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use App\Support\Legal\TransversalAcceptance;
use App\Support\Navigation\ClassSwitcher;
use App\Support\Navigation\HigherEducationContext;
use App\Support\Navigation\NavigationBuilder;
use App\Support\PilotSandbox\PilotSandbox;
use App\Support\Retention\ClosureStatusPresenter;
use App\Support\Retention\ResolveSelectedAcademicYear;
use App\Support\Sharing\MaterialSharing;
use App\Support\SupportSessions\ReservedAreas;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialNotices;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Limpa as props partilhadas antes de partilhar as deste pedido.
     *
     * O `Inertia\ResponseFactory` é um singleton e `Inertia::share()` junta com `array_merge`:
     * uma chave CONDICIONAL de `share()` (`classAccess`, só numa página de turma;
     * `higherEducation`, só com a capacidade; as da colaboração) que este pedido não escreve
     * ficava a do pedido anterior — com o utilizador e a turma desse pedido. Em PHP-FPM cada
     * pedido arranca uma aplicação nova e isto não acontece; acontece em qualquer processo que
     * sirva vários pedidos com o mesmo container (testes com vários pedidos, um servidor
     * persistente). Nada mais na aplicação chama `Inertia::share()`, por isso não se perde nada.
     */
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::flushShared();

        return parent::handle($request, $next);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $currentOrganization = app(CurrentOrganization::class);
        $hasOrganization = $currentOrganization->isResolved();
        $user = $request->user();
        $closureStatus = app(ClosureStatusPresenter::class);
        // O contexto (escola ou superior) e os anos, lidos SÓ quando uma prop os pede e uma vez
        // por pedido (M8): `share()` corre em todos os pedidos — também nos POST e nos JSON, que
        // não desenham nada —, e os anos letivos vêm de uma só consulta, partida por nível.
        // O contexto é o da página (decisão de 23/12, ver HigherEducationContext). Sem a
        // capacidade `higher_education` nada do superior corre: as props partilhadas de uma conta
        // só da escola ficam byte a byte como eram.
        $higherEducation = app(HigherEducationContext::class);
        $higherEducationAvailable = $user !== null && $hasOrganization && $higherEducation->isAvailable();
        $yearContext = null;
        $context = function () use (&$yearContext, $request, $hasOrganization, $higherEducation, $higherEducationAvailable): array {
            if ($yearContext !== null) {
                return $yearContext;
            }

            $academicYears = $hasOrganization ? $higherEducation->schoolYears($request) : collect();
            $higherEducationYears = $higherEducationAvailable ? $higherEducation->years($request) : null;
            $resolved = $higherEducationYears === null ? null : $higherEducation->resolve($request, $higherEducationYears);

            return $yearContext = [
                'schoolYears' => $academicYears,
                'selectedSchoolYear' => app(ResolveSelectedAcademicYear::class)->forRequest($academicYears, $request),
                'higherYears' => $higherEducationYears,
                'higherYear' => $resolved['year'] ?? null,
                'inHigher' => $resolved !== null && $resolved['active'],
            ];
        };

        // The class genuinely in view, when the matched route already bound
        // one — never re-resolved from a raw id, and never shown before the
        // same `view` check every controller already runs for it. Runs by
        // the time this middleware executes: SubstituteBindings is part of
        // the framework's own `web` group, ahead of everything appended
        // here, so `route('class')` is already the model, not its ulid.
        $boundClass = $request->route('class');
        $scopedClass = $boundClass instanceof SchoolClass
            && $user !== null
            && Gate::forUser($user)->allows('view', $boundClass)
            ? $boundClass
            : null;

        // A turma em vista também nas páginas de um elemento, aula, medida ou registo dela.
        $viewedClass = $user === null ? null : ClassAccess::classOf($request);

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'appVersion' => config('app.version'),
            // The public footer names the entity behind the product — the same
            // one the Privacy Policy names (LegalDocuments::controller()).
            'legalEntity' => fn (): array => [
                'name' => LegalDocuments::controller()['name'],
                'address' => LegalDocuments::controller()['address'],
            ],
            // O botão de reportar um problema vive no layout, logo está em todas
            // as páginas autenticadas e não tem um controlador seu de onde
            // receber a lista. É a MESMA de `SupportController::create()`, e
            // preguiçosa: só é calculada quando alguém abre o formulário.
            'supportCategories' => fn (): array => SupportCategory::options(),
            // Pedidos do próprio utilizador a que o suporte respondeu e que
            // esperam por ele. O estado `waiting_for_user` É o marcador de «há
            // resposta por ler» — vira ao responder o operador, desvira ao
            // responder o professor — por isso não há coluna nova nenhuma.
            // Contagem, nunca conteúdo; e `withoutGlobalScopes` porque o
            // suporte vive fora da tenancy (ADR-0011) e um pedido é de quem o
            // escreveu, não da organização onde estava.
            'supportAwaitingReply' => fn (): int => $user === null ? 0 : SupportRequest::query()
                ->withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->where('status', SupportRequestStatus::WaitingForUser)
                ->count(),
            // Pedidos de colaboração (E14): a NOTIFICAÇÃO é só esta contagem — os pedidos que
            // esperam uma ação deste utilizador —, nunca conteúdo, nunca o nome de um aluno.
            // A chave só existe com a capacidade «Colaboração» (desde a 0.242.0 já não a área
            // «Educação Especial e Inclusão»): sem ela, as props partilhadas ficam byte a byte
            // como eram. Preguiçosa: só se conta quando a página a lê.
            // Fora do backoffice: as páginas de administração da plataforma não leem dados
            // pedagógicos, nem para uma contagem.
            // Numa sessão de suporte, nem a contagem (os pedidos são reservados: ReservedAreas).
            ...($user === null || ! $hasOrganization || $request->routeIs('admin.*') || ! app(Entitlements::class)->allows('collaboration')
                || ! ReservedAreas::canRead(ReservedAreas::COLLABORATION, $request)
                ? []
                : ['collaborationRequestsAwaiting' => fn (): int => app(CollaborationRequestAccess::class)->awaitingCount($user)]),
            // Colaboração direta entre contas pessoais: a mesma regra — só uma contagem (convites e
            // pedidos diretos à espera de uma ação), e só com a chave ligada, numa conta pessoal e
            // com a capacidade na conta pessoal. Desligada, nada disto existe nas props.
            ...($user === null || ! $hasOrganization || $request->routeIs('admin.*') || ! PersonalCollaboration::enabled()
                || ! app(CurrentOrganization::class)->get()->isPersonal() || ! app(PersonalCollaboration::class)->participates($user)
                ? []
                : ['personalCollaborationAwaiting' => fn (): int => app(PersonalCollaboration::class)->awaitingCount($user)]),
            // Partilha de materiais entre contas: só a contagem das partilhas recebidas à espera de
            // resposta (do utilizador, em qualquer organização), e só com a chave ligada. Desligada,
            // a chave não existe nas props.
            ...($user === null || ! $hasOrganization || $request->routeIs('admin.*') || ! MaterialSharing::enabled()
                || ! app(MaterialSharing::class)->participates($user)
                ? []
                : ['materialSharesAwaiting' => fn (): int => app(CrossAccountShares::class)->awaitingCount($user)]),
            // A personagem «Lápis»: a chave só existe com a flag ligada e com
            // sessão. Nas páginas de avaliação, documentos ou projeção vem sem figura. Fora
            // disso as props partilhadas ficam byte a byte como eram.
            ...($user === null || ! $hasOrganization || ! LapisCharacterContext::enabled()
                ? []
                : ['lapisCharacter' => fn (): array => app(LapisCharacterContext::class)->props($request)]),
            // O aviso de fim do período experimental Pro (faixa, Painel e Plano): a chave só existe
            // para o responsável de uma conta pessoal, fora do backoffice e de uma sessão de suporte
            // técnico, com os avisos ligados. Preguiçosa, e sem consultas próprias para quem não tem
            // período experimental: lê as subscrições que a resolução dos direitos já leu.
            ...($user === null || ! $hasOrganization || $request->routeIs('admin.*') || ! TrialNotices::enabled()
                || ($request->hasSession() && $request->session()->has('impersonator_id'))
                || ! $currentOrganization->get()->isPersonal() || ! $user->owns($currentOrganization->get())
                ? []
                : ['trialNotice' => fn (): ?array => app(TrialNotices::class)->safelyForViewer(
                    $currentOrganization->get(),
                    $user,
                    // O aviso inteiro (pedido em validação, oferta, botões) só no Painel e no Plano;
                    // nas outras páginas a faixa só precisa da linha e da dispensa.
                    $request->routeIs('dashboard', 'settings.plan.edit'),
                )]),
            // O alerta do Backoffice: quantos encerramentos de conta pedem atenção (pendentes porque
            // um ficheiro não saiu, ou resolvidos por confirmar). Só uma contagem, só nas páginas do
            // backoffice e só para um administrador da plataforma: fora disso a chave não existe e as
            // props partilhadas ficam byte a byte como eram.
            ...($user === null || ! $request->routeIs('admin.*') || ! $user->isPlatformAdmin()
                ? []
                : ['adminAlerts' => fn (): array => ['closureIncidents' => AccountClosureIncident::query()->needingAttention()->count()]]),
            // A turma de demonstração: só a chave, e só ligada (`lapis.demo_class_enabled`).
            // Desligada, as props partilhadas ficam byte a byte como eram.
            ...(! RequireDemoClass::enabled() ? [] : ['demoClassEnabled' => true]),
            // Se há condições de utilização por aceitar: a faixa que lembra que criar e alterar está suspenso. Vai sempre,
            // verdadeiro ou falso, também nos recarregamentos parciais (`only: […]`): é como chega a uma página aberta à
            // hora da data, e como a faixa sai depois de aceitar. Sem a data (ou sem sessão), a chave não existe.
            ...($user === null || ! TransversalAcceptance::required()
                ? []
                : ['legalAcceptancePending' => Inertia::always(! TransversalAcceptance::isCurrent($user))]),
            'auth' => [
                'user' => $user,
                // The ONE thing the client is told about the backoffice: whether
                // to draw its entry point. A boolean, never the operator's reach
                // — no account list, no counts, nothing an ordinary teacher's
                // payload should not also be able to carry. Presentation only:
                // `EnsurePlatformAdmin` is what actually guards /admin, and a
                // forged `true` here buys a link to a 403.
                'is_platform_admin' => $user?->isPlatformAdmin() ?? false,
                'is_support_technician' => $user?->isSupportTechnician() ?? false,
                // Do mesmo tom: se desenhar a entrada «Utilização». Apresentação,
                // não acesso — `EnsureUsageInsightsAccess` é quem guarda /admin/usage.
                'can_view_usage_insights' => $user?->canViewUsageInsights() ?? false,
                // Se há uma Política de Privacidade mais recente do que o
                // último aviso que esta pessoa fechou. Apenas isso: um booleano
                // que decide se se desenha uma faixa informativa. Não é uma
                // aceitação pendente e não bloqueia nada — ver
                // `User::shouldSeePrivacyNotice()`.
                'should_see_privacy_notice' => $user?->shouldSeePrivacyNotice() ?? false,
                // O que mudou nessa versão, para a faixa o dizer: a ativação das
                // métricas de utilização traz o seu próprio aviso (com a forma de
                // se opor), e não o texto de uma versão anterior.
                'privacy_notice_topic' => ($user?->shouldSeePrivacyNotice() ?? false)
                    ? PrivacyVersion::latestChange()
                    : null,
                // A versão do serviço letivo anuncia-se antes de valer: a faixa diz
                // a data e dá a ler a versão que vem (`in_force` false) ou diz que
                // já está em vigor (`in_force` true).
                // A chave só existe com uma data definida: sem ela, as props
                // partilhadas ficam byte a byte como eram (BaseSurfacesUnchangedTest).
                ...(PrivacyVersion::lessonServiceDate() === null ? [] : [
                    'privacy_notice_lesson_service' => [
                        'effective_from' => PrivacyVersion::lessonServiceDate()->toDateString(),
                        'in_force' => PrivacyVersion::describesLessonService(),
                    ],
                ]),
                // O ensino superior anuncia-se como o serviço letivo; a chave só existe com textos e data.
                ...(PrivacyVersion::higherEducationDate() === null ? [] : [
                    'privacy_notice_higher_education' => [
                        'effective_from' => PrivacyVersion::higherEducationDate()->toDateString(),
                        'in_force' => PrivacyVersion::describesHigherEducation(),
                        ...LegalDocuments::higherEducationSubprocessorChange(),
                    ],
                ]),
                // Ainda por ler: a versão dos Termos sobre os Membros Fundadores pode ser mais recente e ficar
                // com o assunto da faixa, e o aviso do ensino superior não se pode calar por isso.
                ...($user === null || ! PrivacyVersion::pendingHigherEducationNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_higher_education_pending' => true]),
                // Os avisos sobre a IA ainda por ler, com datas independentes entre si. Como acima, a chave só
                // existe quando há alguma coisa a dizer.
                ...($user === null || ($aiNotice = PrivacyVersion::pendingAiNotice($user->privacy_notice_dismissed_at)) === null
                    ? []
                    : ['privacy_notice_ai' => $aiNotice]),
                // A versão que descreve a colaboração entre contas, ainda por ler: aviso próprio, ao lado dos da IA.
                // Como acima, a chave só existe quando há alguma coisa a dizer.
                ...($user === null || ! PrivacyVersion::pendingPersonalCollaborationNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_personal_collaboration' => true]),
                // A versão que descreve a pesquisa de colegas pelo nome, ainda por ler: o mesmo.
                ...($user === null || ! PrivacyVersion::pendingColleagueSearchNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_colleague_search' => true]),
                // A versão que descreve o acesso do aluno à autoavaliação, ainda por ler: o mesmo.
                ...($user === null || ! PrivacyVersion::pendingSelfAssessmentAccessNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_self_assessment_access' => true]),
                // A versão que descreve a partilha de materiais pedagógicos entre utilizadores, ainda por ler: o mesmo.
                ...($user === null || ! PrivacyVersion::pendingMaterialSharingNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_material_sharing' => true]),
                // A versão que acrescenta os convites de partilha a quem não tem conta, ainda por ler: o mesmo.
                ...($user === null || ! PrivacyVersion::pendingMaterialSharingInvitationsNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_material_sharing_invitations' => true]),
                // A versão que descreve a área «Educação Especial e Inclusão», ainda por ler: o mesmo.
                ...($user === null || ! PrivacyVersion::pendingSpecialEducationNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_special_education' => true]),
                // A versão que acerta os textos da inteligência artificial com a ativação por funcionalidade, ainda por
                // ler: o mesmo.
                ...($user === null || ! PrivacyVersion::pendingAiTextsNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_ai_texts' => true]),
                // A versão dos Termos sobre a renovação dos Membros Fundadores, ainda por ler: o mesmo.
                ...($user === null || ! PrivacyVersion::pendingFounderRenewalNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_founder_renewal' => true]),
                // A versão dos Termos com a Declaração de Responsabilidade do Utilizador, anunciada com antecedência: a
                // faixa diz a data e dá a ler a versão que vem. Só com uma data definida, e só enquanto estiver por ler.
                ...($user === null || ! PrivacyVersion::pendingTermsResponsibilityNotice($user->privacy_notice_dismissed_at)
                    ? []
                    : ['privacy_notice_terms_responsibility' => [
                        'effective_from' => (string) PrivacyVersion::termsResponsibilityDate()?->toDateString(),
                        'in_force' => PrivacyVersion::describesTermsResponsibility(),
                    ]]),
                'organization' => $hasOrganization ? [
                    'ulid' => $currentOrganization->get()->ulid,
                    'name' => $currentOrganization->get()->name,
                    'type' => $currentOrganization->get()->type->value,
                    'is_owner' => $user !== null && $user->owns($currentOrganization->get()),
                ] : null,
                // Every organization this person can switch into (Fatia 2) — one
                // indexed query on the pivot, not per-page N+1. A user with just
                // the one organization everybody starts with gets a one-item list;
                // the switcher itself decides whether that is worth showing.
                'organizations' => $user === null
                    ? []
                    : $user->organizations()->orderBy('organization_memberships.joined_at')->orderBy('organization_memberships.id')->get()->map(fn ($organization) => [
                        'ulid' => $organization->ulid,
                        'name' => $organization->name,
                        'type' => $organization->type->value,
                        'is_owner' => $user->owns($organization),
                    ])->values(),
            ],
            // Menu already filtered by entitlements, and the module keys the org
            // holds, so the client can gate presentation without re-deriving it.
            'nav' => fn () => $hasOrganization
                ? app(NavigationBuilder::class)->forCurrentOrganization($context()['inHigher'])
                : ['sections' => [], 'footer' => []],
            // «Ligação pessoal de IA» no menu das Configurações. A chave só existe nas páginas das
            // Configurações: nas outras, as props partilhadas ficam byte a byte como eram. Falsa
            // numa sessão de suporte e para quem não a pode iniciar nem tem uma ligação a gerir.
            // Apresentação: as rotas continuam a autorizar cada pedido (EnsurePersonalAiEnabled).
            ...(! $request->is('settings/*') ? [] : [
                'personalAiSettings' => fn (): bool => $user !== null && $hasOrganization && ! $request->session()->has('impersonator_id')
                    && ((app(PersonalAi::class)->providerEnabled('openrouter') && app(Entitlements::class)->allows(PersonalAi::MODULE))
                        || app(EnsurePersonalAiEnabled::class)->hasSomethingToManage($user)),
            ]),
            // The two lists say different things and must stay apart: `modules`
            // is ALLOWED — full use, writes included — and every component
            // already written against it keeps that exact meaning.
            // `readOnlyModules` is the modules a suspended organization may
            // still consult but not change. A key in neither is locked. This
            // lets a screen tell "you cannot do this" from "you cannot do this
            // right now" without ever asking about plans or subscriptions.
            'modules' => fn () => app(Entitlements::class)->modules(),
            'readOnlyModules' => fn () => app(Entitlements::class)->readOnlyModules(),
            // The header context. Academic year reads the same heuristic
            // AcademicYearRetentionClassifier already uses and tests (single
            // Active year, else most recent by starts_on) — never invented
            // here. `class` is the route's own bound SchoolClass when the
            // current route resolved one — real context the page already
            // has, not a guess — and `classes` are the turmas the chip lets
            // the teacher switch to, each with its destination worked out
            // by ClassSwitcher (same page on the other class, or the class
            // page). No period, no loose subject or grade level: the chips
            // that showed them were disabled placeholders and are gone.
            //
            // NAMED `workContext`, NOT `scope`, because a page prop with the
            // same key replaces a shared prop — and the classifications page
            // already sends its own `scope` (the period/accumulated toggle).
            // Under the old name the header silently lost its context on
            // exactly the page where switching class matters most.
            'selectableAcademicYears' => fn () => $context()['inHigher'] && $context()['higherYears'] !== null
                // No contexto do superior o seletor lista os anos do superior — e só esses —, com a
                // instituição ao lado (o nome do ano pode repetir-se entre instituições).
                ? $higherEducation->selectorOptions($context()['higherYears'], $context()['higherYear'])
                : ($hasOrganization
                ? $context()['schoolYears']
                    ->take(4)
                    ->map(fn (AcademicYear $academicYear): array => [
                        'ulid' => $academicYear->ulid,
                        'label' => $academicYear->label,
                        'is_current' => $context()['selectedSchoolYear'] !== null && $academicYear->is($context()['selectedSchoolYear']),
                    ])
                    ->values()
                : []),
            // O contexto do superior, só para quem tem a capacidade: sem ela a chave não existe.
            // `common` diz ao cliente se a página é comum aos dois níveis (preserva a origem do
            // separador, `resources/js/lib/workContext.ts`).
            ...(! $higherEducationAvailable ? [] : [
                'higherEducation' => fn (): array => [
                    'active' => $context()['inHigher'],
                    'common' => $higherEducation->isCommonPage($request),
                    'href' => route('higher-education.index'),
                ],
            ]),
            // «Níveis em que leciono»: a chave só existe com a disponibilização ligada.
            ...($user === null || ! SelfService::enabled() ? [] : [
                'teachingLevels' => fn (): array => [
                    'preference' => $user->teaching_levels?->value,
                    // O alternador «Escola | Ensino Superior», para quem leciona nos dois.
                    'switcher' => $higherEducationAvailable && $user->teaching_levels === TeachingLevels::Both,
                    // O cartão «Ativar o Ensino Superior» do Painel.
                    'activationAvailable' => $hasOrganization && ($user->teaching_levels?->includesHigher() ?? false)
                        && app(Activation::class)->status($currentOrganization->get(), $user) === Activation::AVAILABLE,
                ],
            ]),
            // A quem está no superior, seja qual for a via do acesso: fictícios ou experimental, o fim
            // próximo e as condições por aceitar. Depende do acesso e não da chave da ativação autónoma.
            ...(! $higherEducationAvailable
                ? []
                : ['higherExperiment' => fn (): array => ExperimentNotice::for($currentOrganization->get(), $user)]),
            // O que o utilizador pode fazer na turma em vista (observador, arquivada):
            // a interface esconde o que o servidor recusaria. Só apresentação.
            // Só existe numa página de uma turma: as outras não ganham uma chave nova.
            ...($user === null || $viewedClass === null
                ? []
                : ['classAccess' => fn (): ?array => ClassAccess::for($user, $viewedClass)]),
            'workContext' => fn () => [
                'academicYear' => $context()['inHigher'] ? $context()['higherYear']?->label : $context()['selectedSchoolYear']?->label,
                'class' => $scopedClass === null ? null : [
                    'ulid' => $scopedClass->ulid,
                    'label' => $scopedClass->label,
                    'subject' => $scopedClass->subject->name,
                    'gradeLevel' => $scopedClass->grade_level,
                ],
                'classes' => $scopedClass === null || ! ($teacher = $request->user()) instanceof User
                    ? []
                    : app(ClassSwitcher::class)->optionsFor($request, $teacher, $scopedClass),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // A platform admin viewing the app as a teacher — drives the banner.
            'impersonating' => $request->session()->has('impersonator_id')
                ? ['name' => $request->user()?->name]
                : null,
            // A sessão de demonstração (conta interna, dados fictícios) — a faixa e o «Sair». A chave só
            // existe nessa sessão: as outras páginas ficam com as props exatamente como estavam.
            ...(InternalDemoSession::isActive() ? ['demoSession' => InternalDemoSession::banner()] : []),
            // Na organização de ensaio do piloto, uma faixa diz onde se está (`PilotSandbox`).
            ...(PilotSandbox::isCurrent() ? ['pilotSandbox' => true] : []),
            // Fatia 5 (§13-§14): the recovery-window banners. Backend decides
            // recoverable/eligible — the client only ever displays what it is
            // told, never recomputes the boundary.
            'accountClosure' => $user !== null && $user->isClosureRequested()
                ? $closureStatus->personal($user->closure_requested_at, $user->scheduled_deletion_at)
                : null,
            'organizationClosure' => $hasOrganization && $currentOrganization->get()->isClosureRequested()
                ? [
                    ...$closureStatus->institutional(
                        $currentOrganization->get()->closure_requested_at,
                        $currentOrganization->get()->scheduled_deletion_at,
                    ),
                    'is_owner' => $user !== null && $user->owns($currentOrganization->get()),
                ]
                : null,
        ];
    }
}

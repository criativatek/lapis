<?php

use App\Http\Controllers\AcademicCalendarExceptionController;
use App\Http\Controllers\AcademicCalendarImportController;
use App\Http\Controllers\AcademicYearCalendarController;
use App\Http\Controllers\AcademicYearContextController;
use App\Http\Controllers\AcademicYearController;
use App\Http\Controllers\AcademicYearPrepareController;
use App\Http\Controllers\AccompaniedStudentController;
use App\Http\Controllers\AccompanimentContinuityController;
use App\Http\Controllers\AccompanimentController;
use App\Http\Controllers\AccompanimentDiaryController;
use App\Http\Controllers\AccompanimentMeasuresController;
use App\Http\Controllers\AccompanimentOrganizationController;
use App\Http\Controllers\AccompanimentOverviewController;
use App\Http\Controllers\AccompanimentStudentMeasureController;
use App\Http\Controllers\AccompanimentSupportController;
use App\Http\Controllers\AccompanimentSynthesisController;
use App\Http\Controllers\AccompanimentTermsController;
use App\Http\Controllers\AccumulatedBreakdownController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\ActivitySessionController;
use App\Http\Controllers\AdaptationExceptionController;
use App\Http\Controllers\AssessmentAnalysisController;
use App\Http\Controllers\AssessmentAnalysisDocumentController;
use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\AssessmentMomentController;
use App\Http\Controllers\AssessmentProfileController;
use App\Http\Controllers\AssessmentProfileVersionController;
use App\Http\Controllers\CalendarEventController;
use App\Http\Controllers\ChangelogController;
use App\Http\Controllers\CharacterisationImportController;
use App\Http\Controllers\ClassCharacterisationController;
use App\Http\Controllers\ClassController;
use App\Http\Controllers\ClassDomainReassociationController;
use App\Http\Controllers\ClassGroupController;
use App\Http\Controllers\ClassificationController;
use App\Http\Controllers\ClassificationRectificationController;
use App\Http\Controllers\ClassNotebookController;
use App\Http\Controllers\ClassOthersWorkController;
use App\Http\Controllers\ClassPhotoImportController;
use App\Http\Controllers\ClassProfileMigrationController;
use App\Http\Controllers\ClassProfileRequirementController;
use App\Http\Controllers\ClassReassignmentController;
use App\Http\Controllers\ClassroomController;
use App\Http\Controllers\ClassroomItemController;
use App\Http\Controllers\ClassroomSettingsController;
use App\Http\Controllers\ClassStatisticsAnalysisController;
use App\Http\Controllers\ClassStatisticsController;
use App\Http\Controllers\ClassSubstitutionController;
use App\Http\Controllers\ClassSynopsisExportController;
use App\Http\Controllers\CollaborationRequestController;
use App\Http\Controllers\ConfigurationSharingController;
use App\Http\Controllers\CorrectionImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\DataImportController;
use App\Http\Controllers\Demo\DemoClassController;
use App\Http\Controllers\Demo\DemoProfileController;
use App\Http\Controllers\Demo\DemoRecalculationController;
use App\Http\Controllers\DescriptorLibraryController;
use App\Http\Controllers\DiaryTagController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\EnrollmentExceptionController;
use App\Http\Controllers\EvaluationSheetCompareController;
use App\Http\Controllers\EvaluationSheetController;
use App\Http\Controllers\EvaluationSheetCsvExportController;
use App\Http\Controllers\EvaluationSheetDomainDecisionController;
use App\Http\Controllers\EvaluationSheetGridDocumentController;
use App\Http\Controllers\EvaluationSheetHistoryController;
use App\Http\Controllers\EvaluationSheetInovarExportController;
use App\Http\Controllers\EvaluationSheetMeetingPackageController;
use App\Http\Controllers\EvaluationSheetSnapshotExportController;
use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\ExperimentalAreaRequestController;
use App\Http\Controllers\ExperimentalAreaStartController;
use App\Http\Controllers\FinalDomainDecisionController;
use App\Http\Controllers\FirstAccessController;
use App\Http\Controllers\HelpAssistantController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\HigherEducationActivationController;
use App\Http\Controllers\HigherEducationConditionsController;
use App\Http\Controllers\HigherEducationController;
use App\Http\Controllers\HigherEducationExportController;
use App\Http\Controllers\HigherEducationGridController;
use App\Http\Controllers\HigherEducationStudentImportController;
use App\Http\Controllers\HigherEducationYearController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InovarExportController;
use App\Http\Controllers\InstitutionAdminController;
use App\Http\Controllers\InstitutionAiController;
use App\Http\Controllers\InstrumentAccountShareController;
use App\Http\Controllers\InstrumentAdaptationsController;
use App\Http\Controllers\InstrumentCommentsController;
use App\Http\Controllers\InstrumentController;
use App\Http\Controllers\InstrumentGridDocumentController;
use App\Http\Controllers\InstrumentLearningLinkController;
use App\Http\Controllers\InstrumentResultsController;
use App\Http\Controllers\InstrumentShareController;
use App\Http\Controllers\InstrumentStudentCommentController;
use App\Http\Controllers\InterimAssessmentController;
use App\Http\Controllers\InterventionController;
use App\Http\Controllers\InvitationAcceptanceController;
use App\Http\Controllers\IssueReportController;
use App\Http\Controllers\LearningLibraryController;
use App\Http\Controllers\LegalAcceptanceController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\LessonActivityPostponementController;
use App\Http\Controllers\LessonAnnulmentController;
use App\Http\Controllers\LessonAttendanceController;
use App\Http\Controllers\LessonBatchController;
use App\Http\Controllers\LessonCalendarConflictController;
use App\Http\Controllers\LessonController;
use App\Http\Controllers\LessonInsertionController;
use App\Http\Controllers\LessonNumberController;
use App\Http\Controllers\LessonReminderController;
use App\Http\Controllers\LessonScheduleController;
use App\Http\Controllers\LessonSequenceController;
use App\Http\Controllers\LessonServiceReportController;
use App\Http\Controllers\LessonWeekController;
use App\Http\Controllers\MarketingController;
use App\Http\Controllers\MaterialShareInvitationController;
use App\Http\Controllers\MaterialSharingController;
use App\Http\Controllers\MeasureMonitoringController;
use App\Http\Controllers\MeasuresReferenceController;
use App\Http\Controllers\NationalHolidaySuggestionController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationMembershipController;
use App\Http\Controllers\PedagogicalResourceController;
use App\Http\Controllers\PersonalCollaborationController;
use App\Http\Controllers\PreviousClassStudentController;
use App\Http\Controllers\PrivacyNoticeController;
use App\Http\Controllers\PublicSelfAssessmentController;
use App\Http\Controllers\PublicSupportController;
use App\Http\Controllers\QuickRecordController;
use App\Http\Controllers\RecordConsultationController;
use App\Http\Controllers\Records\IncidentDescriptionRewriteController;
use App\Http\Controllers\Records\RecordCommunicationController;
use App\Http\Controllers\Reports\ClassMeasuresMapController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Reports\ReportExportController;
use App\Http\Controllers\Reports\ReportRewriteController;
use App\Http\Controllers\Reports\ReportSectionController;
use App\Http\Controllers\Reports\ReportTemplateController;
use App\Http\Controllers\ResultsController;
use App\Http\Controllers\RosterImportController;
use App\Http\Controllers\ScaleController;
use App\Http\Controllers\ScaleMentionsController;
use App\Http\Controllers\SelfAssessmentController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\StudentDirectoryController;
use App\Http\Controllers\StudentGoalController;
use App\Http\Controllers\StudentMergeController;
use App\Http\Controllers\StudentNotebookController;
use App\Http\Controllers\StudentPedagogicalProfileController;
use App\Http\Controllers\StudentPhotoController;
use App\Http\Controllers\StudentProgressController;
use App\Http\Controllers\StudentResultsAnalysisController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\SubjectParticipationController;
use App\Http\Controllers\SupportClassStudentController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\TeacherTimetableController;
use App\Http\Controllers\TeachingStartController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TimetableActivityController;
use App\Http\Controllers\TimetableImportController;
use App\Http\Controllers\VoucherValidationController;
use App\Http\Middleware\AskTeachingLevelsOnFirstAccess;
use App\Http\Middleware\EnterTeachingContext;
use App\Http\Middleware\KeepOutOfCaches;
use Illuminate\Support\Facades\Route;

// The public landing page. A GET (not Route::inertia) because the plan cards
// are read from the entitlement tables — see HomeController.
Route::get('/', HomeController::class)->name('home');

// The rest of the marketing site — one page per search intent. Public, no
// tenant. The list of what exists is App\Support\Seo\PublicPages.
Route::get('funcionalidades', [MarketingController::class, 'features'])->name('marketing.features');
Route::get('funcionalidades/{slug}', [MarketingController::class, 'feature'])->name('marketing.feature');
Route::get('planos', [MarketingController::class, 'plans'])->name('marketing.plans');
Route::get('recursos', [MarketingController::class, 'resources'])->name('marketing.resources');
// Antes de «recursos/{slug}»: um segmento fixo acima do genérico.
Route::get('recursos/apresentar-a-minha-escola', [MarketingController::class, 'presentToSchool'])->name('marketing.present-to-school');
Route::get('recursos/{slug}', [MarketingController::class, 'guide'])->name('marketing.guide');
Route::get('seguranca', [MarketingController::class, 'security'])->name('marketing.security');
Route::get('sobre', [MarketingController::class, 'about'])->name('marketing.about');

// O botão da Educação Especial e Inclusão no site público. Só existe com a área aberta (404 com
// ela fechada); sem sessão leva à criação de conta e volta, com sessão leva ao pedido de acesso. Só LÊ.
Route::get('experimentar/educacao-especial-e-inclusao', ExperimentalAreaStartController::class)
    ->name('experimental-areas.start');

// «Este código vale?» — a validação REAL por trás do campo de voucher da
// landing. Público porque quem pergunta ainda nem conta tem; throttled porque
// um campo de texto sem sessão é um oráculo de enumeração se ninguém o travar;
// e só LÊ — resgatar exige conta, no checkout ou na página do plano.
Route::middleware('throttle:10,1')->post('voucher/validate', VoucherValidationController::class)
    ->name('voucher.validate');

// «Fale connosco» — a Central de Suporte para quem ainda não tem conta, ou não
// consegue entrar nela. CRIA E MAIS NADA: não há GET de um pedido, não há URL
// assinada e não há recuperação por referência — `SUP-XXXXXX` é um número de
// protocolo, não uma credencial (ADR-0011 §3). Limitado a 5 por minuto; o IP
// serve ao limitador e não é gravado.
Route::get('contacto', [PublicSupportController::class, 'create'])->name('support.public.create');
Route::middleware('throttle:5,1')->post('contacto', [PublicSupportController::class, 'store'])
    ->name('support.public.store');

// robots.txt and sitemap.xml, served by the application so both can name the
// site's own address instead of a domain frozen into a file in public/.
// See SeoController — the old public/robots.txt was deleted with this, because
// a real file there is answered by the web server and this route would never
// have run.
Route::get('robots.txt', [SeoController::class, 'robots'])->name('seo.robots');
Route::get('sitemap.xml', [SeoController::class, 'sitemap'])->name('seo.sitemap');

// As páginas legais. Públicas, sem 'auth' e sem 'organization': quem precisa
// de as ler antes de criar conta tem de as conseguir abrir sem ter conta.
Route::get('termos', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('privacidade', [LegalController::class, 'privacy'])->name('legal.privacy');
Route::get('tratamento-de-dados', [LegalController::class, 'processing'])->name('legal.processing');
Route::get('subcontratantes', [LegalController::class, 'subprocessors'])->name('legal.subprocessors');
Route::get('condicoes-ensino-superior', [LegalController::class, 'higherEducation'])->name('legal.higher-education');
Route::get('condicoes-educacao-especial', [LegalController::class, 'experimentalAccompaniment'])->name('legal.experimental-accompaniment');

// A aceitação transversal das condições de utilização, para quem já tinha conta (`TransversalAcceptance`): o ecrã
// «Atualizámos as condições de utilização», aceitar, e continuar só para consultar. Só `auth`: é da conta, não de
// uma organização, e quem ainda não confirmou o email também a pode aceitar. Numa sessão de suporte, aceitar e adiar
// são recusados (EnforceSupportSessionAccountBoundaries).
Route::middleware(['auth'])->group(function () {
    Route::get('condicoes-de-utilizacao/atualizacao', [LegalAcceptanceController::class, 'show'])->name('legal-acceptance.show');
    Route::middleware('throttle:10,1,legal-acceptance')->post('condicoes-de-utilizacao/atualizacao', [LegalAcceptanceController::class, 'store'])->name('legal-acceptance.store');
    Route::post('condicoes-de-utilizacao/atualizacao/consultar', [LegalAcceptanceController::class, 'defer'])->name('legal-acceptance.defer');
});

// Not tenant data — the changelog is the same for everyone, so it stays
// outside the 'organization' group (no tenant resolution needed).
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('novidades', [ChangelogController::class, 'index'])->name('changelog.index');
});

// O Centro de Ajuda (A2, Onboarding & Help) — same reasoning as «novidades»
// above: the article set is the same for every organization, so this stays
// outside the 'organization' group too. «search» is declared before the
// {article} wildcard below, or it would be swallowed as an (invalid)
// article id — the same ordering «reports/novo» before «reports/{report}»
// already uses.
Route::middleware(['auth', 'verified'])->group(function () {
    /*
     * Central de Suporte, do lado de quem tem conta.
     *
     * SEM `module:`, como o Centro de Ajuda logo abaixo: o suporte humano não é
     * uma capability e não entra em nenhuma PlanVersion — Base, Pro e
     * Institucional têm o mesmo (ADR-0011). Um professor no Base que não
     * consegue entrar na conta é quem mais precisa disto.
     *
     * O pedido resolve-se pelo ULID e a policy decide; não há rota que aceite
     * uma referência, de propósito.
     */
    Route::get('support', [SupportController::class, 'index'])->name('support.index');
    Route::get('support/novo', [SupportController::class, 'create'])->name('support.create');
    Route::middleware('throttle:6,1')->post('support', [SupportController::class, 'store'])->name('support.store');
    Route::get('support/{support}', [SupportController::class, 'show'])->name('support.show');
    Route::middleware('throttle:10,1')->post('support/{support}/mensagens', [SupportController::class, 'reply'])
        ->name('support.reply');

    /*
     * O widget de reportar problema. Rota propria porque leva multipart, imagens
     * e uma decisao de consentimento que o formulario de conversa nao tem — mas
     * cai na MESMA fila, pela mesma accao. Throttle mais apertado: cada pedido
     * pode trazer tres imagens de 5 MB.
     */
    Route::middleware('throttle:5,1')->post('issues', [IssueReportController::class, 'store'])
        ->name('issues.store');
    Route::get('support/{support}/imagens/{attachment}', [IssueReportController::class, 'image'])
        ->name('support.image');

    Route::get('help', [HelpController::class, 'index'])->name('help.index');
    Route::get('help/search', [HelpController::class, 'search'])->name('help.search');
    // «Assistente Lapispro» — above the {article} wildcard for the same reason
    // «search» is. It is a POST and the wildcard is a GET, so nothing would
    // actually be swallowed today; keeping every fixed help path above the
    // catch-all is what stops the next person who adds one from debugging a
    // 404.
    //
    // Gated inside the controller rather than by `module:`, because the Centro
    // de Ajuda has no 'organization' middleware and because a locked
    // capability must still render the page with an honest explanation, never
    // a 403 where the help articles used to be.
    //
    // NO `throttle:` MIDDLEWARE, deliberately. AiGateway rate-limits the
    // `help_assistant` capability itself — per user and per organization —
    // because it must also work for a job or a command, where there is no
    // middleware stack. Adding a route throttle for the same capability would
    // count every request twice and halve the ceiling (ai-core contract §6).
    Route::post('help/assistente', [HelpAssistantController::class, 'store'])
        ->name('help.assistant');
    Route::get('help/{article}', [HelpController::class, 'show'])->name('help.show');
});

// The student's no-login entry into a self-assessment (§15): no 'auth', no
// 'organization'. The common address takes the personal code of the student's
// card (or the QR's, which carries it in the fragment) and opens a short session
// grant; the controller resolves the tenant by hand from what the code points at.
// The throttle is only a flood ceiling, generous because a whole classroom sits
// behind one address: guessing codes is stopped by counting failures
// (SelfAssessmentCodeAttempts).
Route::middleware(['throttle:self-assessment-public', KeepOutOfCaches::class])->group(function () {
    Route::get('auto', [PublicSelfAssessmentController::class, 'enter'])->name('self-assessments.public.enter');
    Route::post('auto', [PublicSelfAssessmentController::class, 'open'])->name('self-assessments.public.open');
    Route::get('auto/responder', [PublicSelfAssessmentController::class, 'form'])->name('self-assessments.public.form');
    Route::post('auto/responder', [PublicSelfAssessmentController::class, 'submit'])->name('self-assessments.public.submit');
    Route::post('auto/terminar', [PublicSelfAssessmentController::class, 'leave'])->name('self-assessments.public.leave');
    Route::get('auto/entregue', [PublicSelfAssessmentController::class, 'done'])->name('self-assessments.public.done');

    // Signed links handed out before the cards: they open only while no card was
    // ever made for that student and nothing was answered, and then only lead to
    // the same grant and form as a code. The POST saves nothing: it answers a page
    // left open from before.
    Route::middleware('signed')->group(function () {
        Route::get('auto/{classUlid}/{periodUlid}/{enrollmentUlid}', [PublicSelfAssessmentController::class, 'edit'])
            ->name('self-assessments.public.edit');
        Route::post('auto/{classUlid}/{periodUlid}/{enrollmentUlid}', [PublicSelfAssessmentController::class, 'store'])
            ->name('self-assessments.public.store');
    });
});

// An invitation into an institutional organization (Fatia 3): no `auth`, no
// `organization` — reached by a guest as often as by someone already signed
// in, and the token itself (looked up by hash, never by a guessable id) is
// the access control, the same shape password-reset tokens already use. Not
// `signed`: this is not a Laravel-signed URL, it is this app's own
// single-use, expirable, hash-stored token.
Route::middleware('throttle:60,1')->get('invitations/{token}', [InvitationAcceptanceController::class, 'show'])
    ->name('invitations.show');

// O convite de partilha de um material a quem ainda não tem conta (docs/partilha-de-materiais-entre-contas.md,
// «Convites a quem não tem conta»): sem `auth` nem `organization`, como o de cima — o token, procurado pelo
// hash, com validade, é o controlo de acesso, e não aceita nada sozinho (a partilha só aparece na conta
// criada e confirmada com o mesmo endereço). A ligação do email valida o token, guarda só o hash na sessão e
// redireciona para `partilhas/convite`, sem token: a página e a recusa (com o pedido para não voltar a
// receber convites) leem o hash da sessão. Cada limite tem o seu prefixo: sem ele, partilharia o contador
// de quem não tem sessão (o IP) com as outras rotas públicas.
Route::middleware('throttle:60,1,material-share-invitation')->group(function () {
    Route::get('partilhas/convite', [MaterialShareInvitationController::class, 'show'])->name('material-sharing.invitation.current');
    Route::get('partilhas/convite/{token}', [MaterialShareInvitationController::class, 'open'])->name('material-sharing.invitation.show');
});
Route::middleware('throttle:6,1,material-share-invitation-decline')->post('partilhas/convite/recusar', [MaterialShareInvitationController::class, 'decline'])
    ->name('material-sharing.invitation.decline');

// Teacher-facing area. Everything here reads tenant-owned data, so an
// organization must be resolved before the request reaches a controller.
Route::middleware(['auth', 'verified', 'organization'])->group(function () {
    Route::get('dashboard', DashboardController::class)
        ->middleware([AskTeachingLevelsOnFirstAccess::class, EnterTeachingContext::class])
        ->name('dashboard');

    // A pergunta do primeiro acesso, só para contas novas com a disponibilização ligada.
    Route::get('primeiro-acesso/niveis', [FirstAccessController::class, 'show'])->name('first-access.teaching-levels');
    Route::post('primeiro-acesso/niveis', [FirstAccessController::class, 'store'])->name('first-access.teaching-levels.store');
    Route::post('primeiro-acesso/niveis/depois', [FirstAccessController::class, 'skip'])->name('first-access.teaching-levels.skip');
    Route::get('primeiro-acesso/onde-comecar', TeachingStartController::class)->name('teaching-levels.start');

    // Ativação autónoma do ensino superior (conta pessoal, fase experimental).
    Route::get('ensino-superior/ativar', [HigherEducationActivationController::class, 'show'])->name('higher-education.activation');
    Route::post('ensino-superior/ativar', [HigherEducationActivationController::class, 'store'])
        ->middleware('throttle:10,1,he-activate')->name('higher-education.activation.store');

    // Adesão a uma área experimental: o pedido (`request`) ou a ativação (`self_service`); com `off` dá 404.
    // Fora do portão `module:`: é por aqui que se chega à área.
    Route::get('areas-experimentais/{area}', [ExperimentalAreaRequestController::class, 'show'])->name('experimental-areas.request.show');
    Route::post('areas-experimentais/{area}/pedido', [ExperimentalAreaRequestController::class, 'store'])
        ->middleware('throttle:10,1,experimental-area-request')->name('experimental-areas.request');
    // Ativação pelo próprio (só com a área em `self_service`): aceitar as condições e ativar.
    Route::post('areas-experimentais/{area}/ativar', [ExperimentalAreaRequestController::class, 'activate'])
        ->middleware('throttle:10,1,experimental-area-activate')->name('experimental-areas.activate');
    // O professor retira o próprio pedido pendente (confirmação simples no ecrã).
    Route::delete('areas-experimentais/{area}/pedido', [ExperimentalAreaRequestController::class, 'destroy'])
        ->middleware('throttle:10,1,experimental-area-withdraw')->name('experimental-areas.request.withdraw');

    // Sala de Aula (Fase 1, experimental): o ecrã projetado da aula. Com a flag
    // `lapis.classroom.enabled` desligada todas respondem 404 (middleware `classroom`,
    // antes dos bindings e da validação). As preferências e os itens são da PESSOA, não da
    // organização (opção C): pedidos JSON com fetch, no grupo `web` (CSRF).
    Route::middleware('classroom')->group(function () {
        Route::get('sala-de-aula', [ClassroomController::class, 'index'])->name('classroom.index');
        Route::middleware('classroom-scope')->group(function () {
            Route::put('sala-de-aula/preferencias', [ClassroomSettingsController::class, 'update'])->name('classroom.settings.update');
            Route::post('sala-de-aula/itens', [ClassroomItemController::class, 'store'])->name('classroom.items.store');
            Route::put('sala-de-aula/itens/{classroomItem}', [ClassroomItemController::class, 'update'])->name('classroom.items.update');
            Route::delete('sala-de-aula/itens/{classroomItem}', [ClassroomItemController::class, 'destroy'])->name('classroom.items.destroy');
        });
    });

    // The "Primeiros passos" card's own state (A1a, Onboarding & Help) — see
    // OnboardingController. POST to hide it, DELETE to bring it back, same
    // request/cancel shape as settings/account-closure.
    // Fechar o aviso de que a Política de Privacidade mudou. Informativo: não
    // regista aceitação e não bloqueia nada — ver PrivacyNoticeController.
    Route::post('avisos/privacidade', [PrivacyNoticeController::class, 'dismiss'])->name('privacy-notice.dismiss');

    Route::post('dashboard/onboarding-dismissal', [OnboardingController::class, 'dismiss'])->name('onboarding.dismiss');
    Route::delete('dashboard/onboarding-dismissal', [OnboardingController::class, 'restore'])->name('onboarding.restore');
    // O cartão do Ensino Superior no Painel: «Também leciono no básico ou secundário» (só na sessão).
    Route::post('dashboard/higher-education-entry-dismissal', [DashboardController::class, 'dismissHigherEducationEntry'])->middleware('throttle:20,1,he-entry-dismiss')->name('dashboard.higher-education-entry.dismiss');

    // Which organization the session is acting for (Fatia 2). The membership
    // check lives in the controller, not a route param binding — a stranger's
    // ulid must 403, never a clean 404 that confirms it exists.
    Route::post('organizations/switch', [OrganizationController::class, 'switch'])->name('organizations.switch');
    Route::post('academic-years/{academic_year}/select', [AcademicYearContextController::class, 'select'])
        ->name('academic-years.select');
    Route::post('academic-years/contexto/escola', [AcademicYearContextController::class, 'leaveHigherEducation'])
        ->name('academic-years.leave-higher-education');

    // Audit trail (§22.4), two readings of the same immutable audit_events.
    // «Minha atividade» — only what the user themself did; every plan, no
    // module key (a platform property, like the personal data export).
    Route::get('activity', [ActivityController::class, 'index'])->name('activity.index');
    // «Auditoria da organização» — Institucional-only capability: the
    // visibility scoping inside AuditEvent (owner sees all, member sees only
    // their own) is a layer on top of this gate, not a substitute for it.
    Route::get('activity/organization', [ActivityController::class, 'organization'])
        ->middleware('module:audit_log')
        ->name('activity.organization');

    // Academic years are the temporal foundation (§9). Reached from the header
    // year selector, not the sidebar — the year is a context, not a menu item.
    Route::get('academic-years', [AcademicYearController::class, 'index'])->name('academic-years.index');
    Route::get('academic-years/create', [AcademicYearController::class, 'create'])->name('academic-years.create');
    // «Preparar o ano letivo»: reutilizar perfis de outros anos. Opcional, sem passos.
    Route::get('academic-years/{academic_year}/prepare', [AcademicYearPrepareController::class, 'show'])->middleware('school-year')
        ->middleware('module:assessment_profiles')->name('academic-years.prepare');
    Route::post('academic-years/{academic_year}/prepare', [AcademicYearPrepareController::class, 'store'])->middleware('school-year')
        ->middleware('module:assessment_profiles')->name('academic-years.prepare.store');
    Route::post('academic-years', [AcademicYearController::class, 'store'])->name('academic-years.store');
    Route::get('academic-years/{academic_year}/edit', [AcademicYearController::class, 'edit'])->middleware('school-year')->name('academic-years.edit');
    Route::put('academic-years/{academic_year}', [AcademicYearController::class, 'update'])->middleware('school-year')->name('academic-years.update');
    Route::delete('academic-years/{academic_year}', [AcademicYearController::class, 'destroy'])->middleware('school-year')->name('academic-years.destroy');

    // AS EXCEÇÕES LETIVAS DO ANO — feriados, interrupções letivas e dias não
    // letivos, uma de cada vez.
    //
    // ANINHADAS NO ANO, E NÃO SOLTAS: uma exceção não existe fora de um ano
    // letivo, e é o ano que responde pela autorização (a mesma
    // AcademicYearPolicy dos períodos, aplicada no controlador). Os dois
    // parâmetros ligam-se pelo `ulid`, que é o `getRouteKeyName()` dos dois
    // modelos e a convenção de todos os endereços deste projeto.
    //
    // E NÃO HÁ AQUI `index`, `create`, `edit` NEM `show`: as três ações escrevem
    // e respondem com `back()` para a página onde o professor está — «Editar ano
    // letivo», que é a única que as lista e a única que as mostra num
    // formulário. Um endereço próprio para as ver seria uma segunda página a
    // dizer o que a primeira já diz.
    // Pré-visualização do impacto nas aulas já existentes (só leitura, JSON).
    // `impact` é um segmento literal num POST: não colide com
    // `exceptions/{exception}`, que só responde a PUT e DELETE. Com throttle,
    // como as outras pré-visualizações: simula a retirada das aulas vazias da
    // organização inteira numa transação revertida, e não guarda nada.
    Route::post('academic-years/{academic_year}/exceptions/impact', [AcademicCalendarExceptionController::class, 'impact'])->middleware('school-year')
        ->middleware('throttle:30,1')
        ->name('academic-years.exceptions.impact');
    Route::post('academic-years/{academic_year}/exceptions', [AcademicCalendarExceptionController::class, 'store'])->middleware('school-year')
        ->name('academic-years.exceptions.store');
    Route::put('academic-years/{academic_year}/exceptions/{exception}', [AcademicCalendarExceptionController::class, 'update'])->middleware('school-year')
        ->name('academic-years.exceptions.update');
    Route::delete('academic-years/{academic_year}/exceptions/{exception}', [AcademicCalendarExceptionController::class, 'destroy'])->middleware('school-year')
        ->name('academic-years.exceptions.destroy');

    // «Sugerir feriados nacionais» (§17) — os feriados oficiais do país DESTE ano
    // letivo (`country_code`, §16), propostos linha a linha.
    //
    // AO LADO DAS EXCEÇÕES E NÃO DENTRO DO CALENDÁRIO, porque é isso que isto é:
    // uma segunda porta para escrever a MESMA `academic_calendar_exceptions`, no
    // mesmo ecrã, sob a mesma AcademicYearPolicy. Não é uma capacidade nova e não
    // ganha uma entitlement própria — quem pode escrever um feriado à mão pode
    // aceitar um sugerido, e quem não pode não pode nenhum dos dois.
    //
    // O GET DEVOLVE JSON e não uma página: é o conteúdo de um diálogo que abre
    // dentro de «Editar ano letivo», e não um endereço onde alguém aterre. A mesma
    // forma de `reports.context` e de `lessons.previous-summary`. E não escreve
    // nada — só o POST escreve, e volta a verificar tudo quando o faz.
    Route::get('academic-years/{academic_year}/holiday-suggestions', [NationalHolidaySuggestionController::class, 'index'])->middleware('school-year')
        ->name('academic-years.holiday-suggestions.index');
    Route::post('academic-years/{academic_year}/holiday-suggestions', [NationalHolidaySuggestionController::class, 'store'])->middleware('school-year')
        ->name('academic-years.holiday-suggestions.store');

    // «Calendário do Ano Letivo» (Fase 5.2) — the year's own structure and its
    // avaliações read together, in two views. Both are GET-only readings of
    // AcademicPeriod and Instrument.applied_on; the calendar owns no table.
    //
    // The Mês view keeps the /calendar address the navigation placeholder
    // answered at until now, so a bookmark made before the real page existed
    // still lands on it. Both views are addressable in their own right — the
    // Ano view is a URL and not a toggle inside the other, so the back button
    // and a bookmark both work on it.
    //
    // Gated by module:calendar, the entitlement this menu entry has carried
    // since long before there was a page behind it — no new capability is
    // invented for a reading of data the teacher can already reach.
    //
    // «Acontecimentos» (Fase 5.3) — a reunião, a atividade, a visita de estudo
    // e o «outro»: as únicas coisas datadas que não têm casa em mais lado
    // nenhum da aplicação. São o primeiro — e único — sítio onde o calendário
    // escreve, e por isso vivem noutro controlador: o das duas vistas acima é
    // uma leitura e não recusa nada durante uma sessão de suporte, justamente
    // porque olhar não muda nada. Estas três recusam.
    //
    // Não há vista própria: as três respondem com um `back()` para a vista de
    // Mês ou de Ano em que o professor estava, que é onde o resultado se vê.
    Route::middleware(['module:calendar', 'usage:calendar'])->group(function () {
        Route::get('calendar', [AcademicYearCalendarController::class, 'index'])->name('calendar.index');
        Route::get('calendar/ano', [AcademicYearCalendarController::class, 'year'])->name('calendar.year');

        Route::post('calendar/acontecimentos', [CalendarEventController::class, 'store'])
            ->name('calendar.events.store');
        Route::put('calendar/acontecimentos/{calendarEvent}', [CalendarEventController::class, 'update'])
            ->name('calendar.events.update');
        Route::delete('calendar/acontecimentos/{calendarEvent}', [CalendarEventController::class, 'destroy'])
            ->name('calendar.events.destroy');

        // «Importar o calendário da escola» (Fase 5.6) — o .xlsx que o
        // agrupamento publica, lido para a estrutura DESTE ano letivo.
        //
        // Os mesmos três passos, com os mesmos nomes, que timetable-imports.*:
        // escolher (GET create), rever (POST store, que não escreve nada) e
        // confirmar (POST confirm, a única que escreve).
        //
        // `module:calendar_import`, E JÁ NÃO `module:calendar`. Enquanto o
        // calendário inteiro era Pro, importá-lo era «parte de ter o
        // calendário» e não precisava de chave própria. Agora que a Matriz
        // Mestre §2 devolve ao Base o calendário mensal/anual e os
        // acontecimentos, a importação é a única linha dessa tabela que
        // continua marcada só para Pro e Institucional — «Importação avançada
        // de calendário» — e tem a chave que a §17 já lhe dava. O grupo fica
        // aninhado no de `module:calendar`: importar exige as duas, porque
        // importar um calendário para uma organização que não pode ter
        // calendário nenhum não significaria nada.
        //
        // Alcançado a partir da própria página do Calendário e NÃO de uma entrada
        // de menu própria (§24): quem importa um calendário está a olhar para o
        // calendário quando decide fazê-lo.
        Route::middleware(['module:calendar_import', 'usage:import_export'])->group(function () {
            Route::get('academic-calendar-imports/create', [AcademicCalendarImportController::class, 'create'])
                ->name('academic-calendar-imports.create');
            Route::post('academic-calendar-imports', [AcademicCalendarImportController::class, 'store'])
                ->name('academic-calendar-imports.store');
            Route::post('academic-calendar-imports/confirm', [AcademicCalendarImportController::class, 'confirm'])
                ->name('academic-calendar-imports.confirm');
        });
    });

    // Subjects — the teacher's disciplines. Managed from the header subject
    // selector, like academic years.
    Route::get('subjects', [SubjectController::class, 'index'])->name('subjects.index');
    Route::post('subjects', [SubjectController::class, 'store'])->name('subjects.store');
    Route::put('subjects/{subject}', [SubjectController::class, 'update'])->name('subjects.update');
    Route::delete('subjects/{subject}', [SubjectController::class, 'destroy'])->name('subjects.destroy');

    // Assessment profiles — a sidebar module (gated by the assessment_profiles
    // module). Activation freezes the draft into an immutable version.
    Route::get('assessment-profiles', [AssessmentProfileController::class, 'index'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.index');
    Route::get('assessment-profiles/create', [AssessmentProfileController::class, 'create'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.create');
    Route::post('assessment-profiles', [AssessmentProfileController::class, 'store'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.store');
    Route::post('scales', [ScaleController::class, 'store'])
        ->middleware('module:assessment_profiles')->name('scales.store');
    Route::post('scales/{scale}/mencoes', [ScaleMentionsController::class, 'store'])
        ->middleware('module:assessment_profiles')->name('scales.mentions.store');
    Route::get('assessment-profiles/{assessment_profile}/edit', [AssessmentProfileController::class, 'edit'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.edit');
    Route::get('assessment-profiles/{assessment_profile}/reuse', [AssessmentProfileController::class, 'reuseForm'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.reuse-form');
    Route::post('assessment-profiles/{assessment_profile}/reuse/preview', [AssessmentProfileController::class, 'reusePreview'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.reuse-preview');
    Route::post('assessment-profiles/{assessment_profile}/reuse/confirm', [AssessmentProfileController::class, 'reuseConfirm'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.reuse-confirm');
    Route::put('assessment-profiles/{assessment_profile}', [AssessmentProfileController::class, 'update'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.update');
    Route::post('assessment-profiles/{assessment_profile}/activate', [AssessmentProfileController::class, 'activate'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.activate');
    Route::delete('assessment-profiles/{assessment_profile}', [AssessmentProfileController::class, 'destroy'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.destroy');
    Route::post('assessment-profiles/{assessment_profile}/archive', [AssessmentProfileController::class, 'archive'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.archive');
    Route::post('assessment-profiles/{assessment_profile}/restore', [AssessmentProfileController::class, 'restore'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.restore');
    Route::post('assessment-profiles/{assessment_profile}/versions/archive', [AssessmentProfileVersionController::class, 'archiveVersion'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.versions.archive');
    Route::post('assessment-profiles/{assessment_profile}/versions/{version}/restore', [AssessmentProfileVersionController::class, 'restoreVersion'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.versions.restore');
    Route::get('assessment-profiles/{assessment_profile}/versions', [AssessmentProfileVersionController::class, 'index'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.versions');
    Route::get('assessment-profiles/{assessment_profile}/versions/compare', [AssessmentProfileVersionController::class, 'compare'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.versions.compare');
    Route::delete('assessment-profiles/{assessment_profile}/draft', [AssessmentProfileVersionController::class, 'discard'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.draft.discard');
    Route::get('assessment-profiles/{assessment_profile}/duplicate', [AssessmentProfileVersionController::class, 'createDuplicate'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.duplicates.create');
    Route::post('assessment-profiles/{assessment_profile}/duplicate', [AssessmentProfileVersionController::class, 'storeDuplicate'])
        ->middleware('module:assessment_profiles')->name('assessment-profiles.duplicates.store');

    // Classes — the teacher's own turmas (gated by the classes module). Students
    // are enrolled from the class detail page.
    Route::middleware(['module:institution_admin', 'school-class'])->group(function () {
        // Must precede `classes/{class}` so "reassignment" is not consumed as a class ULID.
        Route::get('classes/reassignment', [ClassReassignmentController::class, 'index'])->name('classes.reassignment.index');
        Route::post('classes/reassignment/{class}/assign', [ClassReassignmentController::class, 'assign'])->name('classes.reassignment.assign');

        // Substituições de docentes e passagem de titularidade (product-direction §2.7): do
        // responsável da organização, que aqui gere quem leciona sem abrir as turmas dos
        // colegas. Também antes de `classes/{class}`, pela mesma razão. A última rota é da
        // própria pessoa: sair da substituição em que está.
        Route::get('classes/substitutions', [ClassSubstitutionController::class, 'index'])->name('classes.substitutions.index');
        Route::get('classes/substitutions/{class}', [ClassSubstitutionController::class, 'show'])->name('classes.substitutions.show');
        Route::post('classes/substitutions/{class}', [ClassSubstitutionController::class, 'store'])->name('classes.substitutions.store');
        Route::post('classes/substitutions/{class}/transfer', [ClassSubstitutionController::class, 'transfer'])->name('classes.substitutions.transfer');
        Route::put('classes/substitutions/{class}/{substitution}', [ClassSubstitutionController::class, 'update'])->name('classes.substitutions.update');
        Route::delete('classes/substitutions/{class}/{substitution}', [ClassSubstitutionController::class, 'destroy'])->name('classes.substitutions.destroy');
        Route::delete('classes/{class}/substitution', [ClassSubstitutionController::class, 'withdraw'])->name('classes.substitution.withdraw');
    });

    // "Configurar horários" — the front door onto BOTH ways a teacher sets up
    // a turma's schedule (PDF import, or by hand on the turma's own page).
    // Reached from Turmas' own header before either path is chosen. Must be
    // registered before `classes/{class}` (module:classes, right below), or
    // "schedule-setup" would be swallowed as an (invalid) class ulid — the
    // same instruments/create vs instruments/{instrument} pitfall, here
    // crossing a module boundary instead of sitting inside one group, hence
    // its own block rather than living inside the module:lessons group
    // below. Gated by module:lessons like the timetable-imports.* routes it
    // links to, not by module:classes: a base-plan teacher without the
    // lessons entitlement has nothing to configure here.
    Route::middleware(['module:lessons', 'usage:lessons'])->group(function () {
        Route::get('classes/schedule-setup', [ClassController::class, 'scheduleSetup'])->name('classes.schedule-setup');
    });

    // A TURMA DE DEMONSTRAÇÃO (dados fictícios). Só lê um ficheiro gerado pelo motor
    // real (`lapis:demo:build`): nenhuma consulta a dados pedagógicos, nenhuma escrita.
    // De propósito SEM `usage:*`: abrir a demonstração não recolhe dados de utilização.
    // Fica do lado das turmas da escola: `module:classes` e `school-class`, como o grupo
    // das turmas logo abaixo, para a demonstração nunca aparecer na área do superior.
    // `demo-class` primeiro: com `lapis.demo_class_enabled` desligada (o defeito), 404.
    Route::middleware(['demo-class', 'module:classes', 'school-class'])->prefix('demonstracao')->name('demo.')->group(function () {
        Route::get('/', [DemoClassController::class, 'index'])->name('index');
        Route::get('pauta', [DemoClassController::class, 'sheet'])->name('sheet');
        Route::get('dominios', [DemoClassController::class, 'domains'])->name('domains');
        Route::get('avaliacao', [DemoClassController::class, 'assessment'])->name('assessment');
        Route::get('evolucao', [DemoClassController::class, 'progress'])->name('progress');
        Route::get('reuniao', [DemoClassController::class, 'meeting'])->name('meeting');
        // «Usar este perfil como ponto de partida» (D13): a ÚNICA escrita da demonstração,
        // só com confirmação explícita. Cria um perfil real em rascunho, por isso exige o
        // mesmo módulo que a criação de perfis; a Policy está no Form Request.
        Route::post('perfil', [DemoProfileController::class, 'store'])
            ->middleware('module:assessment_profiles')->name('profile.store');
        // O recálculo livre (D-C3): em memória, sobre o cenário fictício, sem guardar nada.
        // Limite próprio, por utilizador (`demo-recalculation`, AppServiceProvider).
        Route::post('recalcular', DemoRecalculationController::class)
            ->middleware('throttle:demo-recalculation')
            ->name('recalculate');
    });

    Route::middleware(['module:classes', 'usage:classes', 'school-class'])->group(function () {
        Route::get('classes', [ClassController::class, 'index'])->name('classes.index');
        Route::get('classes/create', [ClassController::class, 'create'])->name('classes.create');
        // Antes de `classes/{class}`, pela mesma razão de `classes/schedule-setup`
        // e `classes/create` acima: senão «archived» seria engolido como ulid.
        Route::get('classes/archived', [ClassController::class, 'archived'])->name('classes.archived');
        Route::post('classes', [ClassController::class, 'store'])->name('classes.store');
        Route::get('classes/{class}', [ClassController::class, 'show'])->name('classes.show');
        Route::get('classes/{class}/edit', [ClassController::class, 'edit'])->name('classes.edit');
        Route::put('classes/{class}', [ClassController::class, 'update'])->name('classes.update');
        Route::post('classes/{class}/activate', [ClassController::class, 'activate'])->name('classes.activate');
        Route::post('classes/{class}/archive', [ClassController::class, 'archive'])->name('classes.archive');
        Route::delete('classes/{class}/archive', [ClassController::class, 'restore'])->name('classes.restore');
        Route::put('classes/{class}/profile', [ClassController::class, 'updateProfile'])->name('classes.profile.update');
        // O que falta a uma turma sem perfil e como se resolve (F1): só leitura,
        // para as faixas «sem perfil» e a faixa de regresso.
        Route::get('classes/{class}/profile-requirement', [ClassProfileRequirementController::class, 'show'])->name('classes.profile-requirement');
        Route::delete('classes/{class}', [ClassController::class, 'destroy'])->name('classes.destroy');

        // Profile migration (§10.2, A4): required when a class with results changes
        // version — preview the impact, then confirm with a reason.
        Route::get('classes/{class}/profile-migration', [ClassProfileMigrationController::class, 'create'])->name('classes.profile-migration.create');
        Route::post('classes/{class}/profile-migration', [ClassProfileMigrationController::class, 'store'])->name('classes.profile-migration.store');

        // Reassociar os elementos da turma aos domínios do perfil atual (9.6): impacto
        // nas propostas abertas, depois confirmar com um motivo.
        Route::get('classes/{class}/domain-reassociation', [ClassDomainReassociationController::class, 'create'])->name('classes.domain-reassociation.create');
        Route::post('classes/{class}/domain-reassociation', [ClassDomainReassociationController::class, 'store'])->name('classes.domain-reassociation.store');

        Route::post('classes/{class}/students', [EnrollmentController::class, 'store'])->name('classes.students.store');
        // «Já existe um aluno parecido?»: os candidatos ao nome que se vai inscrever. POST, para
        // o nome do aluno nunca ir no URL.
        Route::post('classes/{class}/possible-students', [EnrollmentController::class, 'possibleStudents'])
            ->middleware('throttle:60,1')
            ->name('classes.possible-students');
        // Inscrever um aluno que já existe (de uma turma do professor, que ele acompanha ou, numa
        // conta pessoal, da conta), sem o criar de novo — em qualquer turma, apoio ou não.
        // Antes de `classes/{class}/students/{enrollment}` não é preciso — o
        // segmento é outro —, mas fica ao lado do fluxo manual de propósito.
        Route::get('classes/{class}/existing-students', [SupportClassStudentController::class, 'search'])
            ->middleware('throttle:60,1')
            ->name('classes.existing-students.search');
        Route::post('classes/{class}/existing-students', [SupportClassStudentController::class, 'store'])->name('classes.existing-students.store');
        // Turma normal, sem alunos: trazer alunos de uma turma anterior do professor
        // (o mesmo aluno, uma inscrição nova). Nada da turma de origem é copiado.
        Route::get('classes/{class}/previous-classes/{source}/students', [PreviousClassStudentController::class, 'index'])
            ->middleware('throttle:60,1')
            ->name('classes.previous-students.index');
        Route::post('classes/{class}/previous-students', [PreviousClassStudentController::class, 'store'])->name('classes.previous-students.store');
        Route::put('classes/{class}/students/{enrollment}', [EnrollmentController::class, 'update'])->name('classes.students.update');
        // The school's own identifiers, saved as the teacher has them: a column.
        Route::put('classes/{class}/process-numbers', [EnrollmentController::class, 'updateProcessNumbers'])->name('classes.process-numbers.update');
        Route::delete('classes/{class}/students/{enrollment}', [EnrollmentController::class, 'destroy'])->name('classes.students.destroy');
        // E09 — as duas autorizações excecionais sobre um aluno que já não
        // frequenta a turma. Mesma porta (`grantEnrollmentExceptions`) para as três.
        Route::post('classes/{class}/students/{enrollment}/late-assessment', [EnrollmentExceptionController::class, 'authorizeLateAssessment'])->name('classes.students.late-assessment.store');
        Route::delete('classes/{class}/students/{enrollment}/late-assessment', [EnrollmentExceptionController::class, 'revokeLateAssessment'])->name('classes.students.late-assessment.destroy');
        Route::post('classes/{class}/students/{enrollment}/reactivation', [EnrollmentExceptionController::class, 'reactivate'])->name('classes.students.reactivation.store');
        // A data em que saiu: um facto que prova que um elemento é anterior à saída. Mesma porta.
        Route::put('classes/{class}/students/{enrollment}/exit-date', [EnrollmentExceptionController::class, 'recordExitDate'])->name('classes.students.exit-date.update');
        // The photo is its own request: an upload and a data edit fail
        // differently, and one must not discard the other.
        Route::post('classes/{class}/students/{enrollment}/photo', [StudentPhotoController::class, 'update'])->name('classes.students.photo.update');
        Route::delete('classes/{class}/students/{enrollment}/photo', [StudentPhotoController::class, 'destroy'])->name('classes.students.photo.destroy');

        // CARACTERIZAÇÃO PEDAGÓGICA — dentro da turma, a seguir à lista de
        // alunos, sem menu lateral próprio. Autorizada pela policy da turma
        // (`view` para ler, `update` para escrever): uma caracterização não é
        // uma coisa que se possa ter permissão para ver independentemente da
        // turma que descreve.
        // «Enquanto esteve ausente» (E15-5): o que outros professores registaram na turma
        // entre duas datas. Só leitura; quem a leciona sem ser observador.
        Route::get('classes/{class}/trabalho-de-outros', [ClassOthersWorkController::class, 'show'])
            ->name('classes.others-work.show');
        Route::get('classes/{class}/characterisation', [ClassCharacterisationController::class, 'show'])
            ->middleware('usage:characterisation')
            ->name('classes.characterisation.show');
        Route::put('classes/{class}/characterisation', [ClassCharacterisationController::class, 'update'])
            ->middleware('usage:characterisation')
            ->name('classes.characterisation.update');
        Route::put('classes/{class}/students/{enrollment}/characterisation', [ClassCharacterisationController::class, 'updateStudent'])
            ->middleware('usage:characterisation')
            ->name('classes.characterisation.student.update');
        // Uma medida registada à mão a partir deste cartão — escreve a mesma
        // Intervention estruturada que Estratégias e Medidas lê, através da
        // mesma ação CreateIntervention que a importação e o
        // InterventionController já usam. Ver
        // ClassCharacterisationController::storeMeasure().
        Route::post('classes/{class}/students/{enrollment}/characterisation/measures', [ClassCharacterisationController::class, 'storeMeasure'])
            ->middleware('usage:characterisation')
            ->name('classes.characterisation.measures.store');
        // Dois pedidos, e o primeiro não sabe escrever: `preview` lê o ficheiro
        // no pedido que o trouxe e esquece-o; `store` só aceita decisões
        // explícitas, revalidadas contra a turma. Não há token nem pasta
        // temporária porque não há nada estagiado para lá apontar.
        // Com throttle, como a pesquisa de alunos aqui ao lado: aceita um
        // ficheiro de 5 MB e analisa até 500×40 células por pedido, e não
        // guarda nada — não há nada a ganhar em repeti-lo depressa.
        Route::post('classes/{class}/characterisation-imports/preview', [CharacterisationImportController::class, 'preview'])
            ->middleware('throttle:30,1')
            ->middleware('usage:characterisation')
            ->name('classes.characterisation-imports.preview');
        Route::post('classes/{class}/characterisation-imports', [CharacterisationImportController::class, 'store'])
            ->middleware('usage:characterisation')
            ->name('classes.characterisation-imports.store');

        // CADERNO DA TURMA — registos privados do professor sobre a turma,
        // dentro da turma e sem menu próprio. A turma autoriza-se pela policy
        // da turma; cada registo pela autoria (404 para qualquer outro, mesmo
        // colega da mesma turma). `scopeBindings()`: um registo só resolve
        // dentro da turma a que pertence.
        Route::get('classes/{class}/notebook', [ClassNotebookController::class, 'index'])
            ->middleware('usage:class_notebook')
            ->name('classes.notebook.index');
        Route::post('classes/{class}/notebook', [ClassNotebookController::class, 'store'])
            ->middleware('usage:class_notebook')
            ->name('classes.notebook.store');
        Route::scopeBindings()->group(function () {
            Route::put('classes/{class}/notebook/{notebookEntry}', [ClassNotebookController::class, 'update'])
                ->middleware('usage:class_notebook')
                ->name('classes.notebook.update');
            Route::patch('classes/{class}/notebook/{notebookEntry}/pin', [ClassNotebookController::class, 'pin'])
                ->middleware('usage:class_notebook')
                ->name('classes.notebook.pin');
            Route::delete('classes/{class}/notebook/{notebookEntry}', [ClassNotebookController::class, 'destroy'])
                ->middleware('usage:class_notebook')
                ->name('classes.notebook.destroy');
        });

        Route::post('classes/{class}/roster-imports', [RosterImportController::class, 'store'])
            ->middleware('usage:import_export')
            ->name('classes.roster-imports.store');
        Route::post('classes/{class}/photos', [ClassPhotoImportController::class, 'store'])
            ->middleware('usage:import_export')
            ->name('classes.photos.store');
        Route::post('classes/{class}/roster-imports/{token}/photos', [RosterImportController::class, 'attachPhotos'])
            ->where('token', '[0-9a-fA-F-]{36}')
            ->middleware('usage:import_export')
            ->name('classes.roster-imports.attach-photos');
        // Constrained to the shape RosterImportTempStorage::newToken() actually
        // generates (a UUID) — never a bare string, so a token can never itself
        // carry a path segment like ".." into the temp-folder path it builds.
        Route::post('classes/{class}/roster-imports/{token}/confirm', [RosterImportController::class, 'confirm'])
            ->where('token', '[0-9a-fA-F-]{36}')
            ->middleware('usage:import_export')
            ->name('classes.roster-imports.confirm');
        Route::get('classes/{class}/roster-imports/{token}/photos/{index}', [RosterImportController::class, 'previewPhoto'])
            ->where(['token' => '[0-9a-fA-F-]{36}', 'index' => '[0-9]+'])
            ->middleware('usage:import_export')
            ->name('classes.roster-imports.preview-photo');
        // A SAÍDA DA PRÉ-VISUALIZAÇÃO — o «Escolher outro ficheiro» que só a
        // importação do horário tinha. DELETE porque desiste mesmo de alguma
        // coisa: a pasta temporária deste token, com as fotografias dos alunos
        // lá dentro, deixa de existir no próprio pedido em vez de ficar à
        // espera do prune agendado.
        // A revisão da importação (lista de alunos e correção de fotografias) num endereço GET:
        // o POST guarda a pré-visualização e redireciona para aqui (N7, 25/12/2026).
        Route::get('classes/{class}/roster-imports/{token}', [RosterImportController::class, 'show'])
            ->where('token', '[0-9a-fA-F-]{36}')
            ->middleware('usage:import_export')
            ->name('classes.roster-imports.show');
        Route::delete('classes/{class}/roster-imports/{token}', [RosterImportController::class, 'discard'])
            ->where('token', '[0-9a-fA-F-]{36}')
            ->middleware('usage:import_export')
            ->name('classes.roster-imports.discard');

        Route::get('students/{student}/photo', [StudentPhotoController::class, 'show'])->name('students.photo');

        // Frequência da disciplina e resultados externos — módulo `classes`,
        // não `lessons`: é avaliação (quem entra nos denominadores, quem tem
        // uma classificação obtida fora do sistema), nunca o horário.
        Route::post('classes/{class}/participations', [SubjectParticipationController::class, 'store'])->name('classes.participations.store');
        Route::post('classes/{class}/participations/reactivations', [SubjectParticipationController::class, 'reactivate'])->name('classes.participations.reactivate');
        Route::post('classes/{class}/external-results', [SubjectParticipationController::class, 'storeResult'])->name('classes.external-results.store');
        Route::delete('classes/{class}/external-results/{externalSubjectResult}', [SubjectParticipationController::class, 'destroyResult'])->name('classes.external-results.destroy');
    });

    // «Possíveis alunos duplicados» (docs/domain-model.md §10.25) — SEM `module:`: serve também
    // quem só usa Educação Especial e Inclusão e nunca abriu o diretório. Só quem pode unir
    // (StudentPolicy::merge); 404 a todos os outros. Os dois registos vão em `keep` e `absorb`
    // (ulids na query ou no corpo), nunca em segmentos de rota: os literais não competem com
    // nenhum curinga.
    Route::get('alunos-duplicados', [StudentMergeController::class, 'index'])->name('students.duplicates.index');
    Route::get('alunos-duplicados/rever', [StudentMergeController::class, 'review'])->name('students.duplicates.review');
    Route::post('alunos-duplicados/unir', [StudentMergeController::class, 'store'])->name('students.duplicates.merge')
        ->middleware('higher-education-conditions:students');
    Route::post('alunos-duplicados/regularizar', [StudentMergeController::class, 'regularize'])->name('students.duplicates.regularize')
        ->middleware('higher-education-conditions:students');
    Route::post('alunos-duplicados/diferentes', [StudentMergeController::class, 'distinct'])->name('students.duplicates.distinct');

    // «Alunos» — the directory. Its own module gate, `students`, which is the
    // one config/navigation.php has always declared for this entry and which
    // routes/app.php's placeholder route already enforced: the entitlement
    // existed long before there was a page behind it, and nothing about who may
    // reach /students changed with this slice.
    //
    // THE URL IS THE ONE THE PLACEHOLDER ANSWERED AT, so a bookmark made before
    // the page existed still lands on it. Only the route NAME moved, from
    // `students` to `students.index` — nothing referenced the old one, and the
    // dotted form is what every other real destination uses.
    Route::middleware(['module:students', 'usage:classes'])->group(function () {
        Route::get('students', [StudentDirectoryController::class, 'index'])->name('students.index');
        // Corrigir o nome a partir do painel: quem já o corrige pela turma ou pelo acompanhamento (StudentPolicy::renameFromDirectory).
        Route::get('students/{student}/identificacao', [StudentDirectoryController::class, 'editIdentification'])->name('students.identification.edit');
        Route::put('students/{student}/identificacao', [StudentDirectoryController::class, 'updateIdentification'])->name('students.identification.update');
    });

    // «Acompanhamento» (E13, incremento C) — a área própria do profissional que
    // acompanha alunos, com a sua chave de módulo `accompaniment`. A chave existe no
    // catálogo mas NÃO está em nenhum plano: acede-se por concessão à organização
    // (organization_module_overrides / capability_grants, ADR-0015). Cada rota que
    // leva um `{student}` ou um `{accompaniment}` está classificada em
    // tests/Feature/Accompaniment/AccompanimentRoutesAreClassifiedTest.
    //
    // Os literais antes dos curingas: um segmento solto seria tomado por um ulid.
    // `{student}` resolve pelo âmbito da organização e a política responde 404 a
    // quem não acompanha o aluno — nunca 403.
    // «Colaboração» (E14-1, decisão de 2026-12-12; §10.23): os pedidos de colaboração entre
    // profissionais, numa entrada própria e atrás da capacidade `collaboration` — já não da
    // área «Educação Especial e Inclusão». Recebidos e enviados, sem conversa livre: cada
    // gesto é uma transição com evento. Só as partes do pedido o leem
    // (CollaborationRequestPolicy, 404 a todos os outros); criar exige alcançar o aluno como
    // professor da turma (sem ser observador) ou — com a área EE/Inclusão — como quem o
    // acompanha hoje, e, numa instituição, a capacidade `collaboration_initiate`.
    // Classificadas em CollaborationRoutesAreClassifiedTest.
    Route::middleware(['module:collaboration'])->prefix('colaboracao')->name('collaboration.')->group(function () {
        Route::get('pedidos', [CollaborationRequestController::class, 'index'])->name('requests.index');
        Route::get('pedidos/novo', [CollaborationRequestController::class, 'pick'])->name('requests.pick');
        Route::get('alunos/{student}/pedidos/novo', [CollaborationRequestController::class, 'create'])->name('requests.create');
        Route::post('alunos/{student}/pedidos', [CollaborationRequestController::class, 'store'])->name('requests.store');
        Route::get('pedidos/{collaborationRequest}', [CollaborationRequestController::class, 'show'])->name('requests.show');
        Route::post('pedidos/{collaborationRequest}/eventos', [CollaborationRequestController::class, 'transition'])->name('requests.transition');
    });

    // Colaboração direta entre CONTAS PESSOAIS (docs/colaboracao-entre-contas-pessoais.md):
    // convites, relações, bloqueios, preferências e pedidos diretos. DESLIGADA POR CHAVE
    // (`lapis.personal_collaboration_enabled`): sem ela todas respondem 404. As capacidades
    // leem-se da conta PESSOAL de quem pede (`personal-collaboration`), não da organização em
    // que trabalha — por isso estas rotas não levam `module:`. Nenhuma leva um aluno, uma turma
    // nem nada de uma organização; os pedidos diretos não pertencem a nenhuma.
    Route::middleware(['personal-collaboration'])->prefix('colaboracao')->name('personal-collaboration.')->group(function () {
        Route::get('colegas', [PersonalCollaborationController::class, 'colleagues'])->name('colleagues');
        Route::post('colegas/convites', [PersonalCollaborationController::class, 'invite'])->name('invitations.store');
        // Procurar pelo nome (secção 16): 404 enquanto os textos legais que a descrevem não vigorarem.
        Route::post('colegas/pesquisa', [PersonalCollaborationController::class, 'search'])->name('search');
        Route::post('colegas/pesquisa/preferencia', [PersonalCollaborationController::class, 'discovery'])->name('search.discovery');
        Route::post('colegas/convites/pessoa', [PersonalCollaborationController::class, 'inviteFound'])->name('invitations.person');
        Route::post('colegas/convites/codigo', [PersonalCollaborationController::class, 'inviteByCode'])->name('invitations.code');
        Route::post('colegas/convites/resgatar', [PersonalCollaborationController::class, 'redeem'])->name('invitations.redeem');
        Route::post('colegas/convites/{invitation}/resposta', [PersonalCollaborationController::class, 'respond'])->name('invitations.respond');
        Route::post('colegas/convites/{invitation}/revogar', [PersonalCollaborationController::class, 'revoke'])->name('invitations.revoke');
        Route::post('colegas/preferencias', [PersonalCollaborationController::class, 'settings'])->name('settings');
        Route::post('colegas/bloqueios/{block}/retirar', [PersonalCollaborationController::class, 'unblock'])->name('blocks.destroy');
        Route::post('colegas/{relationship}/terminar', [PersonalCollaborationController::class, 'end'])->name('relationships.end');
        Route::post('colegas/{relationship}/bloquear', [PersonalCollaborationController::class, 'block'])->name('relationships.block');
        Route::get('diretos/novo', [PersonalCollaborationController::class, 'create'])->name('requests.create');
        Route::post('diretos', [PersonalCollaborationController::class, 'store'])->name('requests.store');
        Route::get('diretos/{directRequest}', [PersonalCollaborationController::class, 'show'])->name('requests.show');
        Route::post('diretos/{directRequest}/eventos', [PersonalCollaborationController::class, 'transition'])->name('requests.transition');
        // A denúncia abre um pedido de suporte só com metadados opacos (o tipo e o ULID). Os mesmos números
        // do suporte, mas com contador próprio (comum às duas denúncias): sem prefixo, partilharia o do
        // utilizador com `support.store` e as pesquisas, e podia dar 429 ao denunciar.
        Route::middleware('throttle:6,1,collaboration-report')->post('colegas/convites/{invitation}/denunciar', [PersonalCollaborationController::class, 'reportInvitation'])->name('invitations.report');
        Route::middleware('throttle:6,1,collaboration-report')->post('diretos/{directRequest}/denunciar', [PersonalCollaborationController::class, 'reportRequest'])->name('requests.report');
    });

    // Partilha de materiais pedagógicos entre contas (docs/partilha-de-materiais-entre-contas.md):
    // o que outros utilizadores do Lapispro partilharam comigo e o que eu partilhei. DESLIGADA POR
    // CHAVE (`material-sharing`: 404 com a chave desligada e numa sessão de suporte). Receber,
    // aceitar, copiar e retirar o que se partilhou: `collaboration` (todos os planos). Só as duas
    // partes leem uma partilha; nenhuma rota leva um aluno, uma turma ou um elemento do outro.
    Route::middleware(['material-sharing'])->prefix('colaboracao/materiais')->name('material-sharing.')->group(function () {
        // A lista, a página de uma partilha e a resposta: com `collaboration` (todos os planos) — e, para
        // quem já tem partilhas, também sem a funcionalidade, sem plano ou só de consulta (recusar,
        // bloquear e retirar nunca ficam presos; RequireMaterialSharing).
        Route::get('/', [MaterialSharingController::class, 'index'])->name('index');
        Route::get('{share}', [MaterialSharingController::class, 'show'])->name('show');
        Route::post('{share}/resposta', [MaterialSharingController::class, 'respond'])->name('respond');
        Route::middleware('module:collaboration')->group(function () {
            Route::post('{share}/remover', [MaterialSharingController::class, 'dismiss'])->name('dismiss');
            // A denúncia tem o seu próprio contador (sem prefixo, partilharia o do utilizador com as
            // pesquisas de aulas e de alunos e podia dar 429 ao denunciar).
            Route::middleware('throttle:6,1,material-share-report')->post('{share}/denunciar', [MaterialSharingController::class, 'report'])->name('report');
        });
    });
    // Retirar o que se partilhou: em qualquer plano e estado da conta, também com a funcionalidade
    // desligada — só quem enviou (404 a qualquer outra pessoa; 403 numa sessão de suporte).
    Route::post('colaboracao/materiais/{share}/retirar', [MaterialSharingController::class, 'revoke'])->name('material-sharing.revoke');

    // Os endereços antigos dos pedidos (0.238.0–0.241.0, dentro de `/acompanhamento`): não se
    // partem. Cada um reencaminha para o seu equivalente em `/colaboracao`, com os mesmos
    // parâmetros; um POST reencaminha com 307, que mantém o método e o corpo. Não levam
    // `module:` nenhum: quem decide é a rota de destino.
    Route::any('acompanhamento/pedidos/{rest?}', [CollaborationRequestController::class, 'legacy'])->where('rest', '.*')->name('legacy.collaboration-requests');
    Route::any('acompanhamento/alunos/{studentUlid}/pedidos/{rest?}', [CollaborationRequestController::class, 'legacy'])->where('rest', '.*')->name('legacy.collaboration-requests.student');

    // As condições do superior: fora do portão da aceitação, que protege o grupo seguinte.
    Route::middleware('module:higher_education')->prefix('superior')->name('higher-education.')->group(function () {
        Route::get('condicoes', [HigherEducationConditionsController::class, 'show'])->name('conditions');
        Route::post('condicoes', [HigherEducationConditionsController::class, 'store'])
            ->middleware('throttle:10,1,he-conditions')->name('conditions.accept');
    });

    // `higher-education-conditions`: sem aceitar a versão em vigor, só se consulta e exporta.
    Route::middleware(['module:higher_education', 'higher-education-conditions'])->prefix('superior')->name('higher-education.')->group(function () {
        Route::get('/', [HigherEducationController::class, 'index'])->name('index');
        Route::post('anos', [HigherEducationController::class, 'storeYear'])->name('years.store')->middleware('higher-education-creation');
        Route::put('anos/{year}', [HigherEducationYearController::class, 'update'])->name('years.update');
        // Exportação Excel da pauta (E5): uma folha por unidade curricular.
        Route::get('unidades/{class}/exportar', [HigherEducationExportController::class, 'unit'])->name('exports.unit');
        Route::get('anos/{year}/exportar', [HigherEducationExportController::class, 'year'])->name('exports.year');
        Route::post('unidades', [HigherEducationController::class, 'storeUnit'])->name('units.store')->middleware('higher-education-creation');
        Route::get('unidades/{class}', [HigherEducationController::class, 'show'])->name('units.show');
        Route::put('unidades/{class}', [HigherEducationController::class, 'update'])->name('units.update');
        Route::put('unidades/{class}/regime', [HigherEducationController::class, 'saveRegime'])->name('regimes.update');
        Route::post('unidades/{class}/regime/modelo', [HigherEducationController::class, 'applyTemplate'])->name('regimes.template');
        Route::post('unidades/{class}/estudantes', [HigherEducationController::class, 'storeStudent'])->name('students.store')->middleware('higher-education-creation');
        Route::put('unidades/{class}/estudantes/{enrollment}', [HigherEducationController::class, 'updateStudent'])->name('students.update');
        Route::post('unidades/{class}/estudantes/{enrollment}/anular', [HigherEducationController::class, 'annulEnrollment'])->name('students.annul');
        Route::post('unidades/{class}/estudantes/{enrollment}/repor', [HigherEducationController::class, 'restoreEnrollment'])->name('students.restore');
        // 120/min, não 30: cada decisão da docente numa linha («É a mesma pessoa…») pede de novo a
        // pré-visualização. Uma lista de 60 estudantes que já têm ficha noutra UC são 60 pedidos
        // seguidos, mais o colar e as colunas; com 30/min a 30.ª decisão dava 429. A pré-visualização
        // não escreve nada e cada pedido continua limitado a 500 linhas. A confirmação, que escreve,
        // mantém os 30/min. Cada uma com o SEU contador (o 3.º parâmetro, prefixo): sem ele, o
        // throttle conta por utilizador em todas as rotas, e as pré-visualizações esgotavam o
        // limite da confirmação (ensaio do piloto: a confirmação recebia 429 à primeira tentativa).
        Route::post('unidades/{class}/estudantes/lista/pre-visualizar', [HigherEducationStudentImportController::class, 'preview'])->middleware('throttle:120,1,he-list-preview')->name('students.import.preview')->middleware('higher-education-creation');
        Route::post('unidades/{class}/estudantes/lista', [HigherEducationStudentImportController::class, 'confirm'])->middleware('throttle:30,1,he-list-confirm')->name('students.import.confirm')->middleware('higher-education-creation');
        Route::put('unidades/{class}/classificacoes', [HigherEducationController::class, 'saveClassifications'])->name('classifications.update');
        Route::post('unidades/{class}/exames', [HigherEducationController::class, 'storeExam'])->name('exams.store');
        Route::put('exames/{attempt}', [HigherEducationController::class, 'updateExam'])->name('exams.update');
        Route::post('exames/{attempt}/anular', [HigherEducationController::class, 'annulExam'])->name('exams.annul');
        Route::post('exames/{attempt}/repor', [HigherEducationController::class, 'restoreExam'])->name('exams.restore');
        Route::post('unidades/{class}/exames/decisao', [HigherEducationController::class, 'considerExamAttempt'])->name('exams.consider');
        // Grelha de correção por questões (entrega 1). A gravação automática é frequente: limite próprio.
        Route::post('unidades/{class}/grelhas', [HigherEducationGridController::class, 'store'])->name('grids.store')->middleware('higher-education-creation');
        Route::get('grelhas/{grid}', [HigherEducationGridController::class, 'show'])->name('grids.show');
        Route::delete('grelhas/{grid}', [HigherEducationGridController::class, 'destroy'])->name('grids.destroy');
        Route::get('grelhas/{grid}/questoes', [HigherEducationGridController::class, 'structure'])->name('grids.structure');
        Route::put('grelhas/{grid}/questoes', [HigherEducationGridController::class, 'updateStructure'])->name('grids.structure.update');
        Route::put('grelhas/{grid}/celulas', [HigherEducationGridController::class, 'updateCells'])->middleware('throttle:600,1,he-grid-cells')->name('grids.cells.update');
        Route::put('grelhas/{grid}/comentario', [HigherEducationGridController::class, 'updateComment'])->middleware('throttle:120,1,he-grid-comment')->name('grids.comment.update');
        Route::get('grelhas/{grid}/conferencia', [HigherEducationGridController::class, 'review'])->name('grids.review');
        Route::get('grelhas/{grid}/imprimir', [HigherEducationGridController::class, 'print'])->name('grids.print');
        Route::get('grelhas/{grid}/exportar', [HigherEducationGridController::class, 'export'])->name('grids.export');
        Route::post('grelhas/{grid}/confirmar', [HigherEducationGridController::class, 'confirm'])->name('grids.confirm');
        Route::post('unidades/{class}/melhorias/concluir', [HigherEducationController::class, 'concludeImprovements'])->name('improvements.conclude');
    });

    Route::middleware(['module:accompaniment', 'school-class'])->prefix('acompanhamento')->name('accompaniment.')->group(function () {
        // A porta da área é a «Visão geral» (incremento E); a lista dos alunos
        // acompanhados é o seu próprio separador, em `alunos`.
        Route::get('/', [AccompanimentOverviewController::class, 'index'])->name('index');
        Route::get('alunos', [AccompanimentController::class, 'index'])->name('list');
        Route::get('novo', [AccompanimentController::class, 'create'])->name('create');
        Route::post('/', [AccompanimentController::class, 'store'])->name('store');
        // Conta pessoal: procurar alunos da própria conta e ver se já existe um parecido, antes de
        // criar. POST, para o nome nunca ir no URL; numa instituição respondem 404.
        Route::post('pesquisa-alunos', [AccompanimentController::class, 'searchStudents'])->middleware('throttle:60,1')->name('students.search');
        Route::post('alunos-parecidos', [AccompanimentController::class, 'possibleStudents'])->middleware('throttle:60,1')->name('students.possible');
        Route::get('medidas', [AccompanimentMeasuresController::class, 'index'])->name('measures');
        Route::get('organizacao', [AccompanimentOrganizationController::class, 'index'])->name('organization');

        // Horários e apoios, e o diário de intervenção (incremento D). As MESMAS ações do
        // Horário e das sessões das «outras atividades», atrás do módulo do acompanhamento:
        // uma organização que tem a área e não tem as aulas também tem os seus apoios.
        // As que levam `{timetableActivity}` ou `{timetableActivitySession}` só as abre o
        // autor (404 aos outros) — ver AccompanimentRoutesAreClassifiedTest.
        Route::get('horarios', [AccompanimentSupportController::class, 'index'])->name('supports.index');
        Route::post('horarios/atividades', [AccompanimentSupportController::class, 'store'])->name('supports.store');
        Route::put('horarios/atividades/{timetableActivity}', [AccompanimentSupportController::class, 'update'])->name('supports.update');
        Route::delete('horarios/atividades/{timetableActivity}', [AccompanimentSupportController::class, 'destroy'])->name('supports.destroy');
        Route::post('horarios/atividades/{timetableActivity}/mover', [AccompanimentSupportController::class, 'move'])->name('supports.move');
        Route::post('horarios/atividades/{timetableActivity}/copiar', [AccompanimentSupportController::class, 'copy'])->name('supports.copy');
        Route::get('diario', [AccompanimentDiaryController::class, 'index'])->name('diary.index');
        Route::get('diario/exportar', [AccompanimentDiaryController::class, 'export'])->name('diary.export');
        Route::post('diario/sessoes', [AccompanimentDiaryController::class, 'store'])->name('diary.sessions.store');
        Route::put('diario/sessoes/{timetableActivitySession}', [AccompanimentDiaryController::class, 'update'])->name('diary.sessions.update');
        // Etiquetas do diário (decisão 4 do contributo 1): as do sistema e as PESSOAIS de cada um
        // — DiaryTagPolicy responde 404 a quem tente tocar nas de outra pessoa.
        Route::get('etiquetas', [DiaryTagController::class, 'index'])->name('diary-tags.index');
        Route::post('etiquetas', [DiaryTagController::class, 'store'])->name('diary-tags.store');
        Route::put('etiquetas/{diaryTag}', [DiaryTagController::class, 'update'])->name('diary-tags.update');
        Route::post('etiquetas/{diaryTag}/arquivar', [DiaryTagController::class, 'archive'])->name('diary-tags.archive');
        Route::post('etiquetas/{diaryTag}/reativar', [DiaryTagController::class, 'restore'])->name('diary-tags.restore');
        Route::put('etiquetas/{diaryTag}/preferencia', [DiaryTagController::class, 'preference'])->name('diary-tags.preference');
        // Banco de recursos e estratégias (EE17, §10.24) — a «Biblioteca», com as etiquetas acima.
        // Privado por omissão; numa instituição o dono pode partilhar com a escola.
        // PedagogicalResourcePolicy responde 404 a quem tente abrir o recurso privado de outra
        // pessoa. Os literais antes do curinga.
        Route::get('biblioteca', [PedagogicalResourceController::class, 'index'])->name('resources.index');
        Route::get('biblioteca/escola', [PedagogicalResourceController::class, 'shared'])->name('resources.shared');
        Route::get('biblioteca/opcoes', [PedagogicalResourceController::class, 'options'])->name('resources.options');
        Route::get('biblioteca/novo', [PedagogicalResourceController::class, 'create'])->name('resources.create');
        Route::post('biblioteca', [PedagogicalResourceController::class, 'store'])->name('resources.store');
        Route::get('biblioteca/{pedagogicalResource}/editar', [PedagogicalResourceController::class, 'edit'])->name('resources.edit');
        Route::put('biblioteca/{pedagogicalResource}', [PedagogicalResourceController::class, 'update'])->name('resources.update');
        Route::post('biblioteca/{pedagogicalResource}/arquivar', [PedagogicalResourceController::class, 'archive'])->name('resources.archive');
        Route::post('biblioteca/{pedagogicalResource}/reativar', [PedagogicalResourceController::class, 'restore'])->name('resources.restore');
        Route::put('biblioteca/{pedagogicalResource}/partilha', [PedagogicalResourceController::class, 'share'])->name('resources.share');
        Route::put('biblioteca/{pedagogicalResource}/favorito', [PedagogicalResourceController::class, 'favourite'])->name('resources.favourite');
        // Medidas ancoradas no aluno (incremento F): a MESMA `Intervention` das
        // «Estratégias e Medidas», com a âncora no acompanhamento em vez da turma. Só
        // quem acompanha hoje o aluno (StudentPolicy::manageMeasures,
        // StudentMeasureAccess) — 404 a todos os outros. `medidas/…` tem dois
        // segmentos e nunca colide com `{accompaniment}`.
        Route::get('alunos/{student}/medidas', [AccompanimentStudentMeasureController::class, 'index'])->name('students.measures.index');
        Route::post('alunos/{student}/medidas', [AccompanimentStudentMeasureController::class, 'store'])->name('students.measures.store');
        Route::put('medidas/{intervention}', [AccompanimentStudentMeasureController::class, 'update'])->name('measures.update');
        Route::patch('medidas/{intervention}', [AccompanimentStudentMeasureController::class, 'updateStatus'])->name('measures.status');
        Route::get('medidas/{intervention}/desde-o-inicio', [MeasureMonitoringController::class, 'forAccompaniment'])->name('measures.since-start');
        Route::get('medidas/{intervention}/apoio-revisao', [MeasureMonitoringController::class, 'reviewContextForAccompaniment'])->name('measures.review-context');
        Route::post('medidas/{intervention}/revisoes', [AccompanimentStudentMeasureController::class, 'addReview'])->name('measures.reviews.store');
        Route::post('medidas/{intervention}/continuar', [AccompanimentStudentMeasureController::class, 'continue'])->name('measures.continue');
        Route::delete('medidas/{intervention}', [AccompanimentStudentMeasureController::class, 'destroy'])->name('measures.destroy');
        Route::get('alunos/{student}', [AccompaniedStudentController::class, 'show'])->name('students.show');
        // O horário do aluno (contributo 1, decisão 5): só leitura, a mesma porta da ficha.
        Route::get('alunos/{student}/horario', [AccompaniedStudentController::class, 'schedule'])->name('students.schedule');
        // O perfil pedagógico do aluno (contributo 1, decisão 5; §10.20): interesses, potencialidades
        // e atividades externas. Lê e escreve quem tem HOJE uma relação com o aluno — leciona uma
        // turma atual dele (sem ser observador) ou acompanha-o hoje (StudentPolicy::keepPedagogicalProfile).
        Route::get('alunos/{student}/perfil', [StudentPedagogicalProfileController::class, 'edit'])->name('students.profile.edit');
        Route::put('alunos/{student}/perfil', [StudentPedagogicalProfileController::class, 'update'])->name('students.profile.update');
        // A caderneta pedagógica do aluno (§10.22): anotações rápidas com autor, data, contexto e
        // âmbito de partilha. Abre-a quem trabalha HOJE com o aluno ou quem lá tem registos seus
        // (StudentPolicy::openStudentNotebook); escreve quem trabalha hoje com ele; edita e elimina
        // só o autor (StudentNotebookEntryPolicy). 404 a todos os outros.
        Route::get('alunos/{student}/caderneta', [StudentNotebookController::class, 'index'])->name('students.notebook.index');
        Route::post('alunos/{student}/caderneta', [StudentNotebookController::class, 'store'])->name('students.notebook.store');
        Route::put('alunos/{student}/caderneta/{studentNotebookEntry}', [StudentNotebookController::class, 'update'])->name('students.notebook.update');
        Route::delete('alunos/{student}/caderneta/{studentNotebookEntry}', [StudentNotebookController::class, 'destroy'])->name('students.notebook.destroy');
        Route::get('alunos/{student}/identificacao', [AccompaniedStudentController::class, 'editIdentification'])->name('students.identification.edit');
        Route::put('alunos/{student}/identificacao', [AccompaniedStudentController::class, 'updateIdentification'])->name('students.identification.update');
        // Objetivos individuais (EE10, EE11). Só quem acompanha HOJE o aluno lê e escreve
        // (StudentGoalPolicy, 404 aos outros); escrever exige a âncora em vigor.
        Route::get('objetivos', [StudentGoalController::class, 'index'])->name('goals.index');
        Route::get('alunos/{student}/objetivos/novo', [StudentGoalController::class, 'create'])->name('goals.create');
        Route::post('alunos/{student}/objetivos', [StudentGoalController::class, 'store'])->name('goals.store');
        Route::get('objetivos/{studentGoal}', [StudentGoalController::class, 'show'])->name('goals.show');
        Route::get('objetivos/{studentGoal}/editar', [StudentGoalController::class, 'edit'])->name('goals.edit');
        Route::put('objetivos/{studentGoal}', [StudentGoalController::class, 'update'])->name('goals.update');
        Route::put('objetivos/{studentGoal}/estado', [StudentGoalController::class, 'changeStatus'])->name('goals.status');
        Route::post('objetivos/{studentGoal}/revisoes', [StudentGoalController::class, 'review'])->name('goals.reviews.store');
        Route::post('objetivos/{studentGoal}/observacoes', [StudentGoalController::class, 'storeObservation'])->name('goals.observations.store');
        Route::delete('objetivos/{studentGoal}/observacoes/{studentGoalObservation}', [StudentGoalController::class, 'destroyObservation'])->name('goals.observations.destroy');
        // Continuidade pedagógica (EE19, §10.19): gestos expressos sobre a história de
        // acompanhamentos terminados — continuar um objetivo (cópia nova) e decidir uma medida
        // anterior (manter, ajustar, terminar). Só quem acompanha HOJE o aluno; 404 aos outros.
        Route::post('objetivos/{studentGoal}/continuar', [AccompanimentContinuityController::class, 'continueGoal'])->name('goals.continue');
        Route::post('medidas/{intervention}/transicao', [AccompanimentContinuityController::class, 'decideMeasure'])->name('measures.transition');
        // Sínteses de avaliação (E13, contributo 1, decisão 1): relatórios do motor de
        // sempre, ancorados no aluno. Abrir, exportar e derivar — quem acompanha HOJE o
        // aluno; escrever e finalizar — só o autor, enquanto acompanha (ReportPolicy). 404
        // a todos os outros. `sinteses/…` tem dois segmentos e nunca colide com os curingas.
        Route::get('alunos/{student}/sinteses/opcoes', [AccompanimentSynthesisController::class, 'options'])->name('syntheses.options');
        Route::post('alunos/{student}/sinteses', [AccompanimentSynthesisController::class, 'store'])->name('syntheses.store');
        Route::get('sinteses/{synthesis}', [AccompanimentSynthesisController::class, 'show'])->name('syntheses.show');
        Route::delete('sinteses/{synthesis}', [AccompanimentSynthesisController::class, 'destroy'])->name('syntheses.destroy');
        Route::post('sinteses/{synthesis}/gerar', [AccompanimentSynthesisController::class, 'regenerate'])->name('syntheses.regenerate');
        Route::post('sinteses/{synthesis}/finalizar', [AccompanimentSynthesisController::class, 'finalize'])->name('syntheses.finalize');
        Route::post('sinteses/{synthesis}/derivar', [AccompanimentSynthesisController::class, 'derive'])->name('syntheses.derive');
        Route::get('sinteses/{synthesis}/pdf', [AccompanimentSynthesisController::class, 'pdf'])->name('syntheses.pdf');
        Route::get('sinteses/{synthesis}/word', [AccompanimentSynthesisController::class, 'docx'])->name('syntheses.docx');
        Route::put('sinteses/{synthesis}/seccoes/{section}', [AccompanimentSynthesisController::class, 'updateSection'])->name('syntheses.sections.update');
        Route::post('sinteses/{synthesis}/seccoes/{section}/restaurar', [AccompanimentSynthesisController::class, 'restoreSection'])->name('syntheses.sections.restore');
        // Os pedidos de colaboração vivem em `/colaboracao` desde a 0.242.0 (acima); os
        // endereços antigos `acompanhamento/pedidos…` reencaminham para lá.
        Route::get('{accompaniment}/editar', [AccompanimentController::class, 'edit'])->name('edit');
        Route::put('{accompaniment}', [AccompanimentController::class, 'update'])->name('update');
        Route::get('{accompaniment}/condicoes', [AccompanimentTermsController::class, 'edit'])->name('terms.edit');
        Route::put('{accompaniment}/condicoes', [AccompanimentTermsController::class, 'update'])->name('terms.update');
        Route::post('{accompaniment}/terminar', [AccompanimentController::class, 'end'])->name('end');
        // Reatribuir (EE19, D5): terminar e criar para outro profissional num só ato — só o
        // responsável de uma instituição (AccompanimentPolicy::reassign, 404 aos outros).
        Route::get('{accompaniment}/reatribuir', [AccompanimentContinuityController::class, 'editReassignment'])->name('reassign.edit');
        Route::post('{accompaniment}/reatribuir', [AccompanimentContinuityController::class, 'reassign'])->name('reassign');
    });

    Route::middleware(['module:lessons', 'usage:lessons', 'school-class'])->group(function () {
        // «Horário do Professor» — the whole week in one read-only page, and
        // the standalone home of both ways of filling it in. Distinct from
        // classes.schedule-setup, which stays exactly where it is as Turmas'
        // own contextual shortcut. One segment, so it never collides with the
        // timetable-imports/* routes further down.
        Route::get('timetable', [TeacherTimetableController::class, 'index'])->name('timetable.index');

        // Registo por sessão das «outras atividades» (0.170.0). Prefixo próprio,
        // nunca `lessons/…`: não são aulas e não passam pelas rotas das aulas.
        // `export` antes de qualquer wildcard, pela mesma razão que as rotas das
        // aulas: um segmento solto seria tomado por um ulid.
        Route::get('activity-sessions', [ActivitySessionController::class, 'index'])->name('activity-sessions.index');
        Route::get('activity-sessions/export', [ActivitySessionController::class, 'export'])->name('activity-sessions.export');
        Route::post('activity-sessions', [ActivitySessionController::class, 'store'])->name('activity-sessions.store');
        Route::put('activity-sessions/{timetableActivitySession}', [ActivitySessionController::class, 'update'])->name('activity-sessions.update');

        Route::get('lessons', [LessonWeekController::class, 'index'])->name('lessons.index');
        Route::post('lessons/materialize-week', [LessonWeekController::class, 'materialize'])->name('lessons.materialize-week');

        // Inserção intermédia e lote — ANTES do wildcard `lessons/{lesson}`
        // mais abaixo, pela mesma razão que `lessons/sequences` lá está: o
        // wildcard de um só segmento engoliria «insert» e «batch-taught»
        // tratando-os como ulids de aulas.
        Route::post('lessons/insert/preview', [LessonInsertionController::class, 'preview'])->name('lessons.insert.preview');
        Route::post('lessons/insert', [LessonInsertionController::class, 'store'])->name('lessons.insert');
        Route::post('lessons/batch-taught/preview', [LessonBatchController::class, 'preview'])->name('lessons.batch-taught.preview');
        Route::post('lessons/batch-taught', [LessonBatchController::class, 'store'])->name('lessons.batch-taught');

        // Reusable lesson sequences (Fatia 4) — secondary to the weekly view
        // above, never a replacement for it. Registered before the
        // single-segment lessons/{lesson} wildcard below, which would
        // otherwise swallow GET lessons/sequences by treating "sequences"
        // as a lesson ulid.
        // `lessons/next-day` pela mesma razão: leitura JSON do atalho «Aulas de
        // hoje» (próximo dia com aula), que o wildcard engoliria como uma aula.
        // `lessons/service-report`: o relatório pessoal do serviço letivo. ANTES do
        // wildcard `lessons/{lesson}`, que o tomaria por uma aula.
        Route::get('lessons/service-report', [LessonServiceReportController::class, 'index'])->name('lessons.service-report');
        Route::get('lessons/next-day', [LessonWeekController::class, 'nextDay'])->name('lessons.next-day');
        // `lessons/search` pela mesma razão: pesquisa só de leitura nos sumários
        // do ano letivo, e o wildcard `lessons/{lesson}` tomá-la-ia por uma aula.
        // Com limite: a pesquisa corre a cada pausa na escrita, e abortar o
        // pedido no browser não pára a leitura no servidor.
        Route::middleware('throttle:120,1')->get('lessons/search', [LessonWeekController::class, 'search'])->name('lessons.search');
        Route::get('lessons/sequences', [LessonSequenceController::class, 'index'])->name('lessons.sequences.index');
        Route::post('lessons/sequences', [LessonSequenceController::class, 'store'])->name('lessons.sequences.store');
        Route::put('lessons/sequences/{lessonSequence}', [LessonSequenceController::class, 'update'])->name('lessons.sequences.update');
        Route::delete('lessons/sequences/{lessonSequence}', [LessonSequenceController::class, 'destroy'])->name('lessons.sequences.destroy');
        // Pré-visualização ANTES da aplicação, e ambas antes do wildcard: calcula
        // o mesmo plano que `apply` executa, dentro de uma transação revertida.
        Route::post('lessons/sequences/{lessonSequence}/preview', [LessonSequenceController::class, 'preview'])->name('lessons.sequences.preview');
        Route::post('lessons/sequences/{lessonSequence}/apply', [LessonSequenceController::class, 'apply'])->name('lessons.sequences.apply');

        // Aulas do professor que caem em dias não letivos (feriado criado depois
        // de as aulas existirem). ANTES do wildcard `lessons/{lesson}`, que
        // engoliria «calendar-conflicts» como um ulid. `preview` só lê; a
        // `regularize` exige o `plan_token` dela.
        // Throttle suave: classifica todas as turmas do professor (a mesma
        // classificação da pré-visualização) e é pedido sempre que «Aulas e
        // Sumários» abre. Uma recusa só esconde o aviso (falha silenciosa).
        Route::get('lessons/calendar-conflicts', [LessonCalendarConflictController::class, 'index'])
            ->middleware('throttle:60,1')
            ->name('lessons.calendar-conflicts.index');
        // Com throttle: simula o deslocamento do planeamento (e materializa) numa
        // transação revertida.
        Route::post('lessons/calendar-conflicts/preview', [LessonCalendarConflictController::class, 'preview'])
            ->middleware('throttle:30,1')
            ->name('lessons.calendar-conflicts.preview');
        // Throttle mais estreito: a execução prende o ano, as turmas e as aulas
        // do professor e recalcula o plano inteiro antes de comparar o token.
        // Um token malformado é recusado antes (CalendarConflictRequest).
        Route::post('lessons/calendar-conflicts/regularize', [LessonCalendarConflictController::class, 'regularize'])
            ->middleware('throttle:10,1')
            ->name('lessons.calendar-conflicts.regularize');

        Route::get('lessons/{lesson}', [LessonController::class, 'show'])->name('lessons.show');
        // O número da lição indicado pelo professor (0.169.0): a pré-visualização
        // só lê e calcula o mesmo plano que a gravação do sumário executa.
        Route::post('lessons/{lesson}/number/preview', [LessonNumberController::class, 'preview'])->name('lessons.number.preview');
        Route::put('lessons/{lesson}/summary', [LessonController::class, 'updateSummary'])->name('lessons.summary.update');
        // O lembrete pessoal sozinho: é de quem o escreve, por isso também o grava quem só
        // observa a turma (a porta é `view`, não `update`). Ver LessonReminderController.
        Route::put('lessons/{lesson}/reminder', [LessonReminderController::class, 'update'])->name('lessons.reminder.update');
        // Só o texto do sumário (cartão da semana, vista da turma): o PUT acima
        // grava os quatro campos de uma vez, e usá-lo daqui apagaria as notas.
        Route::patch('lessons/{lesson}/summary/content', [LessonController::class, 'updateSummaryContent'])->name('lessons.summary.content.update');
        // Limpar o sumário e eliminar a aula são DUAS rotas, e não uma com um
        // parâmetro: são duas decisões diferentes do professor, com duas
        // confirmações diferentes e duas consequências diferentes. Uma só rota
        // com um `?keep_lesson=` seria a mesma confusão que esta fatia existe
        // para desfazer.
        Route::delete('lessons/{lesson}/summary', [LessonController::class, 'clearSummary'])->name('lessons.summary.clear');
        Route::delete('lessons/{lesson}', [LessonController::class, 'destroy'])->name('lessons.destroy');
        Route::post('lessons/{lesson}/mark-taught', [LessonController::class, 'markTaught'])->name('lessons.mark-taught');
        Route::post('lessons/{lesson}/outcome', [LessonController::class, 'recordOutcome'])->name('lessons.outcome');
        // Corrigir o resultado já registado (histórico auditável; só o titular do registo).
        Route::patch('lessons/{lesson}/outcome', [LessonController::class, 'rectifyOutcome'])->name('lessons.outcome.rectify');
        // Correção ADMINISTRATIVA da causa (direção, titular fora da turma); não lê detalhes reservados.
        Route::patch('lessons/{lesson}/outcome/administrative', [LessonController::class, 'rectifyOutcomeAsAdministrator'])->name('lessons.outcome.rectify-administrative');
        // Anular um «Lecionada» (0.194.0): o titular do fecho ou a direção da instituição. Ver AnnulTaughtLesson.
        Route::patch('lessons/{lesson}/outcome/annul', [LessonController::class, 'annulTaught'])->name('lessons.outcome.annul');
        // O registo retroativo a partir da semana: o MESMO cálculo da página da aula (`retroactiveOutcome`),
        // pedido só quando o professor escolhe «Aula não realizada», para a semana não pagar uma
        // consulta por cartão.
        Route::get('lessons/{lesson}/retroactive-outcome', [LessonController::class, 'retroactiveOutcomeInfo'])->name('lessons.retroactive-outcome');
        // «Registar e adiar a preparação» (0.171.0): uma atividade do calendário
        // ocupa a aula. A pré-visualização só lê (transação revertida) e calcula o
        // mesmo plano que a execução; esta exige o `plan_token` dela.
        Route::post('lessons/{lesson}/activity-postponement/preview', [LessonActivityPostponementController::class, 'preview'])->name('lessons.activity-postponement.preview');
        Route::post('lessons/{lesson}/activity-postponement', [LessonActivityPostponementController::class, 'store'])->name('lessons.activity-postponement');
        // Assiduidade: rascunho de faltas antes de lecionada, registo de uma
        // aula já lecionada sem assiduidade, e correção de uma linha já
        // consolidada — três ações distintas, ver LessonAttendanceController.
        Route::put('lessons/{lesson}/attendance/draft', [LessonAttendanceController::class, 'draft'])->name('lessons.attendance.draft');
        Route::post('lessons/{lesson}/attendance', [LessonAttendanceController::class, 'record'])->name('lessons.attendance.record');
        // `withoutScopedBindings()`: `student` não é uma relação de `Lesson`,
        // e o binding implícito do Laravel tentaria `$lesson->student()` só
        // por o parâmetro vir a seguir a outro parâmetro Eloquent na rota.
        Route::patch('lessons/{lesson}/attendance/{student:ulid}', [LessonAttendanceController::class, 'correct'])
            ->name('lessons.attendance.correct')
            ->withoutScopedBindings();
        // Read-only: «Aula anterior» (preparation-context) e "Basear no sumário anterior" — never
        // writes; copies into the CURRENT lesson's still-open, unsaved form.
        Route::get('lessons/{lesson}/previous-summary', [LessonController::class, 'previousSummary'])->name('lessons.previous-summary');
        Route::get('lessons/{lesson}/preparation-context', [LessonController::class, 'preparationContext'])->name('lessons.preparation-context');

        Route::post('lesson-slots', [LessonScheduleController::class, 'store'])->name('lesson-slots.store');
        Route::put('lesson-slots/{recurringLessonSlot}', [LessonScheduleController::class, 'update'])->name('lesson-slots.update');
        Route::delete('lesson-slots/{recurringLessonSlot}', [LessonScheduleController::class, 'destroy'])->name('lesson-slots.destroy');

        // Atividades nao letivas do horario do professor (0.168.0): tabela
        // propria, nunca lida pela materializacao de aulas.
        Route::post('timetable-activities', [TimetableActivityController::class, 'store'])->name('timetable-activities.store');
        Route::put('timetable-activities/{timetableActivity}', [TimetableActivityController::class, 'update'])->name('timetable-activities.update');
        Route::delete('timetable-activities/{timetableActivity}', [TimetableActivityController::class, 'destroy'])->name('timetable-activities.destroy');
        // Mover e copiar para outro dia e hora (0.276.0): o arrastar, o «Mover…» e o «Colar aqui».
        Route::post('timetable-activities/{timetableActivity}/move', [TimetableActivityController::class, 'move'])->name('timetable-activities.move');
        Route::post('timetable-activities/{timetableActivity}/copy', [TimetableActivityController::class, 'copy'])->name('timetable-activities.copy');
        Route::post('classes/{class}/lessons/materialize', [LessonScheduleController::class, 'materialize'])->name('lessons.materialize');

        // Os grupos em que uma turma se desdobra (T1/T2). Aqui dentro, e não
        // no bloco `module:classes` acima, porque um grupo só existe para o
        // horário: sem o módulo das aulas não há tempos onde o usar, e a
        // secção nem sequer aparece no ecrã da turma. Aninhados na turma —
        // a turma é sempre o contexto, e é através dela que cada grupo e cada
        // inscrição são resolvidos (ClassGroupController::enrollmentOf()).
        Route::post('classes/{class}/groups', [ClassGroupController::class, 'store'])->name('classes.groups.store');
        Route::put('classes/{class}/groups/order', [ClassGroupController::class, 'reorder'])->name('classes.groups.reorder');
        Route::post('classes/{class}/groups/assignments', [ClassGroupController::class, 'assign'])->name('classes.groups.assign');
        Route::post('classes/{class}/groups/moves', [ClassGroupController::class, 'move'])->name('classes.groups.move');
        Route::post('classes/{class}/groups/swaps', [ClassGroupController::class, 'swap'])->name('classes.groups.swap');
        // Depois das rotas literais acima — «order», «assignments», «moves» e
        // «swaps» seriam engolidos como ulids de grupo, a mesma armadilha que
        // `classes/schedule-setup` já documenta mais acima.
        Route::put('classes/{class}/groups/{classGroup}', [ClassGroupController::class, 'update'])->name('classes.groups.update');
        Route::delete('classes/{class}/groups/{classGroup}', [ClassGroupController::class, 'destroy'])->name('classes.groups.destroy');
        Route::post('classes/{class}/groups/{classGroup}/archive', [ClassGroupController::class, 'archive'])->name('classes.groups.archive');
        Route::delete('classes/{class}/groups/{classGroup}/archive', [ClassGroupController::class, 'restore'])->name('classes.groups.restore');

        // Importing a timetable export into recurring slots. Global rather than
        // nested inside a turma — one file spans several — and gated by this
        // module because RecurringLessonSlot is exactly what it creates.
        Route::get('timetable-imports/create', [TimetableImportController::class, 'create'])
            ->middleware('usage:import_export')
            ->name('timetable-imports.create');
        Route::post('timetable-imports', [TimetableImportController::class, 'store'])
            ->middleware('usage:import_export')
            ->name('timetable-imports.store');
        Route::post('timetable-imports/confirm', [TimetableImportController::class, 'confirm'])
            ->middleware('usage:import_export')
            ->name('timetable-imports.confirm');
    });

    // P8.2 (D2): a biblioteca PESSOAL de descritores (consolidadas, dificuldades, orientações), que o
    // seletor rápido oferece onde se escreve a observação de um aluno num elemento de avaliação.
    // Transversal, sem turma no caminho; só o dono altera (ReportLibraryEntryPolicy, 404 aos outros);
    // nenhuma escrita numa sessão de suporte técnico. Os literais antes do curinga.
    Route::middleware('module:instruments')->group(function () {
        Route::get('descritores', [DescriptorLibraryController::class, 'index'])->name('descriptors.index');
        Route::get('descritores/seletor', [DescriptorLibraryController::class, 'picker'])->name('descriptors.picker');
        Route::post('descritores', [DescriptorLibraryController::class, 'store'])->middleware('throttle:60,1,descriptor-store')->name('descriptors.store');
        Route::put('descritores/{descriptor}', [DescriptorLibraryController::class, 'update'])->middleware('throttle:60,1,descriptor-write')->name('descriptors.update');
        Route::post('descritores/{descriptor}/arquivar', [DescriptorLibraryController::class, 'archive'])->middleware('throttle:60,1,descriptor-write')->name('descriptors.archive');
        Route::post('descritores/{descriptor}/reativar', [DescriptorLibraryController::class, 'restore'])->middleware('throttle:60,1,descriptor-write')->name('descriptors.restore');
        Route::put('descritores/{descriptor}/partilha', [DescriptorLibraryController::class, 'share'])->middleware('throttle:60,1,descriptor-write')->name('descriptors.share');
    });

    // A biblioteca PESSOAL de aprendizagens (conteúdos, competências, aprendizagens essenciais), com
    // identidade estável, que o seletor da grelha associa às questões. Atrás da flag `learnings`
    // (404 com ela desligada, antes dos bindings); só o dono altera (ReportLibraryEntryPolicy, 404 aos
    // outros); nenhuma escrita numa sessão de suporte técnico. Os literais antes do curinga.
    Route::middleware(['learnings', 'module:instruments'])->group(function () {
        Route::get('aprendizagens', [LearningLibraryController::class, 'index'])->name('learnings.index');
        Route::get('aprendizagens/seletor', [LearningLibraryController::class, 'picker'])->name('learnings.picker');
        Route::post('aprendizagens', [LearningLibraryController::class, 'store'])->middleware('throttle:60,1,learning-store')->name('learnings.store');
        Route::put('aprendizagens/{learning}', [LearningLibraryController::class, 'update'])->middleware('throttle:60,1,learning-write')->name('learnings.update');
        Route::post('aprendizagens/{learning}/arquivar', [LearningLibraryController::class, 'archive'])->middleware('throttle:60,1,learning-write')->name('learnings.archive');
        Route::post('aprendizagens/{learning}/reativar', [LearningLibraryController::class, 'restore'])->middleware('throttle:60,1,learning-write')->name('learnings.restore');
    });

    // Instruments and the grading grid. Created inside a class; the grid is the
    // instrument's own page.
    Route::middleware(['module:instruments', 'usage:assessment', 'school-class'])->group(function () {
        Route::get('instruments', [InstrumentController::class, 'index'])->name('instruments.index');
        // The front door when no class is already known from context (this
        // area's own "+ Novo" button) — a thin picker that then hands off to
        // the real, unchanged instruments.create below. Declared before
        // instruments/{instrument}, or "create" would be swallowed as an
        // (invalid) instrument ulid.
        Route::get('instruments/create', [InstrumentController::class, 'createChoosingClass'])->name('instruments.create-picker');
        Route::get('classes/{class}/instruments/create', [InstrumentController::class, 'create'])->name('instruments.create');
        // As notas das questões de uma fonte de importação, lidas só ao importar (a página de criar
        // leva apenas has_criterion_note; com 10 000 caracteres por questão pesava megabytes).
        Route::get('classes/{class}/instruments/create/sources/{instrument}/notes', [InstrumentController::class, 'importableSourceNotes'])->name('instruments.create.source-notes');
        // As notas de um elemento PARTILHADO por um colega (MaterialShare), pela ulid da partilha: só
        // enquanto a partilha estiver ativa e só para quem a recebeu.
        Route::get('classes/{class}/instruments/create/shared/{share}/notes', [InstrumentController::class, 'sharedSourceNotes'])->name('instruments.create.shared-notes');
        // As notas da FOTOGRAFIA de um elemento partilhado por outro utilizador do Lapispro
        // (CrossAccountShare aceite): só quem a aceitou, e 404 com a chave desligada.
        Route::middleware(['material-sharing', 'module:collaboration'])->get('classes/{class}/instruments/create/partilhas-externas/{share}/notes', [InstrumentController::class, 'accountSharedSourceNotes'])->name('instruments.create.account-shared-notes');
        Route::post('classes/{class}/instruments', [InstrumentController::class, 'store'])->name('instruments.store');
        // As adaptações à avaliação ao preparar (EE06/EE07): a leitura para a data escolhida no
        // formulário, antes de gravar (JSON), e a folha de preparação, pedida de propósito.
        Route::get('classes/{class}/instruments/adaptacoes', [InstrumentAdaptationsController::class, 'index'])->name('instruments.adaptations');
        Route::get('instruments/{instrument}/preparacao', [InstrumentAdaptationsController::class, 'sheet'])->name('instruments.preparation-sheet');
        Route::get('instruments/{instrument}', [InstrumentController::class, 'show'])->name('instruments.show');
        // The Resultados tab next to the grid (design spec §6): statistical
        // analysis of one instrument's results, and its printable report.
        Route::get('instruments/{instrument}/resultados', [InstrumentResultsController::class, 'show'])->name('instruments.results');
        Route::get('instruments/{instrument}/resultados/relatorio', [InstrumentResultsController::class, 'report'])->name('instruments.results.report');
        // «Comentários»: the teacher's private notes on the element (the general
        // observation, moved here from Resultados, and one per question).
        Route::get('instruments/{instrument}/comentarios', [InstrumentCommentsController::class, 'show'])->name('instruments.comments');
        Route::put('instruments/{instrument}/resultados/observacoes', [InstrumentResultsController::class, 'updateNote'])->name('instruments.results.note');
        // The grid of the instrument as a document to print — made when asked for,
        // never stored. `/impressao`, NOT `/grelha`: that one is the spreadsheet a
        // teacher fills in offline, and the two must not be mistaken for each other.
        Route::get('instruments/{instrument}/impressao', [InstrumentGridDocumentController::class, 'show'])->name('instruments.grid-document');
        Route::get('instruments/{instrument}/impressao/pdf', [InstrumentGridDocumentController::class, 'pdf'])->name('instruments.grid-document.pdf');
        // The grid a teacher fills in offline and brings back. Deliberately on
        // the instrument: it is generated FROM one, and there is nothing to ask
        // when the answer is the evaluation already on screen (§11).
        Route::get('instruments/{instrument}/grelha', [InstrumentController::class, 'downloadGrid'])->name('instruments.grid');
        // The corrected grid as a spreadsheet — the results, not the blank form.
        Route::get('instruments/{instrument}/grelha/resultados', [InstrumentController::class, 'downloadResults'])->name('instruments.grid.results');
        Route::get('instruments/{instrument}/edit', [InstrumentController::class, 'edit'])->name('instruments.edit');
        Route::put('instruments/{instrument}', [InstrumentController::class, 'update'])->name('instruments.update');
        Route::post('instruments/{instrument}/cancel', [InstrumentController::class, 'cancel'])->name('instruments.cancel');
        Route::post('instruments/{instrument}/revert-cancellation', [InstrumentController::class, 'revertCancellation'])->name('instruments.revert-cancellation');
        Route::post('instruments/{instrument}/scores', [InstrumentController::class, 'saveScores'])->name('instruments.scores.save');
        Route::put('instruments/{instrument}/items/labels', [InstrumentController::class, 'updateItemLabels'])->name('instruments.items.labels');
        Route::put('instruments/{instrument}/items/notes', [InstrumentController::class, 'updateItemNotes'])->name('instruments.items.notes');
        // O comentário de uma questão, lido ao abrir na grelha (a grelha só leva has_criterion_note).
        Route::get('instruments/{instrument}/items/{item}/note', [InstrumentController::class, 'showItemNote'])->name('instruments.items.note.show');
        // As aprendizagens de UMA questão (biblioteca pessoal de aprendizagens): atrás da flag `learnings`.
        Route::put('instruments/{instrument}/items/{item}/aprendizagens', [InstrumentLearningLinkController::class, 'update'])
            ->middleware(['learnings', 'throttle:120,1,learning-links'])
            ->name('instruments.items.learnings');
        // O comentário privado sobre UM aluno neste elemento («Por aluno»); corpo vazio apaga.
        Route::get('instruments/{instrument}/students/{enrollment}/comment', [InstrumentStudentCommentController::class, 'show'])->name('instruments.students.comment.show');
        Route::put('instruments/{instrument}/students/{enrollment}/comment', [InstrumentStudentCommentController::class, 'update'])->name('instruments.students.comment');
        // A exceção à aplicação de uma adaptação, para UM aluno; sem `outcome` retira-se.
        Route::put('instruments/{instrument}/students/{enrollment}/adaptation-exception', [AdaptationExceptionController::class, 'update'])->name('instruments.students.adaptation-exception');
        Route::post('instruments/{instrument}/domains', [InstrumentController::class, 'assignDomains'])->name('instruments.domains.assign');
        // Saving and finishing are different acts: the grid's "Guardar" never
        // closes a correction, and closing one is its own explicit decision.
        Route::post('instruments/{instrument}/complete', [InstrumentController::class, 'completeCorrection'])->name('instruments.complete');
        Route::post('instruments/{instrument}/reopen', [InstrumentController::class, 'reopenCorrection'])->name('instruments.reopen');
        Route::delete('instruments/{instrument}', [InstrumentController::class, 'destroy'])->name('instruments.destroy');
        // «Partilhar com um colega»: só a estrutura, com membros nomeados da mesma escola; retirar
        // tira-o da lista do colega, e as cópias já feitas ficam (InstrumentShareController).
        Route::post('instruments/{instrument}/partilhas', [InstrumentShareController::class, 'store'])->name('instruments.shares.store');
        Route::delete('instruments/{instrument}/partilhas/{share}', [InstrumentShareController::class, 'destroy'])->name('instruments.shares.destroy');
        // «Com outro utilizador do Lapispro»: a fotografia do envio, por email, a contas de qualquer
        // escola (InstrumentAccountShareController). Desligada por chave (`material-sharing`); enviar
        // exige `collaboration_initiate` na organização atual.
        Route::middleware(['material-sharing', 'module:collaboration_initiate'])->group(function () {
            // POST: a mensagem que se pré-visualiza não vai no URL nem nos registos. Cada limite tem o
            // seu prefixo: sem ele, os `throttle` do mesmo utilizador partilham um contador.
            Route::middleware('throttle:60,1,material-share-preview')->post('instruments/{instrument}/partilhas-externas/pre-visualizacao', [InstrumentAccountShareController::class, 'preview'])->name('instruments.account-shares.preview');
            Route::middleware('throttle:20,1,material-share-send')->post('instruments/{instrument}/partilhas-externas', [InstrumentAccountShareController::class, 'store'])->name('instruments.account-shares.store');
        });
    });

    // Retirar a partir do diálogo do elemento: o mesmo que `material-sharing.revoke` (só quem enviou;
    // QUALQUER PLANO e estado da conta, também com a subscrição suspensa e a chave desligada — os
    // textos legais prometem retirar sem depender do plano), mas debaixo de `/instruments/{instrument}/`,
    // para a guarda de saída da grelha o deixar passar. Por isso fica FORA de `module:instruments`;
    // mantém `school-class` (a guarda do regime, que SchoolOnlyGuardArchitectureTest exige).
    Route::middleware('school-class')->post('instruments/{instrument}/partilhas-externas/{share}/retirar', [InstrumentAccountShareController::class, 'revoke'])->name('instruments.account-shares.revoke');

    // Avaliações — a read-only view of instruments-as-applications. Creating
    // and correcting hand off to the existing instruments routes above;
    // nothing here writes an Instrument.
    Route::middleware(['module:assessments', 'usage:assessment', 'school-class'])->group(function () {
        Route::get('assessments', [AssessmentController::class, 'index'])->name('assessments.index');
        Route::get('assessments/{instrument}', [AssessmentController::class, 'show'])->name('assessments.show');
    });

    // Importing correction grids exported from other assessment platforms
    // (Plickers today, others later). A Pro/Institucional capability: the
    // middleware is the access control, and a Base organization cannot reach any
    // of these by typing a URL. Every route also runs the policy, because the
    // plan says "may your organization", not "is this yours".
    Route::middleware(['module:correction_grid_import', 'usage:assessment', 'school-class'])->group(function () {
        Route::get('imports/correction/create', [CorrectionImportController::class, 'create'])->name('correction-imports.create');
        Route::post('imports/correction', [CorrectionImportController::class, 'store'])->name('correction-imports.store');
        Route::get('imports/correction/{import}', [CorrectionImportController::class, 'edit'])->name('correction-imports.edit');
        Route::patch('imports/correction/{import}', [CorrectionImportController::class, 'update'])->name('correction-imports.update');
        Route::post('imports/correction/{import}/confirm', [CorrectionImportController::class, 'confirm'])->name('correction-imports.confirm');
        Route::delete('imports/correction/{import}', [CorrectionImportController::class, 'destroy'])->name('correction-imports.destroy');
    });

    // Results — the calculation engine's output for a class, per period.
    Route::middleware(['module:results', 'usage:assessment', 'school-class'])->group(function () {
        Route::get('results', [ResultsController::class, 'index'])->name('results.index');
        // Declared BEFORE the {period?} wildcard, which would otherwise swallow
        // it and go looking for a period called «quadro-sintese».
        //
        // O ficheiro antes do ecrã: `quadro-sintese/xlsx` tem de ser reconhecido
        // antes de `quadro-sintese`, ou o segundo trataria «xlsx» como se fosse
        // outra coisa qualquer.
        Route::get('classes/{class}/results/quadro-sintese/xlsx', [ClassSynopsisExportController::class, 'xlsx'])
            ->name('results.summary.xlsx');
        Route::get('classes/{class}/results/quadro-sintese', [ResultsController::class, 'summary'])->name('results.summary');
        // DE ONDE VEM AQUELE NÚMERO — a decomposição do desempenho acumulado de
        // UMA célula, pedida quando alguém clica nela.
        //
        // A PEDIDO E NÃO COM A PÁGINA: uma turma de trinta alunos com cinco
        // domínios tem trezentas células de acumulado, e mandar a decomposição
        // de todas elas em cada `Inertia::render` seria pagar por uma pergunta
        // que se faz sobre uma de cada vez (§26).
        //
        // Declarada acima do wildcard `results/{period?}` pela mesma razão que
        // «quadro-sintese»: um segmento fixo tem de ser reconhecido antes do
        // catch-all que o engoliria. O domínio é opcional porque a coluna
        // existe nos dois sítios — dentro de um domínio, e no bloco da síntese,
        // onde o número é global.
        Route::get('classes/{class}/results/desempenho-acumulado/{period}/{enrollment}/{domain?}', [AccumulatedBreakdownController::class, 'show'])
            ->name('results.accumulated-breakdown');
        // A APRECIAÇÃO FINAL DE UM DOMÍNIO — a conclusão do ano, decidida pelo
        // professor. Irmã da rota da Pauta, que escreve a leitura de um período;
        // esta escreve a do ano, e a distinção entre as duas é o âmbito.
        //
        // A UNIDADE NÃO ESTÁ NO ENDEREÇO de propósito: uma conclusão de ano
        // escreve-se sempre na unidade que o fecha, e essa é derivada no
        // servidor pela mesma função que a leitura usa. Aceitá-la aqui permitiria
        // escrever uma decisão numa unidade que ninguém lê.
        Route::post('classes/{class}/results/quadro-sintese/dominios/{enrollment}/{domain}', [FinalDomainDecisionController::class, 'store'])
            ->name('results.final-domain-decision');
        // Same reason as above: declared before the {period?} wildcard. The
        // period is optional — without one the read model opens on the latest
        // period that actually has results.
        Route::get('classes/{class}/results/estatistica/{period?}', [ClassStatisticsController::class, 'show'])->name('results.statistics');

        // «Analisar com IA» (§4 do brief AI Experiences). The optional period
        // sits at the END of the path, behind a literal segment, because
        // Laravel only allows an optional parameter last — and «analise-ia»
        // can never be mistaken for a period.
        //
        // A READ, DESPITE BEING A POST. It is a POST because it spends money
        // and must not be repeatable by a refresh or prefetchable by a
        // browser, not because it changes anything: there is no write path
        // from an AI answer anywhere in this application.
        //
        // No `throttle:` middleware here either — AiGateway rate-limits the
        // `ai_pedagogical_analysis` capability itself, and a second ceiling on
        // the same capability would halve it (ai-core contract §6).
        Route::post('classes/{class}/results/estatistica/analise-ia/{period?}', [ClassStatisticsAnalysisController::class, 'store'])
            ->name('results.statistics.analyse');

        // Avaliações intercalares — a kept photograph of a class on a date.
        // Inside Resultados, because that is what it is a photograph OF; not a
        // module of its own (§21).
        Route::post('classes/{class}/avaliacoes-intercalares', [InterimAssessmentController::class, 'store'])->name('interim-assessments.store');
        Route::get('classes/{class}/avaliacoes-intercalares/{interimAssessment}', [InterimAssessmentController::class, 'show'])->name('interim-assessments.show');
        Route::get('classes/{class}/avaliacoes-intercalares/{interimAssessment}/comparar', [InterimAssessmentController::class, 'compare'])->name('interim-assessments.compare');
        // Renaming only — the snapshot itself refuses to move.
        Route::put('classes/{class}/avaliacoes-intercalares/{interimAssessment}', [InterimAssessmentController::class, 'update'])->name('interim-assessments.update');
        Route::delete('classes/{class}/avaliacoes-intercalares/{interimAssessment}', [InterimAssessmentController::class, 'destroy'])->name('interim-assessments.destroy');

        // Exporting a period's qualitative mentions into the grid INOVAR
        // produced. Its own capability: the assessment core does not depend on
        // it, and a school that never uses INOVAR never meets it.
        Route::middleware(['module:inovar_export', 'usage:import_export'])->group(function () {
            Route::get('classes/{class}/exports/inovar/{period}', [InovarExportController::class, 'create'])->name('exports.inovar.create');
            Route::post('classes/{class}/exports/inovar/{period}', [InovarExportController::class, 'store'])->name('exports.inovar.store');
            // A DOWNLOAD, so a GET the browser can follow on its own — the same
            // shape the instrument grid and the pauta export already use. A
            // binary response cannot come back through an Inertia visit.
            Route::get('classes/{class}/exports/inovar/{period}/{token}', [InovarExportController::class, 'generate'])->name('exports.inovar.generate');
        });
        // «Analisar a avaliação com IA» (§7 do brief AI-complete). The optional
        // period sits at the END of the path, behind a literal segment,
        // because Laravel only allows an optional parameter last — and
        // «analise-ia» can never be mistaken for a period ulid. Declared
        // BEFORE `results/{period?}` below for the same reason «search» is
        // declared before «help/{article}»: a fixed segment above a catch-all.
        //
        // A READ, DESPITE BEING A POST. It is a POST because it spends money
        // and must not be repeatable by a refresh or prefetchable by a
        // browser, not because it changes anything: there is no write path
        // from an AI answer anywhere in this application.
        //
        // No `throttle:` middleware — AiGateway rate-limits the
        // `ai_assessment` capability itself, and a second ceiling on the same
        // capability would halve it (ai-core contract §6).
        Route::post('classes/{class}/results/analise-ia/{period?}', [ResultsController::class, 'analyse'])
            ->name('results.analyse');

        // Análise da Avaliação (Pro) — a turma lida ao longo do tempo. Dentro de
        // Resultados, como a Estatística, mas com o módulo da camada analítica:
        // o Base nunca chega ao controlador. Não colide com `results/{period?}`
        // (outro prefixo).
        Route::get('classes/{class}/analise-avaliacao', [AssessmentAnalysisController::class, 'show'])
            ->middleware('module:advanced_analytics')
            ->name('assessment-analysis.show');

        // O documento Pro da análise: pré-visualização e PDF, gerados na hora e nunca guardados.
        // Mesmo módulo e mesmo prefixo da página; antes de `results/{period?}` não há colisão.
        Route::get('classes/{class}/analise-avaliacao/documento', [AssessmentAnalysisDocumentController::class, 'show'])
            ->middleware('module:advanced_analytics')
            ->name('assessment-analysis.document');
        Route::get('classes/{class}/analise-avaliacao/documento/pdf', [AssessmentAnalysisDocumentController::class, 'pdf'])
            ->middleware('module:advanced_analytics')
            ->name('assessment-analysis.document.pdf');
        Route::get('classes/{class}/results/{period?}', [ResultsController::class, 'show'])->name('results.show');

        // Pautas de Avaliação — one view, not three: quantitativo, apreciação
        // qualitativa por domínio e classificação (sugerida vs. decidida) num
        // único ecrã, sem seletor de "modo". Ocultar grupos é apresentação; os
        // dados enviados nunca mudam com o que o professor esconde (§ briefing).
        Route::get('avaliacao/pautas', [EvaluationSheetController::class, 'index'])->name('evaluation-sheets.index');

        // Guardar uma pauta, e reler as que já foram guardadas.
        //
        // Declaradas ANTES do wildcard `pauta-avaliacao/{period?}` logo abaixo,
        // que de outra forma engoliria «historico» e iria procurar um período
        // com esse ulid — exatamente a armadilha que já obrigou
        // `results/quadro-sintese` a subir acima do seu próprio wildcard.
        Route::post('classes/{class}/pauta-avaliacao/{period}/guardar', [EvaluationSheetHistoryController::class, 'store'])->name('evaluation-sheets.store');
        // A apreciação de UM domínio, decidida pelo professor. Endereçada pelo
        // ALUNO e pelo DOMÍNIO, nunca pela linha que a guarda: um domínio sobre
        // o qual ninguém se pronunciou ainda não tem linha nenhuma, e a primeira
        // decisão não pode ficar à espera de uma (§3.3).
        Route::post('classes/{class}/pauta-avaliacao/{period}/dominios/{enrollment}/{domain}', [EvaluationSheetDomainDecisionController::class, 'store'])
            ->name('evaluation-sheets.domain-decision');
        Route::get('classes/{class}/pauta-avaliacao/historico', [EvaluationSheetHistoryController::class, 'history'])->name('evaluation-sheets.history');
        // Comparar momentos consolidados (só leitura). ANTES de `historico/{export}`, que de outra forma engoliria «comparar».
        Route::get('classes/{class}/pauta-avaliacao/historico/comparar', [EvaluationSheetCompareController::class, 'show'])->name('evaluation-sheets.compare');
        // Retificar um momento histórico: cria a versão seguinte, com motivo, e
        // preserva a anterior (product-direction §3.4).
        Route::post('classes/{class}/momentos/{moment}/retificar', [AssessmentMomentController::class, 'rectify'])->name('assessment-moments.rectify');
        // Anular a versão em vigor, com motivo: nada se apaga, e o momento deixa
        // de contar como consolidado.
        Route::post('classes/{class}/momentos/{moment}/anular', [AssessmentMomentController::class, 'annul'])->name('assessment-moments.annul');
        // A avaliação contínua do Quadro Síntese preservada num final do ano:
        // leitura do documento congelado, dentro do histórico da Pauta.
        Route::get('classes/{class}/momentos/{moment}/avaliacao-continua', [EvaluationSheetHistoryController::class, 'synthesis'])->name('assessment-moments.synthesis');
        // O ficheiro de um registo. Declarada ANTES de `historico/{export}` por
        // higiene, e deliberadamente FORA de `module:inovar_export`: um registo
        // já criado continua a ser da escola, e um plano que muda não pode
        // trancar a porta do que já foi exportado. A autorização real está no
        // controlador — turma visível, registo desta turma, ficheiro existente.
        Route::get('classes/{class}/pauta-avaliacao/historico/{export}/ficheiro', [EvaluationSheetHistoryController::class, 'download'])->name('evaluation-sheets.download');
        // UM MOMENTO GUARDADO, em CSV e em Excel — ficheiros do Lapispro, para
        // arquivo e leitura humana, e nunca a grelha do Inovar. Gerados só a
        // partir do payload congelado; o controlador que os serve não recebe o
        // construtor da pauta e por isso não tem como chegar ao presente (§16).
        //
        // FORA de `module:inovar_export` pela mesma razão que o download acima:
        // um momento já guardado continua a ser da escola.
        Route::get('classes/{class}/pauta-avaliacao/historico/{export}/csv', [EvaluationSheetSnapshotExportController::class, 'csv'])->name('evaluation-sheets.snapshot.csv');
        Route::get('classes/{class}/pauta-avaliacao/historico/{export}/xlsx', [EvaluationSheetSnapshotExportController::class, 'xlsx'])->name('evaluation-sheets.snapshot.xlsx');
        // A GRELHA PARA IMPRIMIR DE UM MOMENTO GUARDADO — pré-visualização. Lida só
        // do payload congelado, como o CSV e o Excel acima, e pelas mesmas portas.
        Route::get('classes/{class}/pauta-avaliacao/historico/{export}/impressao', [EvaluationSheetGridDocumentController::class, 'snapshot'])->name('evaluation-sheets.snapshot.grid-document');
        // O MESMO MOMENTO EM PDF, do mesmo payload e pelas mesmas portas.
        Route::get('classes/{class}/pauta-avaliacao/historico/{export}/impressao/pdf', [EvaluationSheetGridDocumentController::class, 'snapshotPdf'])->name('evaluation-sheets.snapshot.grid-document.pdf');
        Route::get('classes/{class}/pauta-avaliacao/historico/{export}', [EvaluationSheetHistoryController::class, 'snapshot'])->name('evaluation-sheets.snapshot');

        // O CSV e o Excel da pauta do período que está a ser visto. Declarados
        // ANTES do wildcard `pauta-avaliacao/{period?}` pela mesma razão que
        // «historico» o é — «csv» não é um ulid de período e não pode ser lido
        // como um.
        //
        // NÃO é «Preparar exportação para o Inovar» (§6): aquela produz a
        // grelha da escola a partir de uma pauta guardada e deixa registo no
        // histórico; esta é uma leitura de dados, aqui e agora, sem snapshot.
        // A grelha factual da turma para imprimir, a partir da pauta de hoje:
        // pré-visualização. Mesma razão para estar antes do wildcard — «impressao»
        // não é um ulid de período. O período é obrigatório (a ligação sai sempre
        // do período que está a ser visto) e o momento vai em `?momento=`.
        Route::get('classes/{class}/pauta-avaliacao/impressao/{period}', [EvaluationSheetGridDocumentController::class, 'live'])->name('evaluation-sheets.grid-document');
        // O MESMO DOCUMENTO EM PDF, com as mesmas opções e o mesmo momento.
        Route::get('classes/{class}/pauta-avaliacao/impressao/{period}/pdf', [EvaluationSheetGridDocumentController::class, 'livePdf'])->name('evaluation-sheets.grid-document.pdf');
        // O PACOTE DE REUNIÃO: um ZIP com a Pauta, o Mapa de Medidas e (no Pro) a Análise,
        // para o professor levar os dados para uma reunião de avaliação sem depender da rede
        // da escola. ANTES do wildcard `pauta-avaliacao/{period?}` pela mesma razão que as
        // rotas de «impressao» e «csv» — «pacote-reuniao» não é um ulid de período. O período
        // é obrigatório e o momento vai em `?momento=`, como na grelha.
        Route::get('classes/{class}/pauta-avaliacao/pacote-reuniao/{period}', EvaluationSheetMeetingPackageController::class)->name('evaluation-sheets.meeting-package');
        Route::get('classes/{class}/pauta-avaliacao/csv/{period?}', [EvaluationSheetCsvExportController::class, 'csv'])->name('evaluation-sheets.csv');
        Route::get('classes/{class}/pauta-avaliacao/xlsx/{period?}', [EvaluationSheetCsvExportController::class, 'xlsx'])->name('evaluation-sheets.xlsx');

        // «Preparar exportação para o Inovar», a partir da própria Pauta.
        //
        // A capability é a que já existe — nenhuma nova (§ briefing). O fluxo
        // antigo `exports.inovar.*` continua exatamente onde estava e não é
        // tocado por nada disto.
        Route::middleware(['module:inovar_export', 'usage:import_export'])->group(function () {
            Route::get('classes/{class}/pauta-avaliacao/inovar/{period}', [EvaluationSheetInovarExportController::class, 'create'])->name('evaluation-sheets.inovar.create');
            Route::post('classes/{class}/pauta-avaliacao/inovar/{period}', [EvaluationSheetInovarExportController::class, 'store'])->name('evaluation-sheets.inovar.store');
            // Confirmar TERMINA NUM REDIRECT, não num ficheiro: ao contrário do
            // fluxo antigo, aqui o ficheiro fica, e o que o professor precisa
            // de receber é o registo no histórico.
            // Responder a uma linha por identificar, e voltar a ver o que
            // passaria a ser escrito. Declarada ANTES de `{token}` porque
            // «correspondencias» não é um token e não pode ser lido como um.
            Route::post('classes/{class}/pauta-avaliacao/inovar/{period}/{token}/correspondencias', [EvaluationSheetInovarExportController::class, 'resolve'])->name('evaluation-sheets.inovar.resolve');
            Route::post('classes/{class}/pauta-avaliacao/inovar/{period}/{token}', [EvaluationSheetInovarExportController::class, 'confirm'])->name('evaluation-sheets.inovar.confirm');
        });

        Route::get('classes/{class}/pauta-avaliacao/{period?}', [EvaluationSheetController::class, 'show'])->name('evaluation-sheets.show');

        // The decision layer (§7): propose from the engine, then the teacher confirms.
        Route::get('classes/{class}/classifications/{period?}', [ClassificationController::class, 'show'])->name('classifications.show');
        Route::post('classes/{class}/classifications/{period}/propose', [ClassificationController::class, 'propose'])->name('classifications.propose');
        Route::post('classes/{class}/classifications/{period}/publish', [ClassificationController::class, 'publish'])->name('classifications.publish');
        // The decision is identified by WHOSE it is — this student, this period,
        // this scope — and not by the row that happens to store it. A period
        // whose proposals were never generated has no row yet, and the teacher's
        // classification must not wait on one; this opens it and confirms
        // through the same service either way.
        Route::post('classes/{class}/classifications/{period}/{enrollment}/decide', [ClassificationController::class, 'decide'])
            ->name('classifications.decide');
        // Correcting a decision that is already published. Not the class's
        // `update` gate: the head of an institution rectifies once the period is
        // closed even without teaching the class — the classification's policy decides.
        Route::post('classes/{class}/classifications/{period}/{enrollment}/rectify', [ClassificationController::class, 'rectify'])
            ->name('classifications.rectify');
        // The dialog's history and external-communication warning, on demand.
        Route::get('classes/{class}/classifications/{classification}/rectification', [ClassificationController::class, 'rectification'])
            ->name('classifications.rectification');
        // The head's way to those same classifications for a class they do not teach:
        // a page of its own, closed periods only (`SchoolClassPolicy::reviewRectifications`).
        Route::get('retificacoes', [ClassificationRectificationController::class, 'index'])->name('classifications.rectifications.index');
        // A direção: as aulas fechadas de uma turma, para anular um «Lecionada» (0.194.0). Sem detalhes
        // reservados. ANTES de `{period}`, senão «aulas» seria lido como um período.
        Route::get('classes/{class}/retificacoes/aulas', [LessonAnnulmentController::class, 'index'])->name('lessons.annulments.index');
        // A direção: as autorizações excecionais de uma turma que não leciona (E09). Só o necessário para decidir:
        // alunos que saíram, datas, autorizações e o seu histórico (`SchoolClassPolicy::grantEnrollmentExceptions`).
        Route::get('classes/{class}/enrollment-exceptions', [EnrollmentExceptionController::class, 'index'])->name('classes.enrollment-exceptions.index');
        Route::get('classes/{class}/retificacoes/{period}', [ClassificationRectificationController::class, 'show'])->name('classifications.rectifications.show');
    });

    // As URLs da pauta de classificações antiga (`pautas.*`), que a Pauta de
    // Avaliação absorveu. Continuam a responder — um bookmark de um professor
    // não deixa de ser válido só porque o ecrã mudou de sítio (§8, §9).
    //
    // DELIBERADAMENTE FORA de `module:reports` e de `module:results`. Um
    // redirect não mostra nada e não decide nada: quem aplica o seu próprio
    // gate é o DESTINO, que vive dentro de `module:results` e recusa lá se for
    // caso disso. Se estas ficassem debaixo de `module:reports`, uma escola
    // sem o módulo de relatórios veria um 403 no caminho para um ecrã que tem
    // todo o direito de abrir — e o bookmark aterraria no sítio errado por uma
    // razão que já não é a sua. Continuam, isso sim, dentro do grupo
    // autenticado e com tenant resolvido: nada disto é público.
    //
    // O `{class}` é preservado no destino — `Route::redirect()` substitui os
    // parâmetros do URL de origem no de destino, por isso a turma que estava
    // no bookmark é a turma que se abre.
    Route::redirect('reports/pautas', '/avaliacao/pautas');
    Route::redirect('classes/{class}/report', '/classes/{class}/pauta-avaliacao');
    Route::redirect('classes/{class}/report/export', '/classes/{class}/pauta-avaliacao/csv');

    // Relatórios (§53). O relatório DOCUMENTO — secções, um autor, um rascunho
    // que se finaliza e se exporta. A pauta, que já viveu neste módulo como
    // `pautas.*`, é hoje a Pauta de Avaliação e vive em Avaliação
    // (`evaluation-sheets.*`, dentro de `module:results`).
    Route::middleware(['module:reports', 'usage:reports', 'school-class'])->group(function () {
        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');

        // Every literal segment is declared before `reports/{report}`, or it
        // would be swallowed as an (invalid) report ulid.
        Route::get('reports/novo', [ReportController::class, 'create'])->name('reports.create');
        Route::post('reports', [ReportController::class, 'store'])->name('reports.store');
        Route::get('reports/contexto/{class}', [ReportController::class, 'context'])->name('reports.context');

        // Documentos da turma: gerados na hora a partir dos registos, NÃO um
        // relatório persistido (sem linha em `reports`, sem rascunho, sem
        // cópia guardada). `module:interventions` porque lê Estratégias e
        // Medidas — ambos os módulos estão no plano Base. Antes de
        // `reports/{report}`, ou «turma» seria apanhado como ulid inválido.
        Route::middleware('module:interventions')->group(function () {
            Route::get('reports/turma/mapa-de-medidas', [ClassMeasuresMapController::class, 'index'])->name('reports.measures-map.index');
            Route::get('reports/turma/{class}/mapa-de-medidas', [ClassMeasuresMapController::class, 'show'])->name('reports.measures-map.show');
            Route::get('reports/turma/{class}/mapa-de-medidas/pdf', [ClassMeasuresMapController::class, 'pdf'])->name('reports.measures-map.pdf');
        });

        // Modelos (§25). Declared before `reports/{report}`, or «modelos» would
        // be swallowed as an (invalid) report ulid.
        Route::get('reports/modelos', [ReportTemplateController::class, 'index'])->name('reports.templates.index');
        Route::post('reports/modelos', [ReportTemplateController::class, 'store'])->name('reports.templates.store');
        Route::get('reports/modelos/{template}', [ReportTemplateController::class, 'edit'])->name('reports.templates.edit');
        Route::put('reports/modelos/{template}', [ReportTemplateController::class, 'update'])->name('reports.templates.update');
        Route::post('reports/modelos/{template}/duplicar', [ReportTemplateController::class, 'duplicate'])->name('reports.templates.duplicate');

        // The report document itself. Last, so the wildcard cannot shadow the
        // literal segments above.
        Route::get('reports/{report}', [ReportController::class, 'show'])->name('reports.show');
        Route::put('reports/{report}', [ReportController::class, 'update'])->name('reports.update');
        Route::delete('reports/{report}', [ReportController::class, 'destroy'])->name('reports.destroy');
        Route::post('reports/{report}/gerar', [ReportController::class, 'regenerate'])->name('reports.regenerate');
        // §37: after this the document is fixed. There is no route back —
        // correcting a finished report means deriving a new one (§32).
        Route::post('reports/{report}/finalizar', [ReportController::class, 'finalize'])->name('reports.finalize');
        Route::post('reports/{report}/derivar', [ReportController::class, 'derive'])->name('reports.derive');
        Route::post('reports/{report}/momento', [ReportController::class, 'updateMoment'])->name('reports.moment');
        // §18: the draft's arrangement, kept for next time. Structure only.
        Route::post('reports/{report}/guardar-modelo', [ReportTemplateController::class, 'storeFromReport'])
            ->name('reports.templates.from-report');
        // The logo frozen INTO this report — served from the private disk by an
        // authorizing controller, exactly as the live one is (§39, §65).
        Route::get('reports/{report}/logotipo', [ReportController::class, 'logo'])->name('reports.logo');

        // §47: two formats, one content. GETs the browser can follow on its
        // own — a binary response cannot come back through an Inertia visit.
        Route::get('reports/{report}/pdf', [ReportExportController::class, 'pdf'])->name('reports.export.pdf');
        Route::get('reports/{report}/word', [ReportExportController::class, 'docx'])->name('reports.export.docx');

        // One section at a time (§44) — edit, regenerate from today's data,
        // restore the last automatic text, reorder.
        Route::put('reports/{report}/seccoes/ordem', [ReportSectionController::class, 'reorder'])->name('reports.sections.reorder');
        Route::put('reports/{report}/seccoes/{section}', [ReportSectionController::class, 'update'])->name('reports.sections.update');
        Route::post('reports/{report}/seccoes/{section}/gerar', [ReportSectionController::class, 'regenerate'])->name('reports.sections.regenerate');
        Route::post('reports/{report}/seccoes/{section}/restaurar', [ReportSectionController::class, 'restore'])->name('reports.sections.restore');

        // «Aperfeiçoar redação» (§4 do brief de IA). Rate limited per user AND
        // per organization: one teacher holding down a button cannot spend the
        // school's budget, and thirty teachers each within their own limit still
        // cannot (§28).
        //
        // THE CEILING MOVED INTO `AiGateway` with the AI-complete slice, and
        // the route throttle came off with it. The gateway limits the
        // `ai_reports` capability per user and per organization, on the same
        // numbers, and also for a job or a command where there is no middleware
        // stack. Keeping both would have counted every request twice and halved
        // the ceiling (ai-core contract §6).
        Route::post('reports/{report}/seccoes/{section}/aperfeicoar', [ReportRewriteController::class, 'store'])
            ->name('reports.sections.rewrite');
    });

    // Evolução do Aluno — one student's year, read forwards. A VIEW, not a
    // document: Relatórios already produces the document, and this feeds it
    // without replacing it (§3 do brief).
    Route::middleware(['module:student_progress', 'usage:assessment', 'school-class'])->group(function () {
        Route::get('evolucao', [StudentProgressController::class, 'index'])->name('student-progress.index');
        Route::get('classes/{class}/evolucao', [StudentProgressController::class, 'show'])->name('student-progress.class');
        // Through the ENROLMENT, never a student id: a result belongs to the
        // (student, class) pair, and a student who left still has a year (§58).
        Route::get('classes/{class}/evolucao/{enrollment}', [StudentProgressController::class, 'student'])->name('student-progress.student');
        // Print/PDF (HTML+CSS print, no server-side engine) — one document
        // whose composition adapts to `Entitlements`, never a second engine.
        // Same guards, same binding, same tenancy as the panel above.
        Route::get('classes/{class}/evolucao/{enrollment}/imprimir', [StudentProgressController::class, 'print'])->name('student-progress.print');
        // «Sugestão de estratégia (IA)» (§13). Gated by `ai_strategies` inside
        // the suggester, on the server.
        //
        // NO `throttle:` MIDDLEWARE ANY MORE, and its removal is part of the
        // migration onto the gateway rather than a relaxation. `AiGateway`
        // rate-limits the `ai_strategies` capability itself, per user and per
        // organization, because it also has to work for a job or a command
        // where there is no middleware stack. Leaving the route throttle on
        // would count every request twice and halve the ceiling (ai-core
        // contract §6).
        Route::post('classes/{class}/evolucao/{enrollment}/sugestao-estrategia', [StudentProgressController::class, 'suggestStrategy'])
            ->name('student-progress.suggest-strategy');

        // «Síntese de acompanhamento (IA)» — a reading of the Evolução this
        // page already computed. A POST for the same reason «Analisar com IA»
        // is one: it spends money, and must not be repeatable by a refresh or
        // prefetchable by a browser. It is still a READ — no endpoint anywhere
        // accepts a synthesis back.
        Route::post('classes/{class}/evolucao/{enrollment}/sintese-ia', [StudentProgressController::class, 'synthesise'])
            ->name('student-progress.synthesise');

        // «Analisar evolução com IA» — one student's assessment results. A POST
        // for the same reasons; it writes nothing.
        Route::post('classes/{class}/evolucao/{enrollment}/analise-ia', StudentResultsAnalysisController::class)
            ->name('student-progress.analyse-results');
    });

    // Records — the teacher's logbook (§14). Qualitative evidence, never a grade.
    Route::middleware(['module:records', 'usage:records', 'school-class'])->group(function () {
        Route::get('records', [RecordConsultationController::class, 'index'])->name('records.index');
        // «Registar» — o atalho do manifesto (telemóvel). Leva à turma quando é
        // inequívoca, senão pergunta; nunca leva dados pessoais no endereço.
        Route::get('registar', [QuickRecordController::class, 'show'])->name('records.quick');
        Route::post('records/acompanhamento/confirmacoes', [RecordConsultationController::class, 'confirm'])->name('records.followup.confirm');
        Route::delete('records/acompanhamento/confirmacoes/{confirmation}', [RecordConsultationController::class, 'undo'])->name('records.followup.undo');
        Route::get('classes/{class}/records', [EvidenceController::class, 'show'])->name('records.show');
        Route::get('classes/{class}/records/homework-batch', [EvidenceController::class, 'homeworkBatch'])->name('records.homework-batch.show');
        Route::put('classes/{class}/records/homework-batch', [EvidenceController::class, 'updateHomeworkBatch'])->name('records.homework-batch.update');
        Route::delete('classes/{class}/records/homework-batch', [EvidenceController::class, 'destroyHomeworkBatch'])->name('records.homework-batch.destroy');
        Route::post('classes/{class}/records', [EvidenceController::class, 'store'])->name('records.store');
        Route::post('classes/{class}/records/desfazer', [EvidenceController::class, 'undo'])->name('records.undo');
        Route::put('records/{record}', [EvidenceController::class, 'update'])->name('records.update');
        Route::delete('records/{record}', [EvidenceController::class, 'destroy'])->name('records.destroy');
        // A advertência (G2) e os factos que a motivaram: decisão do professor, nunca automática.
        Route::get('records/{record}/advertencia/factos', [EvidenceController::class, 'warningFacts'])->name('records.warning.facts');
        Route::post('records/{record}/advertencia/factos', [EvidenceController::class, 'linkWarningFacts'])->name('records.warning.link');
        Route::delete('records/{record}/advertencia/factos/{fact}', [EvidenceController::class, 'unlinkWarningFact'])->name('records.warning.unlink');
        // «Preparar comunicação»: um rascunho para copiar, nunca guardado nem enviado.
        Route::get('records/{record}/comunicacao', [RecordCommunicationController::class, 'show'])->name('records.communication');

        // «Aperfeiçoar redação» on the disciplinary occurrence description
        // (SUP-U8FMAE). Same capability as Relatórios (`ai_reports`) — the
        // gateway itself applies the rate limit and quota per user AND per
        // organization, so no route throttle belongs here either (ai-core
        // contract §6).
        Route::post('classes/{class}/records/aperfeicoar-descricao', [IncidentDescriptionRewriteController::class, 'store'])
            ->name('records.incident.rewrite');
    });

    // Self-assessment (§15). Compared with the calculated grade, never summed in.
    Route::middleware(['module:self_assessments', 'usage:assessment', 'school-class'])->group(function () {
        Route::get('self-assessments', [SelfAssessmentController::class, 'index'])->name('self-assessments.index');
        Route::get('classes/{class}/self-assessments/{period?}', [SelfAssessmentController::class, 'show'])->name('self-assessments.show');
        // A new self-assessment with the class's current criteria, and the wording of
        // the reflection questions. Both before the {period}/{enrollment} routes.
        Route::post('classes/{class}/self-assessments/renew', [SelfAssessmentController::class, 'renew'])->name('self-assessments.renew');
        Route::put('classes/{class}/self-assessments/questions', [SelfAssessmentController::class, 'updateQuestions'])->name('self-assessments.questions.update');
        // Must come before the {enrollment} wildcard routes below, or "links" and
        // "cards" would be swallowed as (invalid) enrollment ulids. Gated by its
        // own module — the base plan keeps self_assessments (the teacher fills it
        // in an interview) but not the student's own, no-login way in.
        Route::middleware('module:self_assessment_links')->group(function () {
            // Kept out of the browser's cache: the page carries every student's code.
            Route::get('classes/{class}/self-assessments/{period}/links', [SelfAssessmentController::class, 'links'])
                ->middleware(KeepOutOfCaches::class)
                ->name('self-assessments.links');
            Route::post('classes/{class}/self-assessments/{period}/cards', [SelfAssessmentController::class, 'issueCards'])
                ->name('self-assessments.cards.issue');
            Route::post('classes/{class}/self-assessments/{period}/cards/{enrollment}', [SelfAssessmentController::class, 'reissueCard'])
                ->name('self-assessments.cards.reissue');
            Route::delete('classes/{class}/self-assessments/{period}/cards/{enrollment}', [SelfAssessmentController::class, 'revokeCard'])
                ->name('self-assessments.cards.revoke');
            Route::post('classes/{class}/self-assessments/{period}/cards/{enrollment}/reopen', [SelfAssessmentController::class, 'reopenCard'])
                ->name('self-assessments.cards.reopen');
        });
        Route::get('classes/{class}/self-assessments/{period}/{enrollment}', [SelfAssessmentController::class, 'edit'])->name('self-assessments.edit');
        Route::post('classes/{class}/self-assessments/{period}/{enrollment}', [SelfAssessmentController::class, 'store'])->name('self-assessments.store');
    });

    // «Consultar medidas e adaptações»: o referencial das medidas universais, seletivas e
    // adicionais e das adaptações ao processo de avaliação, só para ler. FORA de
    // `module:accompaniment` de propósito: o catálogo é o das Estratégias e Medidas, e o módulo
    // `interventions` está em todos os planos, Base incluído. Sem aluno, turma nem formulários.
    Route::middleware('module:interventions')->get('medidas-e-adaptacoes', [MeasuresReferenceController::class, 'index'])->name('measures-reference.index');

    // Interventions (§14): what the teacher did, for a student, a group or the
    // whole class — never part of the calculation. PATCH stays the light
    // status-only action so the quick "Concluir" button does not have to
    // resend the whole record; PUT is the full edit.
    Route::middleware(['module:interventions', 'usage:interventions', 'school-class'])->group(function () {
        Route::get('interventions', [InterventionController::class, 'index'])->name('interventions.index');
        Route::get('classes/{class}/interventions', [InterventionController::class, 'show'])->name('interventions.show');
        Route::post('classes/{class}/interventions', [InterventionController::class, 'store'])->name('interventions.store');
        Route::post('classes/{class}/interventions/bulk-status', [InterventionController::class, 'bulkStatus'])->name('interventions.bulk-status');
        Route::put('interventions/{intervention}', [InterventionController::class, 'update'])->name('interventions.update');
        Route::patch('interventions/{intervention}', [InterventionController::class, 'updateStatus'])->name('interventions.status.update');
        Route::get('interventions/{intervention}/desde-o-inicio', [MeasureMonitoringController::class, 'forClass'])->name('interventions.since-start');
        // E17, P3: leitura da camada analítica, com o módulo dela, como a Análise.
        Route::get('interventions/{intervention}/antes-e-depois', [MeasureMonitoringController::class, 'comparison'])
            ->middleware('module:advanced_analytics')
            ->name('interventions.comparison');
        Route::get('interventions/{intervention}/apoio-revisao', [MeasureMonitoringController::class, 'reviewContext'])->name('interventions.review-context');
        Route::post('interventions/{intervention}/reviews', [InterventionController::class, 'addReview'])->name('interventions.reviews.store');
        Route::delete('interventions/{intervention}', [InterventionController::class, 'destroy'])->name('interventions.destroy');
        Route::delete('interventions/{intervention}/batch', [InterventionController::class, 'destroyBatch'])->name('interventions.batch.destroy');
    });

    // Leaving is not an "Equipa" action — any member, on any plan, must be
    // able to leave any institutional organization they belong to, so this
    // sits outside the `module:institution_admin` group below (which exists
    // to keep a Base/Pro organization out of governance features it hasn't
    // paid for; leaving isn't one of those).
    Route::post('organizations/leave', [OrganizationMembershipController::class, 'leave'])
        ->name('organizations.leave');

    // "Exportar os meus dados" (Fatia 4, §20/§52) — every plan, not gated by
    // any module: this is portability, not a paid feature.
    Route::get('data-exports', [DataExportController::class, 'index'])
        ->middleware('usage:import_export')
        ->name('data-exports.index');
    Route::post('data-exports', [DataExportController::class, 'store'])
        ->middleware('usage:import_export')
        ->name('data-exports.store');
    Route::get('data-exports/{data_export}', [DataExportController::class, 'download'])
        ->middleware('usage:import_export')
        ->name('data-exports.download');

    // "Importar dados" (Fatia 6) — restoring a backup this same export
    // produces. Deliberately absent from EnsureAccountIsOperational's
    // allow-list: unlike export, a restore is never permitted while the
    // account or the current organization is winding down (§37-38).
    //
    // GATED BY `module:data_backup_restore`, AND THE EXPORT ABOVE IS NOT.
    // The two halves of this page pair are different rows of Matriz Mestre §7
    // and always were: «Exportação dos próprios dados» and «Exportação RGPD»
    // are ticked for every plan — §20 makes portability a property of the
    // platform, not a paid feature. Restoring was Pro and Institucional until
    // it was opened to Base; every plan now holds the key, and it stays on
    // the route so a subscription that lapsed, a suspended one or an explicit
    // lock still closes the wizard. The history of past exports is the part
    // that stays Pro, under `data_backup_history` (DataExportController).
    Route::middleware(['module:data_backup_restore', 'usage:import_export'])->group(function () {
        Route::get('data-imports/create', [DataImportController::class, 'create'])->name('data-imports.create');
        Route::post('data-imports', [DataImportController::class, 'store'])->name('data-imports.store');
        Route::get('data-imports/{data_import}', [DataImportController::class, 'edit'])->name('data-imports.edit');
        Route::post('data-imports/{data_import}/confirm', [DataImportController::class, 'confirm'])->name('data-imports.confirm');
        Route::post('data-imports/{data_import}/subject-choices', [DataImportController::class, 'subjectChoices'])->name('data-imports.subject-choices');
        Route::delete('data-imports/{data_import}', [DataImportController::class, 'destroy'])->name('data-imports.destroy');
    });

    Route::middleware('module:template_sharing')->group(function () {
        Route::get('configuracao/partilhar', [ConfigurationSharingController::class, 'export'])->name('configuration-sharing.export');
        Route::post('configuracao/partilhar', [ConfigurationSharingController::class, 'download'])->name('configuration-sharing.download');
        Route::get('configuracao/importar', [ConfigurationSharingController::class, 'import'])->name('configuration-sharing.import');
        Route::post('configuracao/importar/preview', [ConfigurationSharingController::class, 'preview'])->name('configuration-sharing.preview');
        Route::post('configuracao/importar/confirmar', [ConfigurationSharingController::class, 'confirm'])->name('configuration-sharing.confirm');
    });

    // Equipa (Fatia 3) — an institutional organization's members and pending
    // invitations, owner-only (TeamController, OrganizationInvitationPolicy).
    // Fatia 4 adds removing a member, transferring ownership, and reassigning
    // orphaned classes — still owner-only. The module gate keeps a Base/Pro
    // organization out; it cannot check WHO is asking or the organization's
    // actual TYPE, which is why the policy still runs on every action
    // underneath it.
    // Governação de IA — Institucional only, and gated on its OWN key rather
    // than on `institution_admin`. A school could reasonably have institutional
    // administration without ever turning AI on, and `ai_governance` is what
    // says which. Declared outside the group below for exactly that reason.
    Route::middleware('module:ai_governance')->group(function () {
        Route::get('institution/ia', [InstitutionAiController::class, 'index'])->name('institution.ai');
    });

    Route::middleware('module:institution_admin')->group(function () {
        Route::get('institution', [InstitutionAdminController::class, 'index'])->name('institution.index');
        Route::get('team', [TeamController::class, 'index'])->name('team.index');
        Route::post('team/invitations', [TeamController::class, 'store'])->name('team.invitations.store');
        Route::delete('team/invitations/{invitation}', [TeamController::class, 'destroy'])->name('team.invitations.destroy');
        // No {member} route parameter: `User` carries no `ulid` (nothing has
        // ever needed to address one in a URL before this fatia), so the
        // target travels in the request body instead of exposing a raw
        // sequential id in the path — see TeamController::targetMember().
        Route::delete('team/members', [TeamController::class, 'removeMember'])->name('team.members.destroy');
        Route::post('team/members/transfer-ownership', [TeamController::class, 'transferOwnership'])->name('team.members.transfer-ownership');

        // Organization closure (Fatia 5, §9-§12) — owner-only. The UI lives
        // at institution.index; these mutation paths stay stable.
        Route::post('team/closure', [TeamController::class, 'requestClosure'])->name('organization.closure.request');
        Route::delete('team/closure', [TeamController::class, 'cancelClosure'])->name('organization.closure.cancel');
    });
});

require __DIR__.'/app.php';
require __DIR__.'/settings.php';
require __DIR__.'/admin.php';

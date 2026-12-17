<?php

namespace Tests\Feature\Accompaniment;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O GUARDA: nenhuma rota que leve um `{student}`, um `{accompaniment}`, uma `{timetableActivity}` ou
 * uma `{timetableActivitySession}` entra
 * sem ser classificada (E13, incremento C; docs/domain-model.md §12.4).
 *
 * Compara as rotas REGISTADAS com o inventário abaixo — o que cada uma exige — e
 * com `AccompanimentRouteMatrixTest`, que percorre as que levam alunos ou
 * acompanhamentos contra os atores todos. Uma rota nova com um destes parâmetros e
 * sem lugar aqui faz este teste falhar: quem a acrescenta tem de dizer, ali, quem a
 * pode abrir. Não há maneira silenciosa de saltar a regra — e esconder um botão
 * nunca é autorização.
 */
class AccompanimentRoutesAreClassifiedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Nome da rota → quem a pode abrir (e a política que o diz).
     *
     * @var array<string, string>
     */
    public const INVENTORY = [
        'accompaniment.students.show' => 'quem tem um acompanhamento vigente do aluno — StudentPolicy::viewAccompanied (404 a todos os outros)',
        // O horário do aluno (contributo 1, decisão 5): a mesma porta da ficha. Mostra as horas das
        // turmas atuais do aluno — só as horas (StudentReadingTable::CLASS_TIMETABLE) — e as
        // atividades externas com dia e hora; nunca abre a turma nem as aulas.
        'accompaniment.students.schedule' => 'quem tem um acompanhamento vigente do aluno — StudentPolicy::viewAccompanied (404 a todos os outros)',
        // O perfil pedagógico (§10.20): interesses, potencialidades e atividades extraescolares.
        // Lê-o e escreve-o quem trabalha HOJE com o aluno — acompanhamento vigente ou uma turma ativa
        // do aluno que leciona (não como observador). A matriz está em PedagogicalProfileRouteMatrixTest.
        'accompaniment.students.profile.edit' => 'quem acompanha hoje o aluno ou leciona uma turma ativa dele — StudentPolicy::keepPedagogicalProfile (404 a todos os outros)',
        'accompaniment.students.profile.update' => 'idem — StudentPolicy::keepPedagogicalProfile; a autorização corre antes da validação (404 sem eco)',
        // A caderneta pedagógica (§10.22): abre-a quem trabalha HOJE com o aluno (acompanhamento
        // vigente ou turma ativa que leciona, sem ser observador) ou quem lá tem registos seus; o que
        // cada um lê é o âmbito de cada registo (StudentNotebookReader). Só o autor muda um registo.
        // A matriz está em StudentNotebookRouteMatrixTest.
        'accompaniment.students.notebook.index' => 'quem trabalha hoje com o aluno, ou o autor de registos vivos — StudentPolicy::openStudentNotebook (404 a todos os outros)',
        'accompaniment.students.notebook.store' => 'quem trabalha hoje com o aluno — StudentPolicy::writeStudentNotebook; a autorização corre antes da validação (404 sem eco)',
        'accompaniment.students.notebook.update' => 'o autor do registo deste aluno — StudentPolicy::openStudentNotebook + StudentNotebookEntryPolicy::update (404 aos outros); sem relação hoje, só estreita a partilha',
        'accompaniment.students.notebook.destroy' => 'o autor do registo deste aluno — StudentPolicy::openStudentNotebook + StudentNotebookEntryPolicy::delete (404 aos outros); soft delete',
        'accompaniment.students.identification.edit' => 'o próprio numa conta pessoal, com acompanhamento vigente de um aluno sem turmas — StudentPolicy::editIdentification (404 aos outros)',
        'accompaniment.students.identification.update' => 'idem — StudentPolicy::editIdentification',
        'accompaniment.edit' => 'quem acompanha, enquanto vigente — AccompanimentPolicy::updateContent (404 aos outros)',
        'accompaniment.update' => 'quem acompanha, enquanto vigente — AccompanimentPolicy::updateContent (404 aos outros)',
        'accompaniment.terms.edit' => 'o titular numa conta pessoal; quem atribui numa instituição — AccompanimentPolicy::updateTerms (404 aos outros)',
        'accompaniment.terms.update' => 'idem — AccompanimentPolicy::updateTerms',
        'accompaniment.end' => 'o próprio numa conta pessoal; o responsável numa instituição — AccompanimentPolicy::end (404 aos outros)',
        // Reatribuir (continuidade, §10.19): terminar e criar para outro profissional num só ato.
        'accompaniment.reassign.edit' => 'o responsável de uma instituição, num acompanhamento por terminar — AccompanimentPolicy::reassign (404 aos outros; nunca numa conta pessoal)',
        'accompaniment.reassign' => 'idem — AccompanimentPolicy::reassign; numa transação, sem copiar nada privado',
        // Apoios e diário (incremento D): as rotas com `{timetableActivity}` e `{timetableActivitySession}`
        // são só do AUTOR — as políticas respondem 404 a todos os outros (o responsável, os
        // professores da turma e quem acompanha o mesmo aluno incluídos). O que os outros leem
        // chega-lhes pela página do aluno e pela da turma (StudentReadingTable, `SUPPORT_*`), nunca por estas.
        'accompaniment.supports.update' => 'o autor do apoio — TimetableActivityPolicy::update (404 aos outros)',
        'accompaniment.supports.destroy' => 'o autor do apoio — TimetableActivityPolicy::delete (404 aos outros)',
        'accompaniment.supports.move' => 'o autor do apoio — TimetableActivityPolicy::update (404 aos outros)',
        'accompaniment.supports.copy' => 'o autor do apoio — TimetableActivityPolicy::update (404 aos outros)',
        'accompaniment.diary.sessions.update' => 'o autor da sessão — TimetableActivitySessionPolicy::update (404 aos outros)',
        'timetable-activities.update' => 'o autor da atividade (módulo das aulas) — TimetableActivityPolicy::update (404 aos outros)',
        'timetable-activities.destroy' => 'o autor da atividade (módulo das aulas) — TimetableActivityPolicy::delete (404 aos outros)',
        'timetable-activities.move' => 'o autor da atividade (módulo das aulas) — TimetableActivityPolicy::update (404 aos outros)',
        'timetable-activities.copy' => 'o autor da atividade (módulo das aulas) — TimetableActivityPolicy::update (404 aos outros)',
        'activity-sessions.update' => 'o autor da sessão (módulo das aulas) — TimetableActivitySessionPolicy::update (404 aos outros)',
        // A correção de uma presença é da aula: passa pela turma (ClassWriteAccessMatrixTest).
        'lessons.attendance.correct' => 'quem escreve na turma da aula — LessonPolicy / SchoolClassPolicy::update; o acompanhamento não a abre',
        // Medidas ancoradas no aluno (incremento F): só quem acompanha hoje o aluno; a MESMA
        // `Intervention` não se alcança pelas rotas da turma (404), e as da turma não se
        // alcançam por estas (404).
        'accompaniment.students.measures.index' => 'quem tem um acompanhamento vigente do aluno — StudentPolicy::manageMeasures (404 a todos os outros)',
        'accompaniment.students.measures.store' => 'idem — StudentPolicy::manageMeasures; ancora no acompanhamento vigente de quem cria',
        'accompaniment.measures.update' => 'quem acompanha hoje o aluno, numa medida viva — StudentMeasureAccess::mayWrite (404 aos outros e às medidas da turma)',
        'accompaniment.measures.status' => 'idem — StudentMeasureAccess::mayWrite',
        // «Desde o início desta medida» (§10.1): leitura. Os resultados só a quem leciona a turma (D6).
        'accompaniment.measures.since-start' => 'quem acompanha hoje o aluno — StudentMeasureAccess::mayRead (404 aos outros e às medidas da turma); sem lecionar a turma, só as sessões',
        'interventions.since-start' => 'quem leciona a turma da medida, observadores incluídos — SchoolClassPolicy::view; ancorada no aluno → 404',
        'accompaniment.measures.review-context' => 'quem acompanha hoje o aluno — StudentMeasureAccess::mayRead (404 aos outros e às medidas da turma); exceções só a quem leciona a turma',
        'interventions.review-context' => 'quem leciona a turma da medida — SchoolClassPolicy::view; ancorada no aluno → 404; do Diário só as sessões de quem vê',
        'interventions.comparison' => 'quem leciona a turma da medida e lê resultados com a Análise — MeasureDomainComparison; sem leitura guardada → 404',
        'accompaniment.measures.reviews.store' => 'idem — StudentMeasureAccess::mayWrite',
        'accompaniment.measures.destroy' => 'idem — StudentMeasureAccess::mayWrite',
        'accompaniment.measures.continue' => 'quem acompanha hoje o aluno, numa medida aberta de um acompanhamento terminado — StudentMeasureAccess::mayContinue (404 aos outros)',
        // Continuidade (§10.19): a decisão de transição é a revisão de sempre com uma decisão.
        'accompaniment.measures.transition' => 'quem acompanha hoje o aluno, numa medida aberta de um acompanhamento terminado — StudentMeasureAccess::mayDecideTransition (404 aos outros); uma decisão por transição',
        'interventions.update' => 'quem escreve na turma da medida — SchoolClassPolicy::update; uma medida ancorada no aluno responde 404',
        'interventions.status.update' => 'idem — SchoolClassPolicy::update; ancorada no aluno → 404',
        'interventions.reviews.store' => 'idem — SchoolClassPolicy::update; ancorada no aluno → 404',
        'interventions.destroy' => 'idem — SchoolClassPolicy::update; ancorada no aluno → 404',
        'interventions.batch.destroy' => 'idem — SchoolClassPolicy::update; ancorada no aluno → 404',
        // A fotografia continua a ser da turma: o acompanhamento não a abre.
        'students.photo' => 'quem leciona uma turma ativa do aluno — StudentPolicy::viewPhoto',
        // Corrigir o NOME a partir do painel «Alunos»: quem já o corrige pela turma (leciona, sem ser como
        // observador, uma turma não arquivada em que o aluno está). A matriz está em StudentDirectoryGroupedTest.
        'students.identification.edit' => 'quem escreve na turma do aluno ou o corrige pelo acompanhamento — StudentPolicy::renameFromDirectory (404 aos outros: observadores, colegas, turma arquivada)',
        'students.identification.update' => 'idem — StudentPolicy::renameFromDirectory; a autorização corre antes da validação',
        // Objetivos individuais (EE10, EE11): só quem acompanha HOJE o aluno — StudentGoalPolicy
        // (404 a todos os outros, o responsável e os professores da turma incluídos). Escrever
        // exige ainda a âncora do objetivo em vigor (403 com o motivo a quem já o lê). A matriz
        // está em StudentGoalRouteMatrixTest.
        'accompaniment.goals.create' => 'quem acompanha hoje o aluno — StudentGoalPolicy::create (404 aos outros)',
        'accompaniment.goals.store' => 'idem — StudentGoalPolicy::create',
        'accompaniment.goals.show' => 'quem acompanha hoje o aluno do objetivo — StudentGoalPolicy::view (404 aos outros); a história lê-se reduzida (StudentGoalReader)',
        'accompaniment.goals.edit' => 'quem acompanha hoje o aluno, com a âncora em vigor — StudentGoalPolicy::write',
        'accompaniment.goals.update' => 'idem — StudentGoalPolicy::write',
        'accompaniment.goals.status' => 'idem — StudentGoalPolicy::write; o estado só muda por este pedido',
        'accompaniment.goals.reviews.store' => 'idem — StudentGoalPolicy::write; a revisão nunca muda o estado',
        'accompaniment.goals.observations.store' => 'idem — StudentGoalPolicy::write',
        'accompaniment.goals.observations.destroy' => 'idem, e só o autor da observação (404 aos outros)',
        // Continuidade (§10.19): continuar cria um objetivo NOVO; o original não muda.
        'accompaniment.goals.continue' => 'quem acompanha hoje o aluno, num objetivo que é história e cujo texto lê — StudentGoalPolicy::continue (404 aos outros; 403 com o motivo a quem só o consulta)',
        // Etiquetas do diário (decisão 4): uma etiqueta PESSOAL é só do seu dono — DiaryTagPolicy
        // responde 404 a todos os outros (o responsável incluído); uma do sistema marca-se (favorita,
        // escondida) por cada um e nunca se edita (403). A matriz está em DiaryTagRouteMatrixTest.
        'accompaniment.diary-tags.update' => 'o dono da etiqueta pessoal — DiaryTagPolicy::update (404 aos outros; 403 numa do sistema)',
        'accompaniment.diary-tags.archive' => 'idem — DiaryTagPolicy::update',
        'accompaniment.diary-tags.restore' => 'idem — DiaryTagPolicy::update',
        'accompaniment.diary-tags.preference' => 'qualquer pessoa numa do sistema; só o dono numa pessoal — DiaryTagPolicy::use (404 aos outros)',
        // Banco de recursos e estratégias (EE17, §10.24): um recurso PRIVADO é só do seu dono —
        // PedagogicalResourcePolicy responde 404 a todos os outros (o responsável incluído); um
        // partilhado com a escola lê-se e marca-se por cada membro e só o dono o altera (403). A
        // matriz está em PedagogicalResourceRouteMatrixTest.
        'accompaniment.resources.edit' => 'o dono do recurso — PedagogicalResourcePolicy::update (404 aos outros; 403 a quem o lê partilhado)',
        'accompaniment.resources.update' => 'idem — PedagogicalResourcePolicy::update',
        'accompaniment.resources.archive' => 'idem — PedagogicalResourcePolicy::update',
        'accompaniment.resources.restore' => 'idem — PedagogicalResourcePolicy::update',
        'accompaniment.resources.share' => 'idem — PedagogicalResourcePolicy::update; partilhar só numa instituição',
        'accompaniment.resources.favourite' => 'o dono, ou qualquer membro num recurso partilhado com a escola — PedagogicalResourcePolicy::use (404 aos outros)',
        // Sínteses de avaliação (contributo 1, decisão 1): relatórios do motor de sempre, ancorados
        // no aluno. Ler, exportar e derivar — quem acompanha HOJE o aluno; escrever — só o autor,
        // enquanto acompanha (ReportPolicy). 404 a todos os outros. A matriz está em
        // SynthesisRouteMatrixTest; as rotas `reports/{report}` nunca resolvem uma síntese.
        'accompaniment.syntheses.options' => 'quem acompanha hoje o aluno — StudentAccess::currentAccompaniment (404 aos outros); as medidas e os objetivos que a síntese dele levaria',
        'accompaniment.syntheses.store' => 'quem acompanha hoje o aluno — StudentAccess::currentAccompaniment (404 aos outros)',
        'accompaniment.syntheses.show' => 'quem acompanha hoje o aluno da síntese — ReportPolicy::view (404 aos outros, também a quem deixou de acompanhar)',
        'accompaniment.syntheses.pdf' => 'idem — ReportPolicy::export; auditado sem nomes',
        'accompaniment.syntheses.docx' => 'idem — ReportPolicy::export; auditado sem nomes',
        'accompaniment.syntheses.derive' => 'idem — ReportPolicy::derive; o rascunho novo é de quem deriva',
        'accompaniment.syntheses.regenerate' => 'o autor, enquanto acompanha, num rascunho — ReportPolicy::update (403 a quem lê; 404 aos outros)',
        'accompaniment.syntheses.finalize' => 'idem — ReportPolicy::finalize',
        'accompaniment.syntheses.destroy' => 'idem, só o rascunho — ReportPolicy::delete',
        'accompaniment.syntheses.sections.update' => 'idem — ReportPolicy::update; a secção tem de ser desta síntese (404)',
        'accompaniment.syntheses.sections.restore' => 'idem — ReportPolicy::update',
        // «Colaboração» (0.242.0): as rotas dos pedidos saíram da área (`/colaboracao`, atrás de
        // `module:collaboration`) mas continuam neste inventário, porque levam um aluno ou um
        // pedido; a matriz por plano está em CollaborationCapabilityMatrixTest.
        // Pedidos de colaboração (E14): criar exige alcançar o aluno como professor da turma SEM
        // ser observador, ou como quem o acompanha hoje (CollaborationRequestAccess) — 404 aos
        // outros, observadores e responsável incluídos. Um pedido lê-o só quem é parte dele
        // (CollaborationRequestPolicy::view, 404 aos outros); agir exige a ação permitida agora
        // (403 com o motivo a quem é parte). A matriz está em CollaborationRequestRouteMatrixTest.
        'collaboration.requests.create' => 'quem leciona uma turma do aluno sem ser observador (inscrição ativa) ou o acompanha hoje — CollaborationRequestAccess::contextClasses/contextAccompaniments (404 aos outros); o `elemento` só conta se for dessa turma e quem pede o puder ver',
        'collaboration.requests.store' => 'idem; o contexto, o destinatário e a medida validam-se no servidor',
        'collaboration.requests.show' => 'as partes do pedido — CollaborationRequestPolicy::view (404 aos outros); a leitura é a do pedido, nunca do resto do aluno',
        'collaboration.requests.transition' => 'as partes do pedido — CollaborationRequestPolicy::view (404) e ::act (403 com o motivo), também para cancelar o compromisso (quem assumiu) e alterar o prazo (quem pede); deixar a turma, terminar o acompanhamento ou sair corta as ações',
    ];

    /**
     * As rotas da área SEM parâmetro de aluno nem de acompanhamento: nenhuma leva um
     * identificador, e por isso nenhuma é «404 a quem não está relacionado» — leem,
     * todas, só o que é do PRÓPRIO utilizador (ou, para as do responsável, só as
     * atribuições). Uma rota nova sem lugar aqui falha o teste: quem a acrescenta diz
     * o que ela lê e a quem.
     *
     * @var array<string, string>
     */
    public const PARAMETERLESS = [
        'accompaniment.index' => 'Visão geral — qualquer membro com o módulo; lê só o próprio (os seus acompanhamentos vigentes e os seus apoios); o responsável sem acompanhamentos vê só números da gestão',
        'accompaniment.list' => 'Alunos acompanhados — qualquer membro com o módulo; lê só os acompanhamentos do próprio',
        'accompaniment.create' => 'o próprio numa conta pessoal; o responsável numa instituição — AccompanimentPolicy::createOwn / assign',
        'accompaniment.store' => 'idem — AccompanimentPolicy::createOwn / assign',
        // Conta pessoal: procurar entre os alunos da própria conta e ver se já existe um parecido (PossibleStudents).
        // Numa instituição respondem 404 — o profissional navega por turmas, nunca pesquisa a organização.
        'accompaniment.students.search' => 'o próprio numa conta pessoal — AccompanimentPolicy::createOwn; só os alunos a que chega (PossibleStudents); 404 numa instituição',
        'accompaniment.students.possible' => 'idem — só os alunos a que chega; 404 numa instituição',
        'accompaniment.measures' => 'Medidas e adaptações — qualquer membro com o módulo; lê só os alunos que o próprio acompanha hoje',
        'accompaniment.organization' => 'o responsável da instituição — AccompanimentPolicy::viewOrganizationAssignments (403 aos outros); só as atribuições',
        'accompaniment.supports.index' => 'Horários e apoios — qualquer membro com o módulo; lê só os apoios do próprio',
        'accompaniment.supports.store' => 'o próprio — cria apoios na sua agenda; os participantes passam por StudentAccess::maySupport',
        'accompaniment.diary.index' => 'Diário — qualquer membro com o módulo; lê só as sessões do próprio',
        'accompaniment.diary.export' => 'idem — só as sessões do próprio',
        'accompaniment.diary.sessions.store' => 'o próprio — guarda uma sessão de um apoio SEU (a atividade tem de ser dele, senão 404)',
        'accompaniment.goals.index' => 'Objetivos — qualquer membro com o módulo; lê só os objetivos ativos dos alunos que o próprio acompanha hoje',
        'accompaniment.diary-tags.index' => 'Etiquetas — qualquer membro com o módulo; lê só as do sistema e as PRÓPRIAS (nunca as de outra pessoa)',
        'accompaniment.diary-tags.store' => 'o próprio — cria uma etiqueta pessoal sua, privada',
        'accompaniment.resources.index' => 'Biblioteca — qualquer membro com o módulo; lê só os recursos PRÓPRIOS (nunca os de outra pessoa)',
        'accompaniment.resources.shared' => 'Partilhados na escola — qualquer membro de uma instituição com o módulo; lê só os recursos que OUTROS partilharam com a organização (nunca um privado)',
        'accompaniment.resources.options' => 'o seletor do diário e dos objetivos — os recursos próprios e os partilhados com a organização, por arquivar',
        'accompaniment.resources.create' => 'o próprio — o formulário de um recurso seu',
        'accompaniment.resources.store' => 'o próprio — cria um recurso seu, privado',
    ];

    #[Test]
    public function every_parameterless_route_of_the_area_is_classified_and_none_is_left_over(): void
    {
        $actual = [];

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();

            if (! str_starts_with($name, 'accompaniment.') || str_contains($route->uri(), '{')) {
                continue;
            }

            $actual[] = $name;
        }

        $this->assertSame([], array_values(array_diff($actual, array_keys(self::PARAMETERLESS))), 'Rotas da área sem classificação: acrescente-as a PARAMETERLESS e à matriz.');
        $this->assertSame([], array_values(array_diff(array_keys(self::PARAMETERLESS), $actual)), 'PARAMETERLESS nomeia rotas que já não existem.');
    }

    #[Test]
    public function every_route_that_carries_a_student_or_an_accompaniment_is_classified(): void
    {
        $unclassified = [];

        foreach (Route::getRoutes() as $route) {
            if (preg_match('/\{(student|accompaniment|timetableActivity|timetableActivitySession|studentGoal|studentGoalObservation|diaryTag|intervention|synthesis|studentNotebookEntry|collaborationRequest|pedagogicalResource)\??\}/', $route->uri()) !== 1) {
                continue;
            }

            if (! array_key_exists((string) $route->getName(), self::INVENTORY)) {
                $unclassified[] = implode('|', $route->methods()).' '.$route->uri().' ('.($route->getName() ?? 'sem nome').')';
            }
        }

        $this->assertSame([], $unclassified, "Rotas com {student}, {accompaniment}, {timetableActivity} ou {timetableActivitySession} sem classificação.\nAcrescente-as a AccompanimentRoutesAreClassifiedTest::INVENTORY e à matriz.");
    }

    #[Test]
    public function the_inventory_does_not_name_routes_that_no_longer_exist(): void
    {
        $names = collect(Route::getRoutes())->map(fn ($route) => $route->getName())->filter()->all();

        $this->assertSame([], array_values(array_diff(array_keys(self::INVENTORY), $names)));
    }

    #[Test]
    public function every_accompaniment_route_sits_behind_the_module_gate(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'accompaniment.')) {
                continue;
            }

            $this->assertContains('module:accompaniment', $route->gatherMiddleware(), "{$route->getName()} fora do módulo.");
        }
    }
}

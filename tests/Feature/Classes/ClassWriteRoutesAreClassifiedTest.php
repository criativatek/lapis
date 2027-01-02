<?php

namespace Tests\Feature\Classes;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RedirectController;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O GUARDA: nenhuma rota de escrita de uma turma entra sem ser classificada.
 *
 * Compara as rotas REGISTADAS com o inventário de `ClassWriteAccessMatrixTest`
 * (a matriz percorrida para observadores, coprofessores e turmas arquivadas) e
 * com as exceções declaradas abaixo, cada uma com a sua razão. Uma rota nova,
 * não-GET, cujo caminho leve uma turma, um elemento de avaliação, uma aula,
 * uma medida, um registo, uma importação… e que não esteja numa das duas listas
 * faz este teste falhar — e a pessoa que a acrescenta tem de decidir, ali, em
 * que ponto da matriz ela fica. Não há maneira silenciosa de saltar a regra.
 */
class ClassWriteRoutesAreClassifiedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Escritas de uma turma que NÃO passam pela matriz, com a razão. Cada uma tem
     * a sua garantia noutro sítio, e esta lista é a que a revisão lê.
     *
     * @var array<string, string>
     */
    public const EXEMPT = [
        // Fase 1 dos registos (Esquema 57): atrás de `lapis.records_phase_one_enabled`, desligada por omissão (404 a todos);
        // com a chave ligada, a escrita exige `writeRecords` na turma da advertência — WarningLinkTest e RecordPhaseOneReviewTest.
        'records.warning.link' => 'Fase 1 dos registos, atrás da chave (404 desligada) — WarningLinkTest',
        'records.warning.unlink' => 'Fase 1 dos registos, atrás da chave (404 desligada) — WarningLinkTest',
        // Aprendizagens com identidade: atrás de `lapis.learnings.enabled`, desligada por omissão (404 a todos); com a
        // chave ligada, a escrita exige `assess` na turma (como o «Conteúdo»), recusa observador, elemento anulado e
        // sessão de suporte — ItemLearningLinksTest.
        'instruments.items.learnings' => 'aprendizagens de uma questão, atrás da chave (404 desligada) — ItemLearningLinksTest',
        // Ensino Superior: área própria, fechada pela concessão `higher_education`;
        // a escrita exige `manageAssessmentMoments` numa turma de um ano do superior — HigherEducationWorkflowTest.
        'higher-education.regimes.update' => 'ensino superior experimental — HigherEducationWorkflowTest',
        'higher-education.regimes.template' => 'ensino superior experimental — HigherEducationWorkflowTest',
        'higher-education.students.store' => 'ensino superior experimental — HigherEducationWorkflowTest',
        'higher-education.students.annul' => 'anular inscrição (manageAssessmentMoments na origem e no destino) — HigherEducationEnrollmentAnnulmentTest',
        'higher-education.students.restore' => 'repor inscrição (manageAssessmentMoments) — HigherEducationEnrollmentAnnulmentTest',
        'higher-education.units.update' => 'corrigir a unidade (manageAssessmentMoments) — HigherEducationUnitAndExamCorrectionTest',
        'higher-education.exams.annul' => 'anular tentativa (manageAssessmentMoments na unidade da tentativa) — HigherEducationUnitAndExamCorrectionTest',
        'higher-education.exams.restore' => 'repor tentativa (manageAssessmentMoments na unidade da tentativa) — HigherEducationUnitAndExamCorrectionTest',
        'higher-education.students.update' => 'correção do estudante (manageAssessmentMoments; recusa turma arquivada ou alheia) — HigherEducationStudentCorrectionTest',
        'higher-education.classifications.update' => 'ensino superior experimental — HigherEducationWorkflowTest',
        'higher-education.exams.store' => 'ensino superior experimental — HigherEducationWorkflowTest',
        'higher-education.exams.consider' => 'ensino superior experimental — HigherEducationStatesAndImprovementTest',
        'higher-education.improvements.conclude' => 'ensino superior experimental — HigherEducationStatesAndImprovementTest',
        'higher-education.students.import.preview' => 'pré-visualização da lista colada, só leitura por POST (manageAssessmentMoments) — HigherEducationStudentListImportTest',
        'higher-education.grids.store' => 'grelha de correção por questões (manageAssessmentMoments) — HigherEducationGridTest',
        'higher-education.students.import.confirm' => 'ensino superior experimental (manageAssessmentMoments) — HigherEducationStudentListImportTest',
        // Estritamente pessoal: do autor, observador ou não, turma arquivada ou não.
        'classes.notebook.store' => 'caderno da turma (autor) — ClassWriteAccessPersonalTest',
        'classes.notebook.update' => 'caderno da turma (autor)',
        'classes.notebook.destroy' => 'caderno da turma (autor)',
        'classes.notebook.pin' => 'caderno da turma (autor)',
        'lessons.reminder.update' => 'lembrete pessoal da aula (autor) — ClassWriteAccessPersonalTest',
        // Públicas ou fora da turma.
        'self-assessments.public.store' => 'ligação assinada antiga: já não grava nada — SelfAssessmentAccessTest',
        // O acesso do aluno com o código do cartão: sem conta, a turma vem do código — SelfAssessmentAccessTest.
        'self-assessments.public.open' => 'entrada do aluno com o código — SelfAssessmentAccessTest',
        'self-assessments.public.submit' => 'entrega do aluno com o código — SelfAssessmentAccessTest',
        'self-assessments.public.leave' => 'só fecha a sessão do aluno — SelfAssessmentAccessTest',
        'classes.reassignment.assign' => 'responsável da organização (assignTeacher)',
        // Partilhar a estrutura de um elemento com um colega da escola: não escreve dados da turma
        // (shareStructure: leciona sem ser observador; vale numa turma arquivada) — InstrumentShareTest.
        'instruments.shares.store' => 'partilha da estrutura com um colega (shareStructure) — InstrumentShareTest',
        'instruments.shares.destroy' => 'retirar a partilha (shareStructure) — InstrumentShareTest',
        // Partilhar a fotografia da estrutura com outro utilizador do Lapispro: não escreve dados da turma
        // (shareStructure + collaboration_initiate; atrás da chave, 404 desligada) — CrossAccountShareTest.
        'instruments.account-shares.preview' => 'pré-visualização da partilha com outra conta, só leitura por POST (shareStructure) — CrossAccountShareTest',
        'instruments.account-shares.store' => 'partilha da estrutura com outra conta (shareStructure) — CrossAccountShareTest',
        'instruments.account-shares.revoke' => 'retirar uma partilha com outra conta, só quem enviou — CrossAccountShareTest',
        // «Já existe um aluno parecido?»: POST só para o nome não ir no URL; não escreve nada — StudentIdentityUniquenessTest.
        'classes.possible-students' => 'só leitura, por POST (manageRoster)',
        // Substituições: gerem quem leciona, não escrevem dados da turma — ClassSubstitutionTest.
        'classes.substitutions.store' => 'responsável da organização (manageSubstitutions)',
        'classes.substitutions.transfer' => 'responsável da organização (manageSubstitutions)',
        'classes.substitutions.update' => 'responsável da organização (manageSubstitutions)',
        'classes.substitutions.destroy' => 'responsável da organização (manageSubstitutions)',
        'classes.substitution.withdraw' => 'a própria pessoa sai da substituição em que está',
        'records.followup.undo' => 'writeRecords — RecordFollowupConfirmationTest',
        // Leitura e análise: não escrevem dados da turma (continuam com `view`).
        'student-progress.synthesise' => 'análise por IA, só lê — `view`',
        'student-progress.analyse-results' => 'análise por IA, só lê — `view`',
        'student-progress.suggest-strategy' => 'sugestão por IA, só lê — `view`',
        'exports.inovar.store' => 'pré-visualização da exportação, só lê — `view`',
        'evaluation-sheets.inovar.store' => 'pré-visualização da exportação da pauta — `view`',
        'evaluation-sheets.inovar.resolve' => 'pré-visualização da exportação da pauta — `view`',
        'results.analyse' => 'análise por IA, só lê — `view`',
        'results.statistics.analyse' => 'análise por IA, só lê — `view`',
        // Com a sua própria política e o seu próprio ficheiro de testes.
        'lessons.outcome' => 'LessonPolicy::recordOutcome — LessonNotHeldTest',
        'lessons.outcome.rectify' => 'LessonPolicy::rectifyOutcome — LessonOutcomeRectificationTest',
        'lessons.outcome.rectify-administrative' => 'LessonPolicy::rectifyOutcomeAsAdministrator',
        'lessons.outcome.annul' => 'LessonPolicy::annulTaught — AnnulTaughtLessonHttpTest',
        'lessons.activity-postponement' => 'LessonPolicy::update + recordOutcome — LessonActivityPostponementTest',
        'lessons.activity-postponement.preview' => 'LessonPolicy::update — pré-visualização',
        'classes.external-results.destroy' => 'SubjectParticipationPolicy::manage — SubjectParticipationControllerTest',
        'assessment-moments.annul' => 'manageAssessmentMoments — AssessmentMomentObserverTest',
        'assessment-moments.rectify' => 'manageAssessmentMoments — AssessmentMomentObserverTest',
        'evaluation-sheets.inovar.confirm' => 'manageAssessmentMoments — EvaluationSheetInovarExportTest',
        'classifications.rectify' => 'ClassificationPolicy::rectify (RectificationAccess) — ClassWriteAccessConsultationTest',
        // Medidas ancoradas no aluno (E13, incremento F): `{intervention}` sem turma; escreve
        // quem acompanha hoje o aluno — StudentMeasureAccess — StudentAnchoredMeasuresTest.
        // Uma medida da turma responde 404 por estas rotas.
        'accompaniment.measures.update' => 'StudentMeasureAccess::mayWrite — StudentAnchoredMeasuresTest',
        'accompaniment.measures.status' => 'StudentMeasureAccess::mayWrite — StudentAnchoredMeasuresTest',
        'accompaniment.measures.reviews.store' => 'StudentMeasureAccess::mayWrite — StudentAnchoredMeasuresTest',
        'accompaniment.measures.continue' => 'StudentMeasureAccess::mayContinue — StudentAnchoredMeasuresTest',
        'accompaniment.measures.transition' => 'StudentMeasureAccess::mayDecideTransition — ContinuityTest',
        'accompaniment.measures.destroy' => 'StudentMeasureAccess::mayWrite — StudentAnchoredMeasuresTest',
    ];

    /**
     * As rotas de escrita sem parâmetro de turma no caminho (a turma vem no corpo
     * do pedido), cobertas em ClassWriteAccessExtrasTest.
     *
     * @var list<string>
     */
    public const BODY_ROUTES = [
        'lesson-slots.store',
        'lessons.batch-taught',
        'lessons.insert',
        'lessons.materialize-week',
        'lessons.calendar-conflicts.regularize',
        'records.followup.confirm',
        'timetable-imports.confirm',
        'correction-imports.store',
    ];

    #[Test]
    public function every_class_scoped_write_route_is_classified(): void
    {
        $covered = array_merge(
            array_keys(ClassWriteAccessMatrixTest::writeRoutes()),
            array_keys(self::EXEMPT),
            self::BODY_ROUTES,
        );

        $unclassified = [];

        foreach (Route::getRoutes() as $route) {
            $writes = array_diff($route->methods(), ['GET', 'HEAD']);

            if ($writes === [] || ! $this->isClassScoped($route->uri())) {
                continue;
            }

            // Um redirecionamento (rota antiga que reencaminha) não escreve nada.
            if (str_starts_with(ltrim($route->getActionName(), '\\'), RedirectController::class)) {
                continue;
            }

            if (! in_array($route->getName(), $covered, true)) {
                $unclassified[] = implode('|', $writes).' '.$route->uri().' ('.($route->getName() ?? 'sem nome').')';
            }
        }

        $this->assertSame([], $unclassified, "Rotas de escrita de uma turma sem classificação.\nAcrescente-as à matriz (ClassWriteAccessMatrixTest::entries) ou, com razão, a ClassWriteRoutesAreClassifiedTest::EXEMPT.");
    }

    #[Test]
    public function the_inventory_does_not_name_routes_that_no_longer_exist(): void
    {
        $names = array_merge(
            array_keys(ClassWriteAccessMatrixTest::writeRoutes()),
            array_keys(self::EXEMPT),
            self::BODY_ROUTES,
        );

        $missing = array_values(array_filter($names, fn (string $name): bool => Route::getRoutes()->getByName($name) === null));

        $this->assertSame([], $missing, 'O inventário nomeia rotas que já não existem.');
    }

    private function isClassScoped(string $uri): bool
    {
        return preg_match('/\{(class|instrument|lesson|intervention|record|import|recurringLessonSlot|confirmation|classUlid)\??\}/', $uri) === 1;
    }
}

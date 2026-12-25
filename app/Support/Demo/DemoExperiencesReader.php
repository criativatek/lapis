<?php

namespace App\Support\Demo;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionDefinition;
use App\Models\AcademicPeriod;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\Plan;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Services\Assessment\BuildClassSynopsis;
use App\Services\Assessment\EvaluationSheetReadiness;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Reporting\CreateReport;
use App\Services\Reporting\Export\ReportDocumentBuilder;
use InvalidArgumentException;

/**
 * As três experiências da turma de demonstração, lidas pelos SERVIÇOS REAIS.
 *
 * Corre só dentro do gerador (`DemoSnapshotBuilder`), sobre a SQLite em memória
 * isolada, e não tem uma única fórmula. Cada bloco é o que o serviço da
 * aplicação devolve, chamado como o ecrã real o chama:
 *
 *   A. «Corrigir uma avaliação e descobrir dificuldades» — BuildResultsAnalysis
 *      (global e por domínio). As dificuldades são as que a estatística do motor
 *      mostra (média, mediana, abaixo do limiar por domínio), não diagnósticos.
 *   B. «Conhecer a evolução de um aluno» — BuildStudentProgress, para os alunos
 *      que o cenário escolhe.
 *   C. «Preparar uma reunião de avaliação» — EvaluationSheetReadiness, o Quadro
 *      Síntese (BuildClassSynopsis) e o relatório de turma pela cadeia real
 *      (CreateReport → ReportDocumentBuilder, o mesmo array que o PDF imprime).
 *
 * O QUE SE TIRA, E SÓ ISTO: identificadores e ligações para rotas reais (ULID,
 * `links`), que na demonstração não levariam a lado nenhum, e o logótipo do
 * documento. Nenhum número é tocado.
 */
class DemoExperiencesReader
{
    /**
     * Funcionalidades mostradas nas experiências e o módulo que as abre na
     * aplicação (o mesmo do `module:` da rota real). O PLANO não está aqui:
     * lê-se das entitlements semeadas (`module_plan_version`), para a etiqueta
     * nunca ser texto fixo.
     */
    public const FEATURE_MODULES = [
        'results_analysis' => ['module' => 'results', 'label' => 'Análise dos resultados de um elemento'],
        'student_progress' => ['module' => 'student_progress', 'label' => 'Evolução do aluno'],
        'readiness' => ['module' => 'results', 'label' => 'Preparação do fecho'],
        'synopsis' => ['module' => 'results', 'label' => 'Quadro Síntese'],
        'class_report' => ['module' => 'reports', 'label' => 'Relatório de turma'],
        'report_pedagogical_analysis' => ['module' => 'report_pedagogical_analysis', 'label' => 'Secções interpretativas do relatório'],
        'records' => ['module' => 'records', 'label' => 'Registos'],
    ];

    /**
     * A análise dos elementos que o cenário escolhe, pela ordem do cenário.
     *
     * @param  list<string>  $instrumentKeys
     * @param  array<string, Instrument>  $instruments
     * @return list<array<string, mixed>>
     */
    public function analyses(array $instrumentKeys, array $instruments): array
    {
        $analyses = [];

        foreach ($instrumentKeys as $key) {
            $instrument = $instruments[$key] ?? throw new InvalidArgumentException("Elemento desconhecido «{$key}» nas experiências.");
            $payload = app(BuildResultsAnalysis::class)->forInstrument($instrument->fresh() ?? $instrument, canEdit: false, includeIndividual: false);

            // Sem ligações para as rotas reais, sem observações do professor (a
            // demonstração não as tem) e sem «pode editar».
            unset($payload['links'], $payload['note'], $payload['can_edit'], $payload['students']);

            $analyses[] = ['key' => $key] + self::scrub($payload);
        }

        return $analyses;
    }

    /**
     * @param  list<string>  $studentKeys
     * @param  array<string, Enrollment>  $enrollments
     * @return list<array<string, mixed>>
     */
    public function progress(SchoolClass $class, array $studentKeys, array $enrollments): array
    {
        $rows = [];

        foreach ($studentKeys as $key) {
            $enrollment = $enrollments[$key] ?? throw new InvalidArgumentException("Aluno desconhecido «{$key}» nas experiências.");
            $payload = app(BuildStudentProgress::class)->for($class->fresh() ?? $class, $enrollment->fresh() ?? $enrollment);

            $rows[] = ['key' => $key] + self::scrub($payload);
        }

        return $rows;
    }

    /**
     * @param  array{class_id: int, academic_period_id: int, scope: string, domains: list<array<string, mixed>>, students: list<array<string, mixed>>}  $sheet
     * @return array<string, mixed>
     */
    public function meeting(SchoolClass $class, AcademicPeriod $period, array $sheet, User $teacher): array
    {
        $class = $class->fresh() ?? $class;

        // Como o ecrã real (EvaluationSheetController): a mesma pauta, o momento
        // final do período. O INOVAR fica fora: a demonstração não exporta nada.
        $readiness = app(EvaluationSheetReadiness::class)->for($class, $period, $sheet, false, SheetMomentKind::Final);
        $synopsis = app(BuildClassSynopsis::class)->for($class);

        // O relatório de turma pela cadeia real: criado (na base descartável) e
        // lido pelo mesmo construtor que alimenta o PDF e o Word.
        $report = app(CreateReport::class)->forClass($class, $teacher, $period);
        $document = app(ReportDocumentBuilder::class)->build($report->fresh() ?? $report);
        unset($document['identity']['logo']);

        return [
            'readiness' => self::withoutActions(self::scrub($readiness)),
            'synopsis' => self::scrub($synopsis),
            'report' => self::scrub($document),
            // As secções que dependem do texto do professor (comportamento,
            // dificuldades, propostas): pelo catálogo real, nunca uma lista à mão.
            // O cenário não escreve esse texto, e por isso não aparecem no exemplo.
            'teacher_input_sections' => array_values(array_map(
                fn (SectionDefinition $definition): array => [
                    'heading' => $definition->heading,
                    'module' => $definition->module,
                ],
                array_filter(
                    SectionCatalogue::for(ReportType::SchoolClass),
                    fn (SectionDefinition $definition): bool => $definition->needsTeacherInput && $definition->defaultIncluded && ! $definition->yearEndOnly,
                ),
            )),
        ];
    }

    /**
     * O plano de entrada de cada funcionalidade, lido das entitlements semeadas
     * pelo `EntitlementsSeeder` (a versão em vigor de cada plano, pela ordem de
     * venda). `is_entry_plan` diz se é o primeiro plano: só os outros ganham
     * etiqueta na página.
     *
     * @return array<string, array{label: string, module: string, plan_key: string|null, plan_name: string|null, is_entry_plan: bool}>
     */
    public function plans(): array
    {
        $plans = Plan::query()->orderBy('sort_order')->get();
        $entryPlanKey = $plans->first()?->key;
        $modulesByPlan = [];

        foreach ($plans as $plan) {
            $modulesByPlan[$plan->key] = [
                'name' => $plan->name,
                'modules' => $plan->currentVersionOrNull()?->modules()->pluck('key')->all() ?? [],
            ];
        }

        $features = [];

        foreach (self::FEATURE_MODULES as $feature => $definition) {
            $planKey = null;

            foreach ($modulesByPlan as $key => $plan) {
                if (in_array($definition['module'], $plan['modules'], true)) {
                    $planKey = $key;

                    break;
                }
            }

            $features[$feature] = [
                'label' => $definition['label'],
                'module' => $definition['module'],
                'plan_key' => $planKey,
                'plan_name' => $planKey === null ? null : $modulesByPlan[$planKey]['name'],
                'is_entry_plan' => $planKey !== null && $planKey === $entryPlanKey,
            ];
        }

        return $features;
    }

    /**
     * Tira os identificadores e as ligações para rotas reais, a qualquer
     * profundidade. Os números ficam exatamente como o serviço os deu.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function scrub(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && ($key === 'ulid' || str_ends_with($key, '_ulid') || $key === 'links' || $key === 'href' || $key === 'url')) {
                continue;
            }

            $clean[$key] = is_array($value) ? self::scrub($value) : $value;
        }

        return $clean;
    }

    /**
     * Na demonstração, «Ver» e «Resolver» não levam a lado nenhum: a ação de cada
     * ponto da preparação fica nula e o painel não mostra a ligação.
     *
     * @param  array<array-key, mixed>  $readiness
     * @return array<array-key, mixed>
     */
    private static function withoutActions(array $readiness): array
    {
        foreach ($readiness as $key => $value) {
            if ($key === 'action') {
                $readiness[$key] = null;
            } elseif (is_array($value)) {
                $readiness[$key] = self::withoutActions($value);
            }
        }

        return $readiness;
    }
}

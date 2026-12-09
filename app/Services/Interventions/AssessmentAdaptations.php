<?php

namespace App\Services\Interventions;

use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\MeasuresReachingEnrollment;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Que alunos de uma turma têm adaptações ao processo de avaliação — uma LEITURA
 * DERIVADA das medidas que já existem, sem tabela nova nem matriz (EE07).
 *
 * O QUE CONTA COMO ADAPTAÇÃO. Uma medida com `evaluation_adaptation_code`
 * decidido (a família «adaptação à avaliação», que o enquadramento grava ao
 * registar) ou cujo código legal é uma adaptação curricular. Nada se deduz do
 * texto livre.
 *
 * QUE ESTADOS CONTAM: «Planeada» e «Em curso». Todos os caminhos de criação
 * começam em «Planeada», pelo que filtrar só «Em curso» esconderia quase tudo
 * (docs/reports-class-documents.md). Concluídas, suspensas e canceladas ficam
 * de fora: já não se aplicam.
 *
 * QUANDO: com a data do elemento de avaliação, conta a medida que já tinha
 * começado nessa data e cuja vigência (`expected_end_on`) não tinha terminado.
 * Sem data (ou para o documento da turma) a referência é hoje e só se exclui o
 * que a vigência já terminou.
 *
 * QUEM A MEDIDA ALCANÇA: a regra única de MeasuresReachingEnrollment —
 * individual, grupo (só participantes) ou turma. Uma adaptação da turma inteira
 * não é repetida em cada aluno: vem à parte, em `class_wide`, e não entra na
 * contagem de alunos.
 *
 * PRIVACIDADE. Só a DESIGNAÇÃO do catálogo (nunca motivo, objetivo, descrição,
 * notas de revisão nem texto escrito pelo professor). Nunca vai para páginas
 * públicas, exportações que saem da turma nem contextos de IA. Um número
 * constante de consultas, qualquer que seja o tamanho da turma.
 */
class AssessmentAdaptations
{
    /** @var array<string, InterventionLegalFramework> */
    private array $frameworkByDate = [];

    public function __construct(private readonly LegalFrameworkResolver $frameworks) {}

    /**
     * Códigos legais que são, eles próprios, uma adaptação.
     *
     * @var list<SupportMeasureCode>
     */
    public const ADAPTATION_MEASURES = [
        SupportMeasureCode::NonSignificantCurricularAdaptation,
        SupportMeasureCode::SignificantCurricularAdaptation,
    ];

    /**
     * @param  bool  $respectReportFlag  verdadeiro no documento impresso: uma medida que o
     *                                   professor marcou como não disponível para relatórios não sai
     *                                   da aplicação nesse documento (como no Mapa de Medidas)
     * @param  bool  $elementDated  a data é a do elemento de avaliação (conta também o início)
     * @return array{count: int, students: list<array{number: int|null, name: string, adaptations: list<string>}>, class_wide: list<string>}
     */
    public function forClass(
        SchoolClass $class,
        ?CarbonInterface $on = null,
        bool $respectReportFlag = false,
        bool $elementDated = false,
    ): array {
        $reference = ($on ?? Carbon::now())->copy()->startOfDay();
        $class->loadMissing('organization');

        $interventions = Intervention::query()
            ->forClass($class->getKey())
            ->whereIn('status', [InterventionStatus::New->value, InterventionStatus::InProgress->value])
            ->when($respectReportFlag, fn ($query) => $query->where('available_for_reports', true))
            ->when($elementDated, fn ($query) => $query->whereDate('started_on', '<=', $reference))
            ->where(fn ($query) => $query
                ->whereNull('expected_end_on')
                ->orWhereDate('expected_end_on', '>=', $reference))
            ->where(fn ($query) => $query
                ->whereNotNull('evaluation_adaptation_code')
                ->orWhereIn('support_measure_code', $this->adaptationMeasureValues())
                ->orWhereHas('supportMeasures', fn ($measures) => $measures
                    ->whereIn('support_measure_code', $this->adaptationMeasureValues())))
            ->with(['participants:enrollments.id', 'supportMeasures'])
            ->get();

        if ($interventions->isEmpty()) {
            return ['count' => 0, 'students' => [], 'class_wide' => []];
        }

        $classWide = [];
        $byEnrollment = [];

        foreach ($interventions as $intervention) {
            $designations = $this->designations($class, $intervention);

            if ($designations === []) {
                continue;
            }

            if ($intervention->target_type === InterventionTargetType::SchoolClass) {
                array_push($classWide, ...$designations);

                continue;
            }

            foreach (MeasuresReachingEnrollment::participantIds($intervention) as $enrollmentId) {
                foreach ($designations as $designation) {
                    $byEnrollment[$enrollmentId][$designation] = true;
                }
            }
        }

        // Quem está na turma hoje: uma adaptação de quem já saiu não é um
        // aviso para quem corrige agora.
        $roster = $class->activeEnrollments()->inClassOrder()->get()
            ->filter(fn (Enrollment $enrollment): bool => isset($byEnrollment[$enrollment->id]))
            ->values();

        // A identidade só se decifra para quem aparece.
        $roster->load('student.identity');

        $students = [];

        foreach ($roster as $enrollment) {
            $students[] = [
                'number' => $enrollment->class_number,
                'name' => (string) ($enrollment->student->identity->display_name ?? __('(sem identidade)')),
                'adaptations' => $this->sorted(array_map('strval', array_keys($byEnrollment[$enrollment->id]))),
            ];
        }

        return [
            'count' => count($students),
            'students' => $students,
            'class_wide' => $this->sorted($classWide),
        ];
    }

    /**
     * As designações do catálogo desta medida, nunca texto do professor.
     *
     * @return list<string>
     */
    protected function designations(SchoolClass $class, Intervention $intervention): array
    {
        $labels = [];

        if ($intervention->evaluation_adaptation_code !== null) {
            $labels[] = $intervention->evaluation_adaptation_code->label();
        }

        $codes = $intervention->supportMeasures->pluck('support_measure_code')->all();

        if ($intervention->support_measure_code !== null) {
            $codes[] = $intervention->support_measure_code;
        }

        foreach ($codes as $code) {
            if (in_array($code, self::ADAPTATION_MEASURES, true)) {
                // Na redação da lei da data de início da própria medida: uma
                // medida de 2026 lê-se como em 2026, uma de 2027 como em 2027.
                $labels[] = $this->frameworkFor($class, $intervention)->measureLabel($code);
            }
        }

        return array_values(array_unique($labels));
    }

    protected function frameworkFor(SchoolClass $class, Intervention $intervention): InterventionLegalFramework
    {
        $date = $intervention->started_on;

        return $this->frameworkByDate[$date->toDateString()] ??= $this->frameworks->for($class->organization, $date);
    }

    /**
     * @param  list<string>  $labels
     * @return list<string>
     */
    protected function sorted(array $labels): array
    {
        $labels = array_values(array_unique($labels));
        usort($labels, fn (string $left, string $right): int => strcmp(Str::ascii(mb_strtolower($left)), Str::ascii(mb_strtolower($right))));

        return $labels;
    }

    /**
     * @return list<string>
     */
    protected function adaptationMeasureValues(): array
    {
        return array_map(fn (SupportMeasureCode $code): string => $code->value, self::ADAPTATION_MEASURES);
    }
}

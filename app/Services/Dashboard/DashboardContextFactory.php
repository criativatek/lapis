<?php

namespace App\Services\Dashboard;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Classes\ClassIdentityTones;
use App\Services\Evidence\Followup\AssessmentPeriodTimeline;
use App\Services\Lessons\ScheduleOccurrences;
use App\Support\Entitlements\Entitlements;
use App\Support\Retention\AcademicYearRetentionClassifier;
use App\Support\SupportSessions\ReservedAreas;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Resolve o DashboardContext de um professor: o ano letivo que o chamador
 * resolveu (o ESCOLHIDO, por ResolveSelectedAcademicYear — o mesmo do chip da
 * barra superior) ou, sem ele, o ano em curso pela heurística que o resto da
 * aplicação já usa (AcademicYearRetentionClassifier),
 * as turmas pelo escopo que o menu e as listas usam (`taughtBy` + `notArchived`),
 * os módulos pelo Entitlements, e — só com o módulo `lessons` legível — a
 * projeção SÓ DE LEITURA das ocorrências do horário na semana de hoje.
 *
 * A projeção custa duas consultas para a lista inteira de turmas (tempos do
 * horário e exceções do calendário), seja qual for o número delas.
 *
 * NUNCA MATERIALIZA UMA AULA. A página das aulas cria as ocorrências da semana
 * quando se abre (MaterializeLessonsForWeek); o painel projeta-as com
 * ScheduleOccurrences e junta-lhes as aulas que já existem, e nada mais.
 */
final class DashboardContextFactory
{
    public function __construct(
        private readonly AcademicYearRetentionClassifier $retentionClassifier,
        private readonly ClassIdentityTones $identityTones,
        private readonly Entitlements $entitlements,
        private readonly ScheduleOccurrences $occurrences,
    ) {}

    /**
     * REGRA DO ANO ESCOLHIDO (decisão 9.7): tudo o que é do ano segue
     * `$academicYear` — turmas, período, pendências, régua. Os blocos que são
     * sobre HOJE só valem se hoje pertencer a esse ano (appliesToToday): as
     * ocorrências do horário não são projetadas de outro ano. O que é pessoal
     * e não é do ano (acontecimentos do calendário do professor, sessões das
     * outras atividades) fica como era, para não esconder o dia real.
     */
    public function for(User $teacher, ?CarbonImmutable $now = null, ?AcademicYear $academicYear = null, ?SchoolClass $onlyClass = null): DashboardContext
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone(DashboardContext::TIMEZONE);

        $academicYears = AcademicYear::query()->forSchool()->get();
        $currentAcademicYear = $this->retentionClassifier->currentYearFor($academicYears);
        $academicYear ??= $currentAcademicYear;

        /** @var EloquentCollection<int, SchoolClass> $classes */
        $classes = $academicYear === null
            ? new EloquentCollection
            : SchoolClass::query()
                ->inSchool()
                ->where('academic_year_id', $academicYear->getKey())
                ->taughtBy($teacher)
                ->notArchived()
                // A ficha da turma («Agora nesta turma») pede o mesmo contexto, só com ela.
                ->when($onlyClass, fn ($query) => $query->whereKey($onlyClass?->getKey()))
                // Na mesma consulta: o papel dele em cada turma (subconsulta de uma linha, sem consulta
                // por turma) e as turmas onde escreve (as outras só se consultam).
                ->select('classes.*')
                ->addSelect(['teacher_role' => DB::table('class_teachers')
                    ->select('class_teachers.role')
                    ->whereColumn('class_teachers.class_id', 'classes.id')
                    ->where('class_teachers.user_id', $teacher->getKey())
                    ->limit(1)])
                ->withExists(['teachers as writable' => fn ($teachers) => $teachers
                    ->whereKey($teacher->getKey())
                    ->where('class_teachers.role', '!=', 'observer')])
                ->with('subject')
                ->orderBy('label')
                ->get();

        $classIds = array_values($classes->map(fn (SchoolClass $class): int => (int) $class->getKey())->all());

        $tones = $classIds === [] ? [] : $this->identityTones->forTeacher((int) $teacher->getKey(), $classIds);

        $timeline = $academicYear === null
            ? AssessmentPeriodTimeline::fromPeriods(collect())
            : AssessmentPeriodTimeline::forYear((int) $academicYear->getKey());

        $hasLessons = $this->entitlements->canRead('lessons');

        $weekStart = $now->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
        $weekEnd = $weekStart->addDays(6);

        $weekOccurrences = [];

        if ($hasLessons && $academicYear !== null && DashboardContext::yearAppliesToToday($academicYear, $currentAcademicYear, $now)) {
            $weekOccurrences = $this->occurrences->forClassesOfYear($academicYear, $classes, $weekStart, $weekEnd);
        }

        return new DashboardContext(
            teacher: $teacher,
            academicYear: $academicYear,
            now: $now,
            classes: $classes,
            tones: $tones,
            timeline: $timeline,
            currentPeriod: $timeline->periodOn($now),
            hasLessons: $hasLessons,
            hasCalendar: $this->entitlements->canRead('calendar'),
            hasAssessments: $this->entitlements->canRead('assessments'),
            hasRecords: $this->entitlements->canRead('records'),
            hasInterventions: $this->entitlements->canRead('interventions'),
            hasSelfAssessments: $this->entitlements->canRead('self_assessments'),
            weekOccurrences: $weekOccurrences,
            currentAcademicYear: $currentAcademicYear,
            // Numa sessão de suporte, a Educação Especial e Inclusão não aparece no Painel (o resumo, a
            // «Atenção pedagógica», os apoios de hoje e da semana): é uma área reservada.
            hasAccompaniment: $this->entitlements->canRead('accompaniment') && ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT),
            // E os pedidos de colaboração (contagens, prazos, calendário): também reservados.
            hasCollaboration: $this->entitlements->canRead('collaboration') && ReservedAreas::canRead(ReservedAreas::COLLABORATION),
        );
    }
}

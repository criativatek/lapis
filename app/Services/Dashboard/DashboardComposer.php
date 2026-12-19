<?php

namespace App\Services\Dashboard;

use App\Models\AcademicYear;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * O ponto de entrada do Painel do Professor: resolve o contexto uma vez e pede
 * cada bloco ao seu serviço. Decide, pelos módulos que a organização pode
 * consultar, que blocos existem — e nada mais: sem lógica de apresentação,
 * sem frases, sem cores. É o que o controlador entrega ao Inertia.
 */
final class DashboardComposer
{
    private const WEEKDAYS = ['segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado', 'domingo'];

    public function __construct(
        private readonly DashboardContextFactory $contextFactory,
        private readonly TeacherDayAgenda $dayAgenda,
        private readonly TeacherWeekAgenda $weekAgenda,
        private readonly UpcomingEvents $upcomingEvents,
        private readonly PendingWork $pendingWork,
        private readonly DoneToday $doneToday,
        private readonly ClassOverview $classOverview,
        private readonly PeriodRuler $periodRuler,
        private readonly AccompanimentGlance $accompanimentGlance,
        private readonly PedagogicalAttention $attention,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function compose(User $teacher, ?CarbonImmutable $now = null, ?AcademicYear $academicYear = null): array
    {
        $context = $this->contextFactory->for($teacher, $now, $academicYear);

        $pending = $this->pendingWork->for($context);
        $classes = $this->classOverview->for($context);

        foreach ($classes as $index => $item) {
            $classId = (int) ($context->classes->first(fn ($class): bool => $class->ulid === $item['class']['ulid'])?->getKey() ?? 0);
            $classes[$index]['pending'] = $pending['per_class'][$classId] ?? null;

            // «Registar» abre logo as aulas sem sumário desta turma: a Semana, na semana da mais antiga em falta,
            // com os filtros que a página das aulas já tem (turma e «Sem sumário»). Sem nada em falta, fica a vista por turma.
            $oldestWeek = $pending['summaries_oldest_week'][$classId] ?? null;

            if ($oldestWeek !== null && ($classes[$index]['hrefs']['summaries'] ?? null) !== null) {
                $classes[$index]['hrefs']['summaries'] = route('lessons.index', [
                    'view' => 'semana',
                    'week' => $oldestWeek,
                    'classes' => $item['class']['ulid'],
                    'summary' => 'sem',
                ]);
            }
        }

        unset($pending['summaries_oldest_week']);

        return [
            'context' => $this->describe($context),
            'day' => $this->dayAgenda->for($context),
            'week' => $this->weekAgenda->for($context),
            'upcoming' => $this->upcomingEvents->for($context),
            'pending' => $pending,
            'done' => $this->doneToday->for($context),
            'classes' => $classes,
            'period' => $this->periodRuler->for($context),
            // Só com o módulo do acompanhamento: sem ele a chave nem existe, e o
            // Painel das outras organizações fica byte a byte como era.
            ...($context->hasAccompaniment ? ['accompaniment' => $this->accompanimentGlance->for($context)] : []),
            // «Atenção pedagógica» (E20): só com o acompanhamento ou a colaboração; sem eles a chave nem existe.
            ...($context->hasAccompaniment || $context->hasCollaboration ? ['attention' => $this->attention->for($context, $pending)] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(DashboardContext $context): array
    {
        $year = $context->academicYear;
        $weekNumber = null;

        // A semana n do ano só diz alguma coisa quando hoje pertence ao ano.
        if ($year !== null && $context->appliesToToday()) {
            $yearStart = CarbonImmutable::parse((string) $year->starts_on, DashboardContext::TIMEZONE)->startOfWeek(CarbonImmutable::MONDAY);
            $weekNumber = max(1, (int) $yearStart->diffInWeeks($context->weekStart()) + 1);
        }

        return [
            'date' => $context->today(),
            'weekday' => self::WEEKDAYS[$context->now->dayOfWeekIso - 1],
            'now' => $context->now->toIso8601String(),
            'academic_year' => $year === null ? null : ['ulid' => $year->ulid, 'label' => $year->label],
            // O ano em curso da organização, só quando o escolhido é OUTRO: é o
            // que a faixa do Painel oferece como regresso.
            'viewing_other_year' => $context->viewsOtherYear(),
            'current_academic_year' => $context->viewsOtherYear() && $context->currentAcademicYear !== null
                ? ['ulid' => $context->currentAcademicYear->ulid, 'label' => $context->currentAcademicYear->label]
                : null,
            'applies_to_today' => $context->appliesToToday(),
            'period' => $context->currentPeriod === null || ! $context->appliesToToday() ? null : ['ulid' => $context->currentPeriod->ulid, 'label' => $context->currentPeriod->label],
            'week_number' => $weekNumber,
            'has_classes' => $context->hasClasses(),
            'class_count' => $context->classes->count(),
            'modules' => [
                'lessons' => $context->hasLessons,
                'calendar' => $context->hasCalendar,
                'assessments' => $context->hasAssessments,
                'records' => $context->hasRecords,
                'interventions' => $context->hasInterventions,
                'self_assessments' => $context->hasSelfAssessments,
                ...($context->hasAccompaniment ? ['accompaniment' => true] : []),
            ],
        ];
    }
}

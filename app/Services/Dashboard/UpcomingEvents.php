<?php

namespace App\Services\Dashboard;

use App\Models\CalendarEvent;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Calendar\CollaborationCalendarItems;
use App\Services\Interventions\AssessmentAdaptations;
use Carbon\CarbonImmutable;

/**
 * «O que se aproxima»: os próximos catorze dias a partir de amanhã — os
 * acontecimentos do calendário do professor, os elementos de avaliação com
 * data marcada nas suas turmas — e o fim do período em curso, que entra
 * sempre, com os dias que faltam, na sua posição cronológica.
 */
final class UpcomingEvents
{
    public const HORIZON_DAYS = 14;

    public function __construct(
        private readonly CollaborationCalendarItems $collaborations,
        private readonly AssessmentAdaptations $adaptations,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function for(DashboardContext $context): array
    {
        $from = $context->startOfToday()->addDay();
        $to = $from->addDays(self::HORIZON_DAYS - 1);
        $items = [];

        if ($context->hasCalendar) {
            foreach ($this->calendarItems($context->teacher, $context->startOfToday(), $from, $to, fn (SchoolClass $class): ?string => $context->tone((int) $class->getKey())) as $item) {
                $items[] = $item;
            }
        }

        if ($context->hasAssessments && $context->hasClasses()) {
            $instruments = Instrument::query()
                ->whereIn('class_id', $context->classIds())
                ->whereNotNull('applied_on')
                ->whereDate('applied_on', '>=', $from->toDateString())
                ->whereDate('applied_on', '<=', $to->toDateString())
                ->whereNotIn('status', InstrumentStatus::hiddenFromDashboard())
                ->orderBy('applied_on')
                ->get();

            foreach ($instruments as $instrument) {
                $instrument->setRelation('schoolClass', $context->classById((int) $instrument->class_id) ?? $instrument->schoolClass);
            }

            // Quantos alunos têm adaptações em cada um: UMA consulta para todos os elementos
            // próximos, e nenhuma quando não há elementos (AssessmentAdaptations). Só o número.
            $adaptations = $context->hasInterventions ? $this->adaptations->countsForElements($instruments) : [];

            foreach ($instruments as $instrument) {
                $instrumentClass = $instrument->schoolClass;
                $counts = $adaptations[(int) $instrument->getKey()] ?? null;

                $items[] = [...$this->item(
                    $context->startOfToday(),
                    $instrument->applied_on->toImmutable(),
                    'instrument',
                    $instrument->title,
                    'Elemento de avaliação · '.$instrument->status->label(),
                    $instrumentClass,
                    route('assessments.show', $instrument),
                    $context->tone((int) $instrumentClass->getKey()),
                ), ...($counts === null ? [] : ['adaptations' => [...$counts, 'href' => route('instruments.preparation-sheet', $instrument->ulid)]])];
            }
        }

        // Os pedidos de colaboração com dia (E14-4): derivados, só etiqueta, hora e ligação.
        if ($context->hasCollaboration) {
            foreach ($context->collaborationItems($this->collaborations) as $collaboration) {
                if ($collaboration['date'] < $from->toDateString() || $collaboration['date'] > $to->toDateString()) {
                    continue;
                }

                $items[] = $this->item(
                    $context->startOfToday(),
                    CarbonImmutable::parse($collaboration['date'], DashboardContext::TIMEZONE)->startOfDay(),
                    'collaboration',
                    $collaboration['label'],
                    $collaboration['starts_at'] === null
                        ? (string) __('Pedido de colaboração')
                        : (string) __('Pedido de colaboração · :from–:to', ['from' => $collaboration['starts_at'], 'to' => $collaboration['ends_at']]),
                    null,
                    $collaboration['href'],
                    null,
                );
            }
        }

        $period = $context->currentPeriod;

        if ($period !== null) {
            $end = CarbonImmutable::parse((string) $period->ends_on, DashboardContext::TIMEZONE)->startOfDay();

            if ($end->greaterThanOrEqualTo($context->startOfToday())) {
                $items[] = $this->item(
                    $context->startOfToday(),
                    $end,
                    'period_end',
                    'Fim do '.$period->label,
                    'Estrutura do ano letivo',
                    null,
                    route('academic-years.index'),
                    null,
                );
            }
        }

        usort($items, fn (array $a, array $b): int => [$a['date'], $a['title']] <=> [$b['date'], $b['title']]);

        return $items;
    }

    /**
     * Os acontecimentos PESSOAIS do calendário do professor entre duas datas
     * (inclusivas), na mesma forma dos da lista «O que se aproxima». É o
     * leitor que a «Visão geral» do Acompanhamento partilha com o Painel:
     * só os acontecimentos do próprio, nunca os de outro utilizador.
     *
     * @return list<array<string, mixed>>
     */
    public function personalFor(User $teacher, CarbonImmutable $startOfToday, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->calendarItems($teacher, $startOfToday, $from, $to, fn (SchoolClass $class): ?string => null);
    }

    /**
     * @param  callable(SchoolClass): ?string  $toneOf
     * @return list<array<string, mixed>>
     */
    private function calendarItems(User $teacher, CarbonImmutable $startOfToday, CarbonImmutable $from, CarbonImmutable $to, callable $toneOf): array
    {
        $events = CalendarEvent::query()
            ->where('user_id', $teacher->getKey())
            ->whereDate('starts_on', '<=', $to->toDateString())
            ->whereDate('ends_on', '>=', $from->toDateString())
            ->with('schoolClasses')
            ->orderBy('starts_on')
            ->get();

        $items = [];

        foreach ($events as $event) {
            $date = $event->starts_on->toImmutable()->max($from);
            /** @var SchoolClass|null $class */
            $class = $event->schoolClasses->first();

            $items[] = $this->item(
                $startOfToday,
                $date,
                'calendar',
                $event->title,
                $event->type->label().($event->starts_at === null ? '' : ' · '.substr((string) $event->starts_at, 0, 5)),
                $class,
                route('calendar.index', ['month' => $date->format('Y-m')]),
                $class === null ? null : $toneOf($class),
            );
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(CarbonImmutable $startOfToday, CarbonImmutable $date, string $kind, string $title, string $subtitle, ?SchoolClass $class, string $href, ?string $tone): array
    {
        return [
            'date' => $date->toDateString(),
            'days_away' => (int) $startOfToday->diffInDays($date->startOfDay(), false),
            'kind' => $kind,
            'title' => $title,
            'subtitle' => $subtitle,
            'class' => $class === null ? null : [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => null,
                'tone' => $tone,
            ],
            'href' => $href,
        ];
    }
}

<?php

namespace App\Services\Evidence\Followup;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * WHEN the follow-up looks: one assessment period (the only window that has
 * alerts, statuses and «Registado no Inovar»), or a custom date range (a
 * plain consultation — counts and dates, nothing to confirm), or a whole
 * academic year (the same plain consultation).
 *
 * Both are whole days on the pedagogical date (`occurred_at`), never on when
 * the row was typed in.
 */
final class FollowupWindow
{
    /**
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $intervals  inclusive day pairs
     */
    private function __construct(
        private readonly ?AcademicPeriod $period,
        private readonly array $intervals,
        private readonly CarbonImmutable $from,
        private readonly CarbonImmutable $to,
        private readonly ?string $name = null,
        private readonly ?CarbonImmutable $presenceFrom = null,
        private readonly ?CarbonImmutable $presenceTo = null,
    ) {}

    public static function forPeriod(AcademicPeriod $period, AssessmentPeriodTimeline $timeline): self
    {
        return new self(
            $period,
            $timeline->intervalsFor($period),
            CarbonImmutable::parse($period->starts_on->format('Y-m-d')),
            CarbonImmutable::parse($period->ends_on->format('Y-m-d')),
        );
    }

    public static function forRange(CarbonInterface $from, CarbonInterface $to): self
    {
        $from = CarbonImmutable::parse($from->format('Y-m-d'));
        $to = CarbonImmutable::parse($to->format('Y-m-d'));

        return new self(null, [[$from, $to]], $from, $to);
    }

    /**
     * The whole academic year, from its first to its last day — a plain
     * consultation like a date range (no alerts, no statuses, nothing to
     * confirm), only named after the year.
     */
    public static function forYear(AcademicYear $year, ?AssessmentPeriodTimeline $timeline = null): self
    {
        $from = CarbonImmutable::parse($year->starts_on->format('Y-m-d'));
        $to = CarbonImmutable::parse($year->ends_on->format('Y-m-d'));

        // Quem entra na turma no primeiro dia de aulas não «entrou a meio»: a presença esperada
        // vai do início do primeiro período ao fim do último (quando há períodos), dentro do ano.
        // Só serve para dizer se a contagem cobre parte da janela; o que se conta não muda.
        $periods = $timeline?->periods() ?? collect();
        $presenceFrom = $periods->isEmpty() ? null : CarbonImmutable::parse($periods->min(fn (AcademicPeriod $p): string => $p->starts_on->format('Y-m-d')));
        $presenceTo = $periods->isEmpty() ? null : CarbonImmutable::parse($periods->max(fn (AcademicPeriod $p): string => $p->ends_on->format('Y-m-d')));

        return new self(
            null,
            [[$from, $to]],
            $from,
            $to,
            (string) __('Ano letivo :year', ['year' => $year->label]),
            $presenceFrom === null ? null : $presenceFrom->max($from),
            $presenceTo === null ? null : $presenceTo->min($to),
        );
    }

    /** O primeiro dia em que se espera o aluno na turma (no ano letivo, o início do 1.º período). */
    public function presenceFrom(): CarbonImmutable
    {
        return $this->presenceFrom ?? $this->from;
    }

    /** O último dia em que se espera o aluno na turma (no ano letivo, o fim do último período). */
    public function presenceTo(): CarbonImmutable
    {
        return $this->presenceTo ?? $this->to;
    }

    public function period(): ?AcademicPeriod
    {
        return $this->period;
    }

    public function isPeriod(): bool
    {
        return $this->period !== null;
    }

    public function from(): CarbonImmutable
    {
        return $this->from;
    }

    public function to(): CarbonImmutable
    {
        return $this->to;
    }

    /**
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function intervals(): array
    {
        return $this->intervals;
    }

    /**
     * Restricts a query to the window, as half-open datetime ranges on a
     * pedagogical date column — a record typed with a time on the last day, or
     * a lesson in the last afternoon, still belongs to it. The logbook's
     * `occurred_at` by default; the lessons' `starts_at` (local wall-clock
     * time) for attendance.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public function applyTo(Builder $query, string $column = 'evidence_records.occurred_at'): void
    {
        if ($this->intervals === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $window) use ($column): void {
            foreach ($this->intervals as [$from, $to]) {
                $window->orWhere(fn (Builder $interval) => $interval
                    ->where($column, '>=', $from->format('Y-m-d 00:00:00'))
                    ->where($column, '<', $to->addDay()->format('Y-m-d 00:00:00')));
            }
        });
    }

    public function contains(CarbonInterface $date): bool
    {
        $day = $date->format('Y-m-d');

        foreach ($this->intervals as [$from, $to]) {
            if ($from->format('Y-m-d') <= $day && $day <= $to->format('Y-m-d')) {
                return true;
            }
        }

        return false;
    }

    /**
     * «1.º Período (15/09/2026 a 16/12/2026)» or «01/10/2026 a 15/11/2026».
     */
    public function label(): string
    {
        $dates = __(':from a :to', ['from' => $this->from->format('d/m/Y'), 'to' => $this->to->format('d/m/Y')]);

        if ($this->period !== null) {
            return "{$this->period->label} ({$dates})";
        }

        return $this->name === null ? $dates : "{$this->name} ({$dates})";
    }

    /**
     * How the Inovar message names the window: «no 1.º Período», or «no
     * período de 01/10/2026 a 15/11/2026» for a custom range.
     */
    public function messagePhrase(): string
    {
        if ($this->period !== null) {
            return __('no :period', ['period' => $this->period->label]);
        }

        return __('no período de :from a :to', ['from' => $this->from->format('d/m/Y'), 'to' => $this->to->format('d/m/Y')]);
    }
}

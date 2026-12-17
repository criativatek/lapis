<?php

namespace Tests\Unit\Assessment;

use App\Models\AcademicPeriod;
use App\Services\Assessment\CurrentPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O PERÍODO EM QUE O PROFESSOR ESTÁ — a regra única de «qual abrir por omissão».
 *
 * O que contém hoje; senão o último já iniciado; senão o primeiro. Só pela data.
 */
class CurrentPeriodTest extends TestCase
{
    /**
     * @return Collection<int, AcademicPeriod>
     */
    private function year(): Collection
    {
        return collect([
            AcademicPeriod::make(['label' => '1.º Semestre', 'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2027-01-29']),
            AcademicPeriod::make(['label' => '2.º Semestre', 'sequence' => 2, 'starts_on' => '2027-02-08', 'ends_on' => '2027-06-16']),
        ]);
    }

    private function label(string $today): ?string
    {
        return CurrentPeriod::among($this->year(), Carbon::parse($today))?->label;
    }

    #[Test]
    public function the_period_that_contains_today_is_the_current_one(): void
    {
        $this->assertSame('1.º Semestre', $this->label('2026-12-15'));
        $this->assertSame('2.º Semestre', $this->label('2027-03-01'));
        $this->assertSame('1.º Semestre', $this->label('2027-01-29'), 'O último dia ainda é do período.');
        $this->assertSame('2.º Semestre', $this->label('2027-02-08'), 'O primeiro dia já é do período.');
    }

    #[Test]
    public function between_two_periods_the_last_one_already_started_is_current(): void
    {
        $this->assertSame('1.º Semestre', $this->label('2027-02-02'));
    }

    #[Test]
    public function after_the_last_period_the_last_one_is_current(): void
    {
        $this->assertSame('2.º Semestre', $this->label('2027-08-01'));
    }

    #[Test]
    public function before_the_year_starts_the_first_period_is_current(): void
    {
        $this->assertSame('1.º Semestre', $this->label('2026-08-01'));
    }

    #[Test]
    public function overlapping_periods_resolve_to_the_first_in_sequence(): void
    {
        $periods = collect([
            AcademicPeriod::make(['label' => 'A', 'sequence' => 1, 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-31']),
            AcademicPeriod::make(['label' => 'B', 'sequence' => 2, 'starts_on' => '2026-12-01', 'ends_on' => '2027-03-31']),
        ]);

        $this->assertSame('A', CurrentPeriod::among($periods, Carbon::parse('2026-12-15'))?->label);
    }

    #[Test]
    public function a_year_without_periods_has_none(): void
    {
        $this->assertNull(CurrentPeriod::among(collect(), Carbon::parse('2026-12-15')));
    }
}

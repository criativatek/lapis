<?php

namespace Tests\Unit\Assessment;

use App\Models\Enrollment;
use App\Models\SubjectParticipation;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\InstrumentCompleteness;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PROVA DE EQUIVALÊNCIA das duas cópias que passaram a delegar em `ElementEligibility` (DOC-01):
 * `ClassCohort::wasAttendingOn()` e `InstrumentCompleteness::isWithinEnrolment()` (antes
 * `isApplicable()`). As referências são as implementações de origin/main 842014c3, copiadas à
 * letra. Sem base de dados: os modelos são instâncias por gravar.
 */
class ElementEligibilityRemainingCopiesEquivalenceTest extends TestCase
{
    private const DATES = ['2026-10-14', '2026-10-15', '2026-10-16'];

    #[Test]
    public function attendance_on_a_date_reads_the_same_as_before(): void
    {
        $windowSets = [
            'matrícula sem entrada' => null,
            'coleção vazia' => [],
        ];

        foreach (['2026-10-01', ...self::DATES, '2026-10-20'] as $from) {
            foreach ([null, '2026-10-01', ...self::DATES, '2026-10-20'] as $until) {
                if ($until !== null && $until < $from) {
                    continue;
                }

                $windowSets["{$from} a ".($until ?? 'aberta')] = [[$from, $until]];
            }
        }

        $windowSets['fechada antes e aberta depois'] = [['2026-10-01', '2026-10-13'], ['2026-10-16', null]];
        $windowSets['aberta depois e fechada a cobrir'] = [['2026-10-20', null], ['2026-10-01', '2026-10-15']];

        $seen = [true => 0, false => 0];

        foreach ($windowSets as $label => $dates) {
            $windows = $dates === null ? collect() : collect([7 => collect(array_map(
                fn (array $window): SubjectParticipation => (new SubjectParticipation)->forceFill([
                    'enrollment_id' => 7,
                    'effective_from' => $window[0],
                    'effective_until' => $window[1],
                ]),
                $dates,
            ))]);

            foreach (self::DATES as $on) {
                // A inscrição 8 não tem janelas: as da 7 nunca lhe tocam.
                foreach ([7, 8] as $enrollmentId) {
                    $expected = $this->referenceWasAttendingOn($windows, $enrollmentId, $on);

                    $this->assertSame($expected, ClassCohort::wasAttendingOn($windows, $enrollmentId, $on), "{$label} em {$on}");
                    $seen[$expected]++;
                }
            }
        }

        $this->assertGreaterThan(0, $seen[true]);
        $this->assertGreaterThan(0, $seen[false]);
    }

    #[Test]
    public function the_enrolment_window_reads_the_same_as_before(): void
    {
        $seen = [true => 0, false => 0];

        foreach (self::DATES as $enrolledOn) {
            foreach ([null, ...self::DATES] as $leftOn) {
                // Inclui de propósito saídas anteriores à entrada: dados incoerentes também não mudam de leitura.
                $enrollment = (new Enrollment)->forceFill(['enrolled_on' => $enrolledOn, 'left_on' => $leftOn]);

                foreach (self::DATES as $date) {
                    foreach (['00:00:00', '12:00:00'] as $time) {
                        $appliedOn = CarbonImmutable::parse("{$date} {$time}");

                        // A referência: `isApplicable()` antes da delegação.
                        $expected = $enrollment->enrolled_on->lessThanOrEqualTo($appliedOn)
                            && ($enrollment->left_on === null || $enrollment->left_on->greaterThanOrEqualTo($appliedOn));

                        $this->assertSame($expected, InstrumentCompleteness::isWithinEnrolment($enrollment, $appliedOn), "{$enrolledOn} · ".($leftOn ?? '—')." · {$appliedOn}");
                        $seen[$expected]++;
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $seen[true]);
        $this->assertGreaterThan(0, $seen[false]);
    }

    /**
     * `ClassCohort::wasAttendingOn()` em origin/main 842014c3. Não alterar.
     *
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows
     */
    private function referenceWasAttendingOn(Collection $windows, int $enrollmentId, string $on): bool
    {
        $enrollmentWindows = $windows->get($enrollmentId);

        if ($enrollmentWindows === null || $enrollmentWindows->isEmpty()) {
            return true;
        }

        foreach ($enrollmentWindows as $window) {
            if ($window->effective_from->toDateString() > $on) {
                continue;
            }

            if ($window->effective_until === null || $window->effective_until->toDateString() >= $on) {
                return false;
            }
        }

        return true;
    }
}

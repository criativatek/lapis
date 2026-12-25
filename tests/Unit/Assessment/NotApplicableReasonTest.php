<?php

namespace Tests\Unit\Assessment;

use App\Domain\Assessment\ElementEligibility;
use App\Domain\Assessment\NotApplicableReason;
use App\Models\ResultState;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * O leitor único do motivo de «Não aplicável» (DEC-RESP-20261225-L, 13.6). A pergunta «aplica-se?» é do
 * motor (ElementEligibility); aqui só se diz porquê — e nunca se responde a outra pergunta.
 */
class NotApplicableReasonTest extends TestCase
{
    private function day(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    #[Test]
    public function each_reason_is_said_by_the_dates(): void
    {
        $window = [['from' => '2026-11-01', 'until' => '2026-11-30']];

        $this->assertSame(NotApplicableReason::LateEntry, NotApplicableReason::forDates($this->day('2026-10-15'), null, [], $this->day('2026-10-01')));
        $this->assertSame(NotApplicableReason::Left, NotApplicableReason::forDates($this->day('2026-09-14'), $this->day('2026-10-01'), [], $this->day('2026-10-20')));
        $this->assertSame(NotApplicableReason::NotAttending, NotApplicableReason::forDates($this->day('2026-09-14'), null, $window, $this->day('2026-11-10')));
        $this->assertNull(NotApplicableReason::forDates($this->day('2026-09-14'), null, $window, $this->day('2026-12-01')));
    }

    /**
     * A mesma fronteira que o motor, data a data: o motivo existe exatamente quando o elemento não se
     * aplica. Um motivo onde o motor conta (ou nenhum onde não conta) seria uma segunda regra.
     */
    #[Test]
    public function a_reason_exists_exactly_when_the_engine_says_the_element_does_not_apply(): void
    {
        $enrolments = [
            ['2026-09-14', null],
            ['2026-10-10', null],
            ['2026-09-14', '2026-10-10'],
            ['2026-10-10', '2026-11-15'],
        ];
        $windows = [[], [['from' => '2026-10-20', 'until' => '2026-10-31']], [['from' => '2026-11-05', 'until' => null]]];

        for ($day = $this->day('2026-09-01'); $day <= $this->day('2026-12-31'); $day = $day->modify('+1 day')) {
            foreach ($enrolments as [$from, $until]) {
                foreach ($windows as $window) {
                    $enrolledOn = $this->day($from);
                    $leftOn = $until === null ? null : $this->day($until);

                    $this->assertSame(
                        ElementEligibility::appliesTo($enrolledOn, $leftOn, $window, $day),
                        NotApplicableReason::forDates($enrolledOn, $leftOn, $window, $day) === null,
                        "{$from}–{$until} em {$day->format('Y-m-d')}",
                    );
                }
            }
        }
    }

    #[Test]
    public function an_exclusion_already_decided_by_the_engine_names_the_attendance_when_the_enrolment_covers_the_date(): void
    {
        $this->assertSame(NotApplicableReason::LateEntry, NotApplicableReason::ofExcludedByDates($this->day('2026-10-15'), null, $this->day('2026-10-01')));
        $this->assertSame(NotApplicableReason::Left, NotApplicableReason::ofExcludedByDates($this->day('2026-09-14'), $this->day('2026-10-01'), $this->day('2026-10-20')));
        $this->assertSame(NotApplicableReason::NotAttending, NotApplicableReason::ofExcludedByDates($this->day('2026-09-14'), null, $this->day('2026-10-20')));
    }

    #[Test]
    public function the_words_are_not_applicable_with_the_reason(): void
    {
        $this->assertSame('Não aplicável — entrou depois', NotApplicableReason::LateEntry->label());
        $this->assertSame('Não aplicável — já tinha saído', NotApplicableReason::Left->label());
        $this->assertSame('Não aplicável — não frequentava a disciplina', NotApplicableReason::NotAttending->label());
        $this->assertSame('Não aplicável — marcado pelo professor', NotApplicableReason::Teacher->label());
        $this->assertSame('Não aplicável', NotApplicableReason::labelFor(null));
        $this->assertSame('Não aplicável', NotApplicableReason::labelFor('desconhecido'));
        $this->assertSame(NotApplicableReason::Teacher, NotApplicableReason::ofState(ResultState::NotApplicable));
        $this->assertNull(NotApplicableReason::ofState(ResultState::Pending));
    }
}

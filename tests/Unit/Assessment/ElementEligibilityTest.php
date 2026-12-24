<?php

namespace Tests\Unit\Assessment;

use App\Domain\Assessment\ElementEligibility;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A função pura, chamada como a chamará quem não tem base de dados: datas
 * simples e janelas como arrays. Sem container, sem Eloquent, sem tenant —
 * por isso estende o TestCase do PHPUnit e não o da aplicação.
 */
class ElementEligibilityTest extends TestCase
{
    #[Test]
    public function an_element_applies_between_enrolment_and_exit_inclusive(): void
    {
        $element = new DateTimeImmutable('2026-10-15');

        $this->assertTrue(ElementEligibility::appliesTo(new DateTimeImmutable('2026-10-15'), null, [], $element));
        $this->assertTrue(ElementEligibility::appliesTo(new DateTimeImmutable('2026-09-14'), new DateTimeImmutable('2026-10-15'), [], $element));
        $this->assertFalse(ElementEligibility::appliesTo(new DateTimeImmutable('2026-10-16'), null, [], $element));
        $this->assertFalse(ElementEligibility::appliesTo(new DateTimeImmutable('2026-09-14'), new DateTimeImmutable('2026-10-14'), [], $element));
    }

    #[Test]
    public function a_non_attendance_window_in_force_on_the_element_date_removes_it(): void
    {
        $enrolledOn = new DateTimeImmutable('2026-09-14');
        $element = new DateTimeImmutable('2026-10-15');

        $this->assertFalse(ElementEligibility::appliesTo($enrolledOn, null, [['from' => '2026-10-01', 'until' => null]], $element));
        $this->assertFalse(ElementEligibility::appliesTo($enrolledOn, null, [['from' => '2026-10-15', 'until' => '2026-10-15']], $element));
        $this->assertTrue(ElementEligibility::appliesTo($enrolledOn, null, [['from' => '2026-10-16', 'until' => null]], $element));
        $this->assertTrue(ElementEligibility::appliesTo($enrolledOn, null, [['from' => '2026-10-01', 'until' => '2026-10-14']], $element));
    }
}

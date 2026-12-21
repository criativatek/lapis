<?php

namespace Tests\Unit\Assessment;

use App\Services\Assessment\Export\EvaluationSheetCellText;
use App\Support\Assessment\PercentageDisplay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A normalized percentage is CUT for display, never rounded: the band is assigned
 * from the unrounded value, so «49,46» must not read «49,5» beside «Insuficiente»
 * (49.5 is the threshold of «Suficiente»).
 */
class PercentageDisplayTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: ?string}>
     */
    public static function cases(): array
    {
        return [
            'just under the threshold' => ['49.46', '49.4'],
            'the threshold itself' => ['49.5', '49.5'],
            'the engine\'s last value below it' => ['49.499999', '49.4'],
            'float noise does not eat a tenth' => [69.5, '69.5'],
            'under 69.5' => ['69.49', '69.4'],
            'fifty' => ['50.0', '50.0'],
            'just under one hundred' => ['99.99', '99.9'],
            'one hundred' => ['100', '100.0'],
            'zero' => ['0', '0.0'],
            'null is empty' => [null, null],
            'not a number is empty' => ['abc', null],
        ];
    }

    #[Test]
    #[DataProvider('cases')]
    public function it_cuts_to_one_decimal(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, PercentageDisplay::truncate($value));
    }

    #[Test]
    public function it_can_cut_to_other_decimals_and_as_a_number(): void
    {
        $this->assertSame('49', PercentageDisplay::truncate('49.99', 0));
        $this->assertSame('49.99', PercentageDisplay::truncate('49.999', 2));
        $this->assertSame(49.4, PercentageDisplay::number('49.46'));
        $this->assertNull(PercentageDisplay::number(null));
    }

    #[Test]
    public function the_csv_and_paper_text_show_the_cut_value_with_their_own_separator(): void
    {
        $this->assertSame('49.4', EvaluationSheetCellText::percentage('49.46'));
        $this->assertSame('49,4', EvaluationSheetCellText::percentage('49.46', ','));
        $this->assertSame('49,5', EvaluationSheetCellText::percentage('49.5', ','));
        $this->assertSame('', EvaluationSheetCellText::percentage(null));
    }
}

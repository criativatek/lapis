<?php

namespace App\Support\Assessment;

use Illuminate\Cache\RateLimiter;

/**
 * Guessing codes is stopped by counting FAILURES only. A whole classroom — two of them — sits
 * behind one school address and types at the same time: a correct code never counts, however
 * many there are. There is a ceiling per address and one for the whole application.
 *
 * The space is 31^8 (about 850 thousand million) codes; the ceilings leave a guesser some
 * thousands of attempts a day against it.
 */
class SelfAssessmentCodeAttempts
{
    /** Wrong codes one address may send before it is refused for a while. */
    public const PER_ADDRESS = 100;

    /** Wrong codes from everywhere together before entry pauses for everybody. */
    public const OVERALL = 3000;

    public const WINDOW_SECONDS = 600;

    public function __construct(private readonly RateLimiter $limiter) {}

    public function exhausted(?string $address): bool
    {
        return $this->limiter->tooManyAttempts($this->addressKey($address), self::PER_ADDRESS)
            || $this->limiter->tooManyAttempts($this->overallKey(), self::OVERALL);
    }

    public function failed(?string $address): void
    {
        $this->limiter->hit($this->addressKey($address), self::WINDOW_SECONDS);
        $this->limiter->hit($this->overallKey(), self::WINDOW_SECONDS);
    }

    private function addressKey(?string $address): string
    {
        return 'self-assessment-code:'.sha1((string) $address);
    }

    private function overallKey(): string
    {
        return 'self-assessment-code:overall';
    }
}

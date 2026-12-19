<?php

namespace App\Support\Assessment;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Log;

/**
 * Guessing codes is stopped by counting FAILURES only, address by address. A whole classroom —
 * two of them — sits behind one school address and types at the same time: a correct code never
 * counts, however many there are.
 *
 * WHY GUESSING STAYS UNREASONABLE. A code is 8 characters from 31: 31^8 = 852 891 037 441, about
 * 8.5 × 10^11 (39.6 bits). One address may send PER_ADDRESS wrong codes in WINDOW_SECONDS, which is
 * at most 28 800 attempts a day. Against the few thousand codes that can be in use at once, that
 * gives one address roughly a one in 10^4 chance a day of landing on SOME card (and a code that
 * is guessed opens one form, once, for 45 minutes). A card also stops working 7 days after it is
 * issued, and its code is erased a day after that.
 *
 * NOBODY IS LOCKED OUT BY SOMEBODY ELSE. There is deliberately no ceiling that stops everyone: it
 * would let one person with a script pause the entry of every class in the country. What exists
 * instead:
 *   - the ceiling above, per address (an IPv6 address counts as its /64, the unit one subscriber
 *     is given, so changing the last bits buys nothing);
 *   - when wrong codes from everywhere together pass OVERALL, a suspicion — logged once per window
 *     and tightened only for the addresses that already sent UNDER_PRESSURE wrong codes. An
 *     address with a clean record (a class that has just sat down) is never affected.
 */
class SelfAssessmentCodeAttempts
{
    /** Wrong codes one address may send in a window before it is refused until the window ends. */
    public const PER_ADDRESS = 200;

    /** Wrong codes from everywhere together after which guessing is suspected. */
    public const OVERALL = 3000;

    /** While guessing is suspected, how many wrong codes an address is allowed. */
    public const UNDER_PRESSURE = 20;

    public const WINDOW_SECONDS = 600;

    public function __construct(private readonly RateLimiter $limiter) {}

    public function exhausted(?string $address): bool
    {
        $key = $this->addressKey($address);

        if ($this->limiter->tooManyAttempts($key, self::PER_ADDRESS)) {
            return true;
        }

        return $this->limiter->attempts($this->overallKey()) >= self::OVERALL
            && $this->limiter->attempts($key) >= self::UNDER_PRESSURE;
    }

    public function failed(?string $address): void
    {
        $this->limiter->hit($this->addressKey($address), self::WINDOW_SECONDS);

        // Only a number: no address, no code.
        if ($this->limiter->hit($this->overallKey(), self::WINDOW_SECONDS) === self::OVERALL) {
            Log::warning('self_assessment.code_guessing_suspected', [
                'wrong_codes' => self::OVERALL,
                'window_seconds' => self::WINDOW_SECONDS,
            ]);
        }
    }

    private function addressKey(?string $address): string
    {
        return 'self-assessment-code:'.sha1($this->unit((string) $address));
    }

    /** An IPv4 address, or the /64 an IPv6 address belongs to. */
    private function unit(string $address): string
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($address) : false;

        return $packed === false ? $address : 'v6:'.bin2hex(substr($packed, 0, 8));
    }

    private function overallKey(): string
    {
        return 'self-assessment-code:overall';
    }
}

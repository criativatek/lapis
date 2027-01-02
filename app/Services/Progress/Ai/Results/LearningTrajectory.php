<?php

namespace App\Services\Progress\Ai\Results;

use App\Services\Assessment\BuildResultsProgression;

/**
 * One subject's comparable results, oldest first, read into the pedagogical categories of
 * `docs/analise-individual-criterios.md`.
 *
 * NO THRESHOLD OF MAGNITUDE. No number of points or per cent decides anything here: what counts is
 * how many comparable moments there are, whether the sense repeats, which side of the scale's
 * positive level each result is on, and how recent it is. The constants below are how much
 * EVIDENCE a statement needs, never how big a change has to be.
 */
final readonly class LearningTrajectory
{
    /** One step is a comparison; two in the same sense, one after the other, are a direction. */
    public const STEPS_FOR_A_DIRECTION = 2;

    /** A return to the positive level seen once may be that day's; seen twice it can be said, with care. */
    public const MOMENTS_TO_CONFIRM_A_RECOVERY = 2;

    /** The same three moments a trend needs elsewhere in the application. */
    public const MOMENTS_FOR_CONSOLIDATION = 3;

    /** The recovery is under way and the result is still below the positive level. */
    public const RECOVERY_BELOW = 'below';

    /** Back at the positive level, without enough recent evidence to say it holds. */
    public const RECOVERY_UNCONFIRMED = 'unconfirmed';

    /** After a fall, going up for two or more moments and now at the positive level. */
    public const RECOVERY_PROGRESSIVE = 'progressive';

    /** Below before, at the positive level in the most recent moments, with no fall to tell. */
    public const RECOVERY_OVERCOME = 'overcome';

    /**
     * @param  list<array{moment: int, value: string, negative: bool|null, partial: bool}>  $points  comparable results, oldest first
     * @param  bool  $stale  the most recent moment has no result of this subject
     */
    public function __construct(public array $points, public bool $stale = false) {}

    public function count(): int
    {
        return count($this->points);
    }

    /** @return array{moment: int, value: string, negative: bool|null, partial: bool}|null */
    public function first(): ?array
    {
        return $this->points[0] ?? null;
    }

    /** @return array{moment: int, value: string, negative: bool|null, partial: bool}|null */
    public function latest(): ?array
    {
        return $this->points === [] ? null : $this->points[$this->count() - 1];
    }

    /** How many of the most recent steps go this way, one after the other. */
    public function run(string $direction): int
    {
        return $this->runEndingAt($this->count() - 1, $direction);
    }

    /** How many of the most recent moments are at the positive level. */
    public function positiveRun(): int
    {
        $run = 0;

        for ($index = $this->count() - 1; $index >= 0 && $this->points[$index]['negative'] === false; $index--) {
            $run++;
        }

        return $run;
    }

    /**
     * The fall the most recent rise comes after: where it started and where it ended.
     *
     * @return array{before: int, lowest: int}|null indexes into `$points`
     */
    public function fall(): ?array
    {
        $rises = $this->run('up');
        $lowest = $this->count() - 1 - $rises;

        if ($rises === 0 || $this->runEndingAt($lowest, 'down') === 0) {
            return null;
        }

        return ['before' => $lowest - $this->runEndingAt($lowest, 'down'), 'lowest' => $lowest];
    }

    public function consistentProgress(): bool
    {
        // A rise that comes after a fall is a recovery and is said as one.
        return $this->run('up') >= self::STEPS_FOR_A_DIRECTION && $this->fall() === null;
    }

    public function regression(): bool
    {
        return $this->run('down') >= self::STEPS_FOR_A_DIRECTION;
    }

    /** One of the `RECOVERY_*` states, or null when there is no recovery to speak of. */
    public function recovery(): ?string
    {
        $side = $this->latest()['negative'] ?? null;
        $rises = $this->run('up');

        if ($side === true) {
            // Still below: a single rise is not yet a direction.
            return $rises >= self::STEPS_FOR_A_DIRECTION ? self::RECOVERY_BELOW : null;
        }

        if ($side !== false) {
            return null;
        }

        $fall = $this->fall();

        if ($fall !== null && ($this->points[$fall['lowest']]['negative'] === true || $rises >= self::STEPS_FOR_A_DIRECTION)) {
            return $rises >= self::STEPS_FOR_A_DIRECTION && $this->recentIsSound(self::MOMENTS_TO_CONFIRM_A_RECOVERY)
                ? self::RECOVERY_PROGRESSIVE
                : self::RECOVERY_UNCONFIRMED;
        }

        if (! $this->everBelow()) {
            return null;
        }

        return $this->positiveRun() >= self::MOMENTS_TO_CONFIRM_A_RECOVERY && $this->recentIsSound(self::MOMENTS_TO_CONFIRM_A_RECOVERY)
            ? self::RECOVERY_OVERCOME
            : self::RECOVERY_UNCONFIRMED;
    }

    /**
     * Something that points to progress without being a consistent one: three or more moments, a rise
     * among them and no fall at all. Ups and downs are only a variation, however they end.
     */
    public function indicationOfProgress(): bool
    {
        return $this->count() > self::STEPS_FOR_A_DIRECTION
            && ! $this->hasFall()
            && $this->direction($this->first()['value'], $this->latest()['value']) === 'up'
            && ! $this->consistentProgress()
            && $this->recovery() === null;
    }

    /** One result below, between results at the positive level, and not seen again since. */
    public function isolatedDifficulty(): ?int
    {
        $below = array_keys(array_filter($this->points, fn (array $point): bool => $point['negative'] === true));

        if (count($below) !== 1 || $below[0] === 0 || $this->points[$below[0] - 1]['negative'] !== false
            || $this->positiveRun() < self::MOMENTS_TO_CONFIRM_A_RECOVERY
            || ! $this->recentIsSound(self::MOMENTS_TO_CONFIRM_A_RECOVERY)) {
            return null;
        }

        return $below[0];
    }

    public function consolidated(): bool
    {
        return $this->positiveRun() >= self::MOMENTS_FOR_CONSOLIDATION
            && $this->recentIsSound(self::MOMENTS_FOR_CONSOLIDATION)
            && ! $this->regression();
    }

    private function hasFall(): bool
    {
        for ($index = 1; $index < $this->count(); $index++) {
            if ($this->direction($this->points[$index - 1]['value'], $this->points[$index]['value']) === 'down') {
                return true;
            }
        }

        return false;
    }

    private function everBelow(): bool
    {
        return in_array(true, array_column($this->points, 'negative'), true);
    }

    /** The recent results that confirm something are all there and complete. */
    private function recentIsSound(int $moments): bool
    {
        return ! $this->stale && ! in_array(true, array_column(array_slice($this->points, -$moments), 'partial'), true);
    }

    private function runEndingAt(int $end, string $direction): int
    {
        $run = 0;

        for ($index = $end; $index >= 1; $index--) {
            if ($this->direction($this->points[$index - 1]['value'], $this->points[$index]['value']) !== $direction) {
                break;
            }

            $run++;
        }

        return $run;
    }

    private function direction(string $previous, string $current): ?string
    {
        return BuildResultsProgression::movement($previous, $current)['direction'] ?? null;
    }
}

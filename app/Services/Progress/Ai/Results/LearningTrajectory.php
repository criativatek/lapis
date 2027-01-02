<?php

namespace App\Services\Progress\Ai\Results;

use App\Services\Assessment\BuildResultsProgression;

/**
 * One subject's comparable results, oldest first, read into the pedagogical categories of
 * `docs/analise-individual-criterios.md`.
 *
 * NO UNIVERSAL THRESHOLD. No number of points or per cent decides anything here. Whether a change
 * is big enough to be progress, regression or recovery is told by the teacher's own scale: a change
 * of level in its bands, or crossing its positive level. Beside that count how many comparable
 * moments there are, whether the sense repeats and how recent it is. The constants below are how
 * much EVIDENCE a statement needs, never how big a change has to be.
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
     * @param  list<array{moment: int, value: string, negative: bool|null, level?: int|null, level_name?: string|null, partial: bool}>  $points  comparable results, oldest first
     * @param  bool  $stale  the most recent moment has no result of this subject
     */
    public function __construct(public array $points, public bool $stale = false) {}

    public function count(): int
    {
        return count($this->points);
    }

    /** @return array{moment: int, value: string, negative: bool|null, level?: int|null, level_name?: string|null, partial: bool}|null */
    public function first(): ?array
    {
        return $this->points[0] ?? null;
    }

    /** @return array{moment: int, value: string, negative: bool|null, level?: int|null, level_name?: string|null, partial: bool}|null */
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

    /**
     * Whether the most recent steps in this sense took the result to another level of the scale, or
     * across its positive level.
     */
    public function changedLevel(string $direction): bool
    {
        $steps = $this->run($direction);

        return $steps > 0 && $this->positionsDiffer($this->count() - 1 - $steps, $this->count() - 1);
    }

    /**
     * The fall the most recent rise comes after, when the scale sees it as one: another level, or
     * across the positive level. A fall inside one level is not one, whichever side it is on.
     *
     * @return array{before: int, lowest: int}|null
     */
    public function fallOnTheScale(): ?array
    {
        $fall = $this->fall();

        return $fall !== null && $this->positionsDiffer($fall['before'], $fall['lowest']) ? $fall : null;
    }

    public function consistentProgress(): bool
    {
        // A rise that comes after a fall is a recovery and is said as one.
        return $this->run('up') >= self::STEPS_FOR_A_DIRECTION && $this->changedLevel('up') && $this->fallOnTheScale() === null;
    }

    public function regression(): bool
    {
        return $this->run('down') >= self::STEPS_FOR_A_DIRECTION && $this->changedLevel('down');
    }

    /**
     * «up» or «down» when the sense repeats and the scale does not see another level — because the
     * result stayed in one, or because there are none; null otherwise.
     */
    public function repeatedSense(): ?string
    {
        foreach (['up', 'down'] as $direction) {
            if ($this->run($direction) >= self::STEPS_FOR_A_DIRECTION && ! $this->changedLevel($direction)) {
                return $direction;
            }
        }

        return null;
    }

    /** One of the `RECOVERY_*` states, or null when there is no recovery to speak of. */
    public function recovery(): ?string
    {
        $side = $this->latest()['negative'] ?? null;
        $rises = $this->run('up');

        if ($side === true) {
            // Still below: a single rise is not yet a direction, and one inside a level is slight.
            return $rises >= self::STEPS_FOR_A_DIRECTION && $this->changedLevel('up') ? self::RECOVERY_BELOW : null;
        }

        if ($side !== false) {
            return null;
        }

        if ($this->fallOnTheScale() !== null && $this->changedLevel('up')) {
            return $rises >= self::STEPS_FOR_A_DIRECTION && $this->recentIsSound(self::MOMENTS_TO_CONFIRM_A_RECOVERY)
                ? self::RECOVERY_PROGRESSIVE
                : self::RECOVERY_UNCONFIRMED;
        }

        if (! $this->everBelow()) {
            return null;
        }

        // Not «apparently overcome» while the latest result is going down.
        return $this->positiveRun() >= self::MOMENTS_TO_CONFIRM_A_RECOVERY && $this->recentIsSound(self::MOMENTS_TO_CONFIRM_A_RECOVERY)
            && $this->run('down') === 0
            ? self::RECOVERY_OVERCOME
            : self::RECOVERY_UNCONFIRMED;
    }

    /**
     * The latest step went up to another level and nothing confirms it yet: neither a second step
     * nor a recovery.
     */
    public function indicationOfProgress(): bool
    {
        $last = $this->count() - 1;

        return $this->run('up') === 1
            && $this->positionsDiffer($last - 1, $last)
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
            && ! $this->regression()
            // Nor when the latest step went down a level.
            && ! $this->changedLevel('down');
    }

    private function positionsDiffer(int $first, int $second): bool
    {
        $from = $this->points[$first];
        $to = $this->points[$second];

        return ($from['level'] ?? null) !== ($to['level'] ?? null)
            || ($from['negative'] !== null && $to['negative'] !== null && $from['negative'] !== $to['negative']);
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

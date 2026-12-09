<?php

namespace App\Support\Interventions;

use Carbon\CarbonInterface;

/**
 * Every legal framework Lapispro knows how to apply.
 *
 * Two entries today, both the Portuguese regime: the wording in force until
 * 2026-12-31 and the one Decreto-Lei n.º 208/2026 brings from 2027-01-01. Each
 * has its own code and its own dates, and a record is read under the one its
 * date falls in. A further amendment becomes a third entry, not a rewrite of
 * either; another country becomes an entry too. Neither touches the
 * pedagogical catalogue.
 *
 * No fictitious frameworks: a jurisdiction is only listed once its rules have
 * actually been read and encoded.
 *
 * Being listed is not the same as being applied. find() skips any version whose
 * status is not applicable, so a draft may be registered — and tested — long
 * before it is law, without ever reaching a teacher.
 */
final class LegalFrameworkRegistry
{
    /** @var list<InterventionLegalFramework> */
    private array $frameworks;

    /**
     * @param  list<InterventionLegalFramework>|null  $frameworks  overridable so tests can register a fictitious jurisdiction without shipping one
     */
    public function __construct(?array $frameworks = null)
    {
        $this->frameworks = $frameworks ?? [
            new PortugalInclusiveEducationFramework,
            new PortugalInclusiveEducationFramework2027,
        ];
    }

    /**
     * The framework in force in a jurisdiction on a date, or null when none is.
     *
     * Null here means "Lapispro has nothing for this place and time" — the caller
     * turns that into NullLegalFramework. It must never become a fallback to
     * some other jurisdiction's framework.
     */
    public function find(string $jurisdiction, CarbonInterface $date): ?InterventionLegalFramework
    {
        $normalised = self::normalise($jurisdiction);

        if ($normalised === null) {
            return null;
        }

        $applicable = [];

        foreach ($this->frameworks as $framework) {
            // The status check comes first and is not negotiable. A draft or a
            // published-but-not-yet-in-force version may legitimately sit in
            // this list — so it can be tested, inspected, and be ready on the
            // day it commences — and must never be handed to a teacher as the
            // law. Putting the guard here rather than at the call sites means a
            // future version cannot leak into the UI because somebody forgot an
            // `if` in a controller.
            if (! $framework->status()->isApplicable()) {
                continue;
            }

            if ($framework->jurisdiction() === $normalised && $framework->coversDate($date)) {
                $applicable[] = $framework;
            }
        }

        // EVERY candidate is collected before one is chosen, deliberately. The
        // obvious loop returns the first match, which means that when two
        // versions both claim a date — a configuration error — the legal
        // reading of every record on that date is decided by the order
        // somebody wrote a constructor, silently, and changes the day that
        // order changes. A date is governed by exactly one regime; anything
        // else is a bug that must be seen, not absorbed.
        if (count($applicable) > 1) {
            throw new OverlappingLegalFrameworksException(
                $normalised,
                $date->toDateString(),
                array_map(fn (InterventionLegalFramework $framework) => $framework->code(), $applicable),
            );
        }

        return $applicable[0] ?? null;
    }

    /**
     * Every version of a jurisdiction's regime that may be applied to something,
     * oldest first — the versions a form needs in hand to offer the catalogue of
     * whichever one the start date it is given falls in.
     *
     * The same status guard as find(): a draft is never in this list, however
     * early it is registered.
     *
     * @return list<InterventionLegalFramework>
     */
    public function versionsFor(string $jurisdiction): array
    {
        $normalised = self::normalise($jurisdiction);

        if ($normalised === null) {
            return [];
        }

        $versions = array_values(array_filter(
            $this->frameworks,
            fn (InterventionLegalFramework $framework) => $framework->status()->isApplicable()
                && $framework->jurisdiction() === $normalised,
        ));

        usort($versions, fn (InterventionLegalFramework $a, InterventionLegalFramework $b) => strcmp(
            (string) $a->validFrom()?->toDateString(),
            (string) $b->validFrom()?->toDateString(),
        ));

        return $versions;
    }

    /**
     * Defensive normalisation of a code that may have been typed or imported:
     * 'pt' and ' PT ' both mean Portugal. This is robustness, not validation —
     * proper ISO 3166-1 alpha-2 checking belongs with the institutional
     * onboarding that will eventually set this field.
     */
    public static function normalise(?string $jurisdiction): ?string
    {
        if ($jurisdiction === null) {
            return null;
        }

        $trimmed = strtoupper(trim($jurisdiction));

        return $trimmed === '' ? null : $trimmed;
    }
}

/**
 * Per-instrument percentage and qualitative-label helpers for the instrument
 * grading grid (resources/js/pages/instruments/Grid.vue).
 *
 * Extracted out of the Grid.vue <script setup> block so this logic is
 * reviewable and unit-testable in isolation from the Vue SFC. This project
 * has no frontend test runner yet (no Vitest/Jest configured) — pulling the
 * calculation into a plain TypeScript module means it is trivially testable
 * the day one is adopted, without needing to mount the component.
 */

type GradableItem = {
    id: number;
    points_possible: number;
    is_bonus: boolean;
};

type GradedCell = {
    state: string;
    points: number | null;
};

type ScaleBand = { label: string; band_min: string; band_max: string };

export type DomainAllocation = { domain_id: number; percent: number };

type GradableItemWithDomains = GradableItem & { domains: DomainAllocation[] };

export type DomainResult = {
    domain_id: number;
    earned: number;
    possible: number;
    /** Same null-means-nothing-graded convention as percentFor(). */
    percent: number | null;
    /**
     * Some, but not all, of the items allocated to this domain have any
     * state at all — the figures above are real, but not the domain's last
     * word yet. Mirrors instruments/Grid.vue's own per-instrument
     * isPartial(): a still-pending item is what makes a domain partial, not
     * merely "not assessed" — an absent or under_review item is a settled
     * cell (not outstanding) even though, like a pending one, it never
     * contributes to earned/possible (only 'assessed' does, matching
     * percentFor()).
     */
    isPartial: boolean;
};

/**
 * The points that count and the effective denominator of one student, exactly as the server sent
 * them (App\\Services\\Assessment\\InstrumentPointsSummary): the profile's absence rule and the
 * bonus rule are already applied there and are NOT redone here.
 */
export type PointsFigure = {
    counted: number | null;
    possible: number;
    /**
     * THE CLASSIFICATION OF THE ELEMENT, computed by the server in DECIMAL (counted / possible × 100, the
     * engine's canonical six places — InstrumentPointsSummary::classification). When present it is THE
     * figure: the client never divides again, so 99/200 is 49,5 % on every surface, never 49,4999…
     */
    percent_exact?: string | null;
    applies?: boolean;
    absent?: boolean;
    not_attending?: boolean;
    not_applicable_reason?: string;
};

/**
 * The note for a percentage whose effective denominator differs from the marks shown beside it
 * («8/20 · 80 %»); null when they are the same or there is nothing to divide.
 */
export function denominatorNote(figure: PointsFigure | null | undefined, shownMax: number | null): string | null {
    if (exactPercentFor(figure) === null || shownMax === null || Math.abs(figure!.possible - shownMax) < 1e-6) {
        return null;
    }

    return `percentagem sobre ${String(Number(figure!.possible.toFixed(4))).replace('.', ',')} pts avaliados`;
}

/**
 * The classification of the element in percent, unrounded: the server's exact value when it sent one
 * (percent_exact), otherwise counted / possible; null when there is nothing to divide.
 */
export function exactPercentFor(figure: PointsFigure | null | undefined): number | null {
    if (!figure || figure.counted === null || figure.possible <= 0) {
        return null;
    }

    if (typeof figure.percent_exact === 'string') {
        return Number(figure.percent_exact);
    }

    return (figure.counted / figure.possible) * 100;
}

/**
 * The same percentage to one decimal. A simple by-points indicator: no domain weighting — the
 * class/period's official result is computed by CalculationEngine, not by this function.
 */
export function percentFor(figure: PointsFigure | null | undefined): number | null {
    const exact = exactPercentFor(figure);

    return exact === null ? null : Math.round(exact * 10) / 10;
}

/**
 * The per-domain counterpart of percentFor(): one result per domain this
 * instrument's items are allocated to, aggregated across every item that
 * touches it — never a single item's own score read as "the domain's
 * result". A question split across two domains (item_domain_allocations)
 * contributes only its own allocated share to each: with Q1 100% Leitura and
 * Q2 60%/40% Leitura/Escrita, Leitura's result draws from Q1's full points
 * plus 60% of Q2's, mirroring exactly the allocation-splitting shape
 * CalculationEngine::calculateDomain() uses server-side for the official
 * class/period grade (fraction = allocation_percent/100, applied to both the
 * earned and possible side, bonus items excluded from the denominator only)
 * — but without replicating that method's domain weighting, eligibility, or
 * absence_mode. The feed for
 * qualitativeLabelFor() is the same either way: only the numerator/
 * denominator arithmetic differs from the instrument-wide total.
 *
 * @param items the instrument's items, each with its own domain allocations
 * @param cellFor looks up the cell for a given item id, or undefined if untouched
 */
export function domainResultsFor(
    items: GradableItemWithDomains[],
    cellFor: (itemId: number) => GradedCell | undefined,
): DomainResult[] {
    const domainIds: number[] = [];

    for (const item of items) {
        for (const allocation of item.domains) {
            if (!domainIds.includes(allocation.domain_id)) {
                domainIds.push(allocation.domain_id);
            }
        }
    }

    return domainIds.map((domainId) => {
        let earned = 0;
        let possible = 0;
        let touching = 0;
        // Any non-pending state counts as "resolved" for partial-detection —
        // matching instruments/Grid.vue's own per-instrument isPartial()
        // (an absent or under_review item is still a settled cell, not an
        // outstanding one), even though only 'assessed' ever contributes to
        // earned/possible below.
        let resolved = 0;
        let assessed = 0;

        for (const item of items) {
            const allocation = item.domains.find((candidate) => candidate.domain_id === domainId);

            if (!allocation) {
                continue;
            }

            touching += 1;
            const current = cellFor(item.id);

            if (current === undefined || current.state === 'pending') {
                continue;
            }

            resolved += 1;

            if (current.state === 'assessed' && current.points !== null) {
                const fraction = allocation.percent / 100;
                earned += current.points * fraction;

                if (!item.is_bonus) {
                    possible += item.points_possible * fraction;
                }

                assessed += 1;
            }
        }

        const percent = assessed === 0 || possible === 0 ? null : Math.round((earned / possible) * 1000) / 10;

        return {
            domain_id: domainId,
            earned: Math.round(earned * 100) / 100,
            possible: Math.round(possible * 100) / 100,
            percent,
            isPartial: resolved > 0 && resolved < touching,
        };
    });
}

/**
 * The scale band a percentage falls into, from the class's assessment-
 * profile scale bands (scaleBands prop). A match is inclusive on both ends,
 * mirroring only the inclusive-boundary convention of
 * CalculationEngine::combine()'s band-matching loop — it does not mirror
 * domain weighting, eligibility, or absence handling (see percentFor()).
 * Returns null when percent is null, or when no band matches (no profile
 * assigned to the class, its scale has no bands configured, or the percent
 * genuinely falls outside every band) — the caller renders "—" in that
 * case, never a guessed label.
 *
 * Generic over the band shape so a caller that also carries sequence/
 * is_negative (for qualitativeToneFor()) gets those fields back on the
 * matched band, not just label/band_min/band_max.
 */
export function scaleBandFor<T extends ScaleBand>(percent: number | null, scaleBands: T[]): T | null {
    if (percent === null) {
        return null;
    }

    // À sexta casa, como o motor (bcmath, seis casas): 17,9/20 dá 89,49999999999999 em vírgula flutuante, que
    // caía no intervalo entre «89,499999» e «89,5» e ficava sem menção. O valor exato do motor é 89,5.
    const engineValue = Number(percent.toFixed(6));

    return scaleBands.find((band) => engineValue >= Number(band.band_min) && engineValue <= Number(band.band_max)) ?? null;
}

/**
 * The qualitative label for a given percentage — see scaleBandFor() for the
 * matching rule. Kept as its own function since every existing caller only
 * ever wanted the label text.
 */
export function qualitativeLabelFor(percent: number | null, scaleBands: ScaleBand[]): string | null {
    return scaleBandFor(percent, scaleBands)?.label ?? null;
}

/**
 * Só para os testes: o payload `points` como o servidor o daria (InstrumentPointsSummary) quando não
 * há faltas contadas como zero — as células classificadas, e o ajuste do bónus indicado em cada teste.
 */
type FixtureItem = {
    id: number;
    group_index?: number;
    points_possible: number;
    is_bonus: boolean;
};
type FixtureScore = {
    enrollment_id: number;
    instrument_item_id: number;
    result_state: string;
    points_earned: number | null;
};

export function serverPointsFixture(
    items: FixtureItem[],
    scores: FixtureScore[],
    adjustments: Record<number, number> = {},
) {
    const figure = (own: FixtureScore[], adjustment = 0) => {
        const assessed = own.filter(
            (score) =>
                score.result_state === 'assessed' &&
                score.points_earned !== null,
        );

        return {
            counted:
                assessed.length === 0
                    ? null
                    : assessed.reduce(
                          (sum, score) => sum + score.points_earned!,
                          adjustment,
                      ),
            possible: assessed.reduce((sum, score) => {
                const item = items.find(
                    (candidate) => candidate.id === score.instrument_item_id,
                )!;

                return sum + (item.is_bonus ? 0 : item.points_possible);
            }, 0),
        };
    };

    return Object.fromEntries(
        [...new Set(scores.map((score) => score.enrollment_id))].map(
            (enrollment) => {
                const own = scores.filter(
                    (score) => score.enrollment_id === enrollment,
                );
                const groups = [
                    ...new Set(items.map((item) => item.group_index ?? 0)),
                ].map((group) => [
                    group,
                    figure(
                        own.filter(
                            (score) =>
                                (items.find(
                                    (item) =>
                                        item.id === score.instrument_item_id,
                                )?.group_index ?? 0) === group,
                        ),
                    ),
                ]);

                return [
                    enrollment,
                    {
                        ...figure(own, adjustments[enrollment] ?? 0),
                        groups: Object.fromEntries(groups),
                    },
                ];
            },
        ),
    );
}

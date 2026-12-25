import { describe, expect, it } from 'vitest';
import { ambientBackground } from './ambients';

describe('classroom ambients', () => {
    it('prefixes gradient ids per instance so they never collide', () => {
        const stage = ambientBackground('biblioteca', 'stage1');
        const thumbnail = ambientBackground('biblioteca', 'thumb1');
        const ids = (markup: string) =>
            [...markup.matchAll(/\bid="([^"]+)"/g)].map((match) => match[1]);

        expect(ids(stage).length).toBeGreaterThan(0);
        expect(ids(stage).every((id) => id.startsWith('stage1-'))).toBe(true);
        expect(ids(stage).filter((id) => ids(thumbnail).includes(id))).toEqual(
            [],
        );

        // Every url(#…) reference points to an id of the same instance.
        for (const [, reference] of stage.matchAll(/url\(#([^)]+)\)/g)) {
            expect(ids(stage)).toContain(reference);
        }
    });
});

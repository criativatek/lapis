import { afterEach, describe, expect, it, vi } from 'vitest';
import { describeOrigins, findPossibleStudents } from './possibleStudents';

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('describeOrigins', () => {
    it('joins the classes with the number the student has in each', () => {
        expect(
            describeOrigins({
                origins: [
                    { label: '8.º A', class_number: 12 },
                    { label: '8.º B', class_number: null },
                ],
            }),
        ).toBe('8.º A — n.º 12 · 8.º B');
    });

    it('is empty for a student without a class', () => {
        expect(describeOrigins({ origins: [] })).toBe('');
    });
});

describe('findPossibleStudents', () => {
    it('posts the name in the body, never in the address', async () => {
        const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: [{ ulid: 'x' }] }) });
        vi.stubGlobal('fetch', fetchMock);

        const found = await findPossibleStudents('/classes/c1/possible-students', { name: 'Maria Silva' });

        expect(found).toEqual([{ ulid: 'x' }]);
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/classes/c1/possible-students');
        expect(url).not.toContain('Maria');
        expect(init.method).toBe('POST');
        expect(JSON.parse(init.body)).toEqual({ name: 'Maria Silva' });
    });

    it('answers null when the request fails, so the caller carries on (the server checks again)', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false }));
        expect(await findPossibleStudents('/x', { name: 'a' })).toBeNull();

        vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')));
        expect(await findPossibleStudents('/x', { name: 'a' })).toBeNull();
    });
});

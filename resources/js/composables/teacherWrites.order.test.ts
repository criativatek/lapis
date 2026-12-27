import { router } from '@inertiajs/vue3';
import { describe, expect, it, vi } from 'vitest';
import { installWriteOrdering } from './teacherWrites';

/** Com o router REAL: se `post`/`put`/`patch`/`delete` deixarem de passar por `visit`, a ordem das escritas perde-se. */
describe('installWriteOrdering com o router do Inertia', () => {
    it('todas as escritas passam pelo `visit` que se envolve', () => {
        const visit = vi.fn();
        router.visit = visit;
        installWriteOrdering(router);

        router.post('/a');
        router.put('/b');
        router.patch('/c');
        router.delete('/d');

        expect(visit.mock.calls.map(([href]) => href)).toEqual(['/a', '/b', '/c', '/d']);
    });
});

import { describe, expect, it } from 'vitest';
import { needsPrivateNotice, resourceHost, safeResourceUrl } from './pedagogicalResources';

describe('pedagogicalResources', () => {
    it('only ever links to http(s) addresses', () => {
        expect(safeResourceUrl('https://exemplo.test/a?b=1')).toBe('https://exemplo.test/a?b=1');
        expect(safeResourceUrl(' http://exemplo.test ')).toBe('http://exemplo.test');

        for (const unsafe of ['javascript:alert(1)', 'JAVASCRIPT:alert(1)', 'data:text/html,x', 'file:///etc/passwd', '//exemplo.test', 'exemplo.test', '', null, undefined]) {
            expect(safeResourceUrl(unsafe)).toBeNull();
        }
    });

    it('shows the host without www', () => {
        expect(resourceHost('https://www.exemplo.test/caminho')).toBe('exemplo.test');
        expect(resourceHost('javascript:alert(1)')).toBeNull();
    });

    it('asks before referencing a private resource that was not chosen yet', () => {
        expect(needsPrivateNotice({ private: true }, false)).toBe(true);
        expect(needsPrivateNotice({ private: true }, true)).toBe(false);
        expect(needsPrivateNotice({ private: false }, false)).toBe(false);
    });
});

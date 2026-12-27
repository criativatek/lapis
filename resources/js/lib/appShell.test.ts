import { describe, expect, it } from 'vitest';
import { applyAppShell, isAppScreen } from './appShell';

describe('isAppScreen', () => {
    it.each([
        'Dashboard',
        'classes/Show',
        'settings/Profile',
        'admin/Index',
        'classroom/Show',
    ])('%s é da aplicação quando há sessão', (component) => {
        expect(isAppScreen(component, true)).toBe(true);
        expect(isAppScreen(component, false)).toBe(false);
    });

    it.each([
        'Welcome',
        'marketing/Plans',
        'legal/Document',
        'auth/Login',
        'student-progress/Print',
        'self-assessments/PublicAccess',
    ])('%s nunca veste a identidade', (component) => {
        expect(isAppScreen(component, true)).toBe(false);
    });

    it('põe e tira o atributo ao navegar', () => {
        applyAppShell('Dashboard', { auth: { user: { id: 1 } } });
        expect(document.documentElement.hasAttribute('data-app')).toBe(true);
        applyAppShell('Welcome', { auth: { user: { id: 1 } } });
        expect(document.documentElement.hasAttribute('data-app')).toBe(false);
    });
});

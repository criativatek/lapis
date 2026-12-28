import { describe, expect, it } from 'vitest';
import type { SharedNavSection } from '@/types';
import { isSetupSection } from './navZones';

function section(...keys: string[]): SharedNavSection {
    return {
        label: 'Grupo',
        items: keys.map(
            (key) => ({ key }) as SharedNavSection['items'][number],
        ),
    };
}

describe('zonas do menu: trabalho diário vs configuração (D3)', () => {
    it('configuração, instituição e ajuda são grupos de configuração', () => {
        expect(isSetupSection(section('assessment-profiles', 'settings'))).toBe(
            true,
        );
        expect(isSetupSection(section('team', 'institution'))).toBe(true);
        expect(isSetupSection(section('help', 'support'))).toBe(true);
    });

    it('a secção «Ajuda» com a «Turma de demonstração» continua a ser de configuração', () => {
        expect(isSetupSection(section('help', 'demo-class', 'support'))).toBe(
            true,
        );
    });

    it('um grupo com trabalho diário não é de configuração', () => {
        expect(isSetupSection(section('academic-structure', 'lessons'))).toBe(
            false,
        );
        expect(isSetupSection(section('dashboard'))).toBe(false);
        expect(isSetupSection(section())).toBe(false);
    });

    it('o menu do superior, num só grupo com o Painel, não é separado', () => {
        expect(
            isSetupSection(
                section('he-dashboard', 'he-units', 'he-years', 'he-settings'),
            ),
        ).toBe(false);
    });
});

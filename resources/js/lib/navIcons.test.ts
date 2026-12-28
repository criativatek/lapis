import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { LayoutGrid, LifeBuoy, MonitorPlay } from '@lucide/vue';
import { describe, expect, it } from 'vitest';
import { navIcon } from './navIcons';

/** Os nomes de ícone de config/navigation.php: o servidor envia o nome, este mapa dá o desenho. */
function configuredIcons(): string[] {
    const source = readFileSync(
        resolve(process.cwd(), 'config/navigation.php'),
        'utf-8',
    );

    return [
        ...new Set(
            [...source.matchAll(/'icon' => '(\w+)'/g)].map((match) => match[1]),
        ),
    ];
}

describe('ícones do menu', () => {
    it('cada ícone de config/navigation.php está registado (nenhum cai no neutro)', () => {
        const icons = configuredIcons();

        expect(icons.length).toBeGreaterThan(0);

        for (const name of icons) {
            if (name === 'LayoutGrid') {
                continue;
            }

            expect(navIcon(name), name).not.toBe(LayoutGrid);
        }
    });

    it('«Suporte» tem a boia e a «Turma de demonstração» o ecrã com «play»', () => {
        expect(navIcon('LifeBuoy')).toBe(LifeBuoy);
        expect(navIcon('MonitorPlay')).toBe(MonitorPlay);
    });

    it('um nome desconhecido cai no ícone neutro, sem rebentar', () => {
        expect(navIcon('NaoExiste')).toBe(LayoutGrid);
    });
});

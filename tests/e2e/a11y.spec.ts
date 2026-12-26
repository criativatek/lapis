import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from './support/fixtures';
import {
    frozen,
    openScreen,
    screens,
    sessionOf,
    themes,
} from './support/pages';

/**
 * Acessibilidade (axe-core, WCAG 2.0 a 2.2 A/AA). As violações que já existiam
 * estão em `a11y-baseline.json`: o teste só falha com violações NOVAS e avisa
 * das que desapareceram. `npm run test:e2e:a11y:update` regrava a linha de base.
 */
type Violation = { rule: string; impact: string; selector: string };

const baselinePath = fileURLToPath(
    new URL('./a11y-baseline.json', import.meta.url),
);
const readBaseline = (): Record<string, Violation[]> =>
    existsSync(baselinePath)
        ? (JSON.parse(readFileSync(baselinePath, 'utf8')) as Record<
              string,
              Violation[]
          >)
        : {};

/** Tira do seletor o que muda de execução para execução. */
const normalise = (selector: string): string =>
    selector
        .replace(/[0-9a-hjkmnp-tv-z]{26}/gi, ':ulid')
        .replace(/reka-[a-z-]+-v-[0-9-]+/g, 'reka-:id')
        .replace(/\[data-v-[0-9a-f]+\]/g, '');

const key = (violation: Violation): string =>
    `${violation.rule} | ${violation.selector}`;

for (const theme of themes) {
    for (const screen of screens) {
        const name = `${screen.name} (${theme.name})`;

        test.describe(name, () => {
            test.use({
                ...sessionOf(screen),
                ...frozen,
                colorScheme: theme.colorScheme,
            });

            test('sem violações novas', async ({ page }) => {
                await openScreen(page, screen);

                const results = await new AxeBuilder({ page })
                    .withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'])
                    .analyze();
                const found = results.violations
                    .flatMap((violation) =>
                        violation.nodes.map((node) => ({
                            rule: violation.id,
                            impact: violation.impact ?? 'sem impacto',
                            selector: normalise(node.target.join(' ')),
                        })),
                    )
                    .sort((a, b) => key(a).localeCompare(key(b)));
                const baseline = readBaseline();
                // Só com `--update-snapshots`: não fica nada ligado na sessão.
                const update = ['all', 'changed'].includes(
                    test.info().config.updateSnapshots,
                );

                if (update) {
                    console.warn(
                        `[axe] ${name}: A REGRAVAR a linha de base; este teste não valida nada.`,
                    );
                    baseline[name] = found;
                    const ordered = Object.fromEntries(
                        Object.entries(baseline).sort(([a], [b]) =>
                            a.localeCompare(b),
                        ),
                    );
                    writeFileSync(
                        baselinePath,
                        `${JSON.stringify(ordered, null, 4)}\n`,
                    );

                    return;
                }

                expect(
                    baseline[name],
                    'página sem linha de base: E2E_A11Y_UPDATE=1',
                ).toBeDefined();
                // Conta por chave: mais um elemento igual também é novo.
                const remaining = new Map<string, number>();

                for (const violation of baseline[name]) {
                    remaining.set(
                        key(violation),
                        (remaining.get(key(violation)) ?? 0) + 1,
                    );
                }

                const added = found.filter((violation) => {
                    const count = remaining.get(key(violation)) ?? 0;
                    remaining.set(key(violation), count - 1);

                    return count <= 0;
                });
                const gone = [...remaining].filter(([, count]) => count > 0);

                for (const [violation] of gone) {
                    console.warn(
                        `[axe] ${name}: já não ocorre, atualizar a linha de base — ${violation}`,
                    );
                }

                expect(added, 'violações novas').toEqual([]);
            });
        });
    }
}

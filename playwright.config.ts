import { defineConfig, devices } from '@playwright/test';
import { baseURL, teacherState } from './tests/e2e/support/data';

const viewport = { width: 1366, height: 768 };

/** Testes no browser (docs/testes-e2e.md). */
export default defineConfig({
    testDir: './tests/e2e',
    // Uma só base SQLite e um servidor que atende um pedido de cada vez.
    workers: 1,
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    // Sem repetições: um teste instável tem de se ver.
    retries: 0,
    timeout: 60_000,
    expect: { timeout: 15_000 },
    reporter: [['list'], ['html', { open: 'never' }]],
    use: {
        baseURL,
        locale: 'pt-PT',
        timezoneId: 'Europe/Lisbon',
        viewport,
        contextOptions: { reducedMotion: 'reduce' },
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        { name: 'setup', testMatch: /auth\.setup\.ts/ },
        {
            name: 'chromium',
            dependencies: ['setup'],
            use: {
                ...devices['Desktop Chrome'],
                viewport,
                storageState: teacherState,
            },
        },
        {
            // Só o que depende do motor: histórico, «Atrás» e saída da página.
            name: 'webkit',
            dependencies: ['setup'],
            grep: /@webkit/,
            use: {
                ...devices['Desktop Safari'],
                viewport,
                storageState: teacherState,
            },
        },
    ],
    webServer: {
        command: 'node tests/e2e/support/serve.mjs',
        url: `${baseURL}/up`,
        // Nunca aproveitar um servidor já a correr: podia ter outra base de dados.
        reuseExistingServer: false,
        timeout: 420_000,
        stdout: 'pipe',
    },
});

import { defineConfig, devices } from '@playwright/test';
import { baseURL, teacherState } from './tests/e2e/support/data';

const viewport = { width: 1366, height: 768 };
// O `locale` do contexto não chega ao <input type="date">: o formato segue a língua do
// próprio browser (sem isto aparece mm/dd/yyyy). Só Chromium; o WebKit não aceita o argumento.
const launchOptions = { args: ['--lang=pt-PT', '--disable-partial-raster'] };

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
    expect: {
        timeout: 15_000,
        // Nenhum píxel diferente, sem margem de cor (`threshold`, que por omissão
        // é 0,2 e deixava passar mudanças de tom): um algarismo trocado numa nota
        // muda cerca de 50, e duas capturas da mesma página saem iguais.
        toHaveScreenshot: { maxDiffPixels: 0, threshold: 0 },
    },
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
            testIgnore: /(visual|a11y)\.spec\.ts/,
            use: {
                ...devices['Desktop Chrome'],
                launchOptions,
                viewport,
                storageState: teacherState,
            },
        },
        {
            // Imagens de referência: ver docs/testes-e2e.md.
            name: 'visual',
            dependencies: ['setup'],
            testMatch: /visual\.spec\.ts/,
            use: {
                ...devices['Desktop Chrome'],
                launchOptions,
                viewport: { width: 1366, height: 900 },
                storageState: teacherState,
            },
        },
        {
            name: 'a11y',
            dependencies: ['setup'],
            testMatch: /a11y\.spec\.ts/,
            use: {
                ...devices['Desktop Chrome'],
                launchOptions,
                viewport: { width: 1366, height: 900 },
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

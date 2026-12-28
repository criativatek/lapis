/**
 * O ambiente isolado dos testes no browser: um `.env.e2e` próprio, uma base
 * SQLite descartável com dados sintéticos e o servidor PHP embutido numa porta
 * fixa. O Playwright arranca este ficheiro (`webServer`) e termina-o no fim.
 *
 * A aplicação PHP não lê o `.env` de quem desenvolve, e as variáveis dela
 * herdadas da linha de comandos são descartadas: as chaves de funcionalidades
 * ficam como a aplicação as traz por omissão. O isolamento não é total: o build
 * do Vite lê as `VITE_*` desse `.env` (docs/testes-e2e.md).
 */
import { execFileSync, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import {
    copyFileSync,
    existsSync,
    mkdirSync,
    openSync,
    readdirSync,
    readFileSync,
    rmSync,
    statSync,
    writeFileSync,
} from 'node:fs';
import { createServer } from 'node:net';
import { delimiter, dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../../', import.meta.url));
const settings = JSON.parse(
    readFileSync(new URL('./settings.json', import.meta.url), 'utf8'),
);
const port = Number(process.env.E2E_PORT ?? settings.port);
const database = join(root, 'database', 'e2e.sqlite');
const pristine = join(root, 'database', 'e2e.pristine.sqlite');
const work = join(root, 'tests', 'e2e', '.auth');
const windows = process.platform === 'win32';

if (existsSync(join(root, 'public', 'hot'))) {
    throw new Error(
        'Há um `npm run dev` ativo (public/hot). Pare-o antes dos testes e2e.',
    );
}

/** O executável PHP verdadeiro: no Windows, `php` pode ser um .bat (Herd). */
function phpBinary() {
    const command = process.env.E2E_PHP ?? 'php';

    return execFileSync(
        windows ? `"${command}"` : command,
        windows ? ['-r', '"echo PHP_BINARY;"'] : ['-r', 'echo PHP_BINARY;'],
        { encoding: 'utf8', shell: windows },
    ).trim();
}

const php = phpBinary();

const settingsForLaravel = {
    APP_NAME: 'Lapispro',
    APP_ENV: 'e2e',
    APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
    APP_DEBUG: 'true',
    APP_URL: `http://127.0.0.1:${port}`,
    APP_LOCALE: 'pt_PT',
    APP_FALLBACK_LOCALE: 'pt_PT',
    APP_FAKER_LOCALE: 'pt_PT',
    APP_TIMEZONE: 'Europe/Lisbon',
    APP_MAINTENANCE_DRIVER: 'file',
    BCRYPT_ROUNDS: '4',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: database.replaceAll('\\', '/'),
    DB_URL: '',
    SESSION_DRIVER: 'file',
    // Os testes que fixam a data do servidor precisam de cookies sem prazo.
    SESSION_EXPIRE_ON_CLOSE: 'true',
    CACHE_STORE: 'array',
    QUEUE_CONNECTION: 'sync',
    MAIL_MAILER: 'array',
    BROADCAST_CONNECTION: 'null',
    LOG_CHANNEL: 'single',
    INERTIA_SSR_ENABLED: 'false',
    PULSE_ENABLED: 'false',
    TELESCOPE_ENABLED: 'false',
    NIGHTWATCH_ENABLED: 'false',
};

const inherited = Object.fromEntries(
    Object.entries(process.env).filter(
        ([name]) =>
            !/^(APP|DB|LAPIS|CLASSROOM|SESSION|CACHE|QUEUE|MAIL|DEMO|BILLING|AWS|REDIS|INERTIA|VITE|E2E_SEEDER)_/i.test(
                name,
            ),
    ),
);
const pathName =
    Object.keys(inherited).find((name) => name.toUpperCase() === 'PATH') ??
    'PATH';
const env = {
    ...inherited,
    ...settingsForLaravel,
    // Sem isto, uma configuração em cache do programador passaria à frente.
    APP_CONFIG_CACHE: join(root, 'storage', 'framework', 'e2e-config.php'),
    [pathName]: `${dirname(php)}${delimiter}${inherited[pathName] ?? ''}`,
};

// A autorização do E2ESeeder vai só no ficheiro, nunca no ambiente do processo.
writeFileSync(
    join(root, '.env.e2e'),
    Object.entries({ ...settingsForLaravel, E2E_SEEDER_ALLOWED: '1' })
        .map(([name, value]) => `${name}="${value}"`)
        .join('\n') + '\n',
);

const run = (command, args, options = {}) =>
    execFileSync(command, args, {
        cwd: root,
        env,
        stdio: 'inherit',
        ...options,
    });
const artisan = (...args) => run(php, ['artisan', ...args]);

/** A data de alteração mais recente debaixo de uma pasta ou de um ficheiro. */
function newest(path) {
    const stats = statSync(path);

    if (!stats.isDirectory()) {
        return stats.mtimeMs;
    }

    // Gerados pelo Wayfinder a cada build: não são fonte.
    return readdirSync(path)
        .filter((name) => !['actions', 'routes', 'wayfinder'].includes(name))
        .reduce(
            (latest, name) => Math.max(latest, newest(join(path, name))),
            0,
        );
}

const manifest = join(root, 'public', 'build', 'manifest.json');
// `app` e `routes` contam por causa do Wayfinder, que gera código a partir deles.
const sources = [
    'app',
    'resources',
    'routes',
    'vite.config.ts',
    'package-lock.json',
];
const stale =
    !existsSync(manifest) ||
    sources.some(
        (source) => newest(join(root, source)) > statSync(manifest).mtimeMs,
    );

if (stale || process.env.E2E_BUILD === '1') {
    console.log('[e2e] a construir o frontend…');
    run('npm', ['run', 'build'], { shell: windows });
}

mkdirSync(work, { recursive: true });
rmSync(database, { force: true });
writeFileSync(database, '');

console.log('[e2e] a preparar a base de dados sintética…');
artisan('migrate:fresh', '--force');
// Os dados nascem na data fixa usada pelas imagens de referência.
const clock = join(root, 'tests/e2e/support/frozen-clock.php');
const seed = (...args) =>
    run(
        php,
        [
            '-d',
            `auto_prepend_file=${clock}`,
            'artisan',
            'db:seed',
            '--force',
            ...args,
        ],
        { env: { ...env, E2E_SEED_NOW: settings.frozenNow } },
    );
seed();
seed('--class=E2ESeeder');
seed('--class=E2EHigherEducationSeeder');
run(php, ['tests/e2e/support/make-fixtures.php', work]);
copyFileSync(database, pristine);

// Cada arranque tem um nome, que os testes confirmam em todas as reposições.
const instance = randomBytes(16).toString('hex');
writeFileSync(join(work, 'instancia'), instance);
env.E2E_INSTANCE = instance;

await new Promise((resolve, reject) => {
    const probe = createServer()
        .once('error', () =>
            reject(
                new Error(
                    `A porta ${port} está ocupada. Indique outra em E2E_PORT.`,
                ),
            ),
        )
        .listen(port, '127.0.0.1', () => probe.close(resolve));
});

const log = openSync(join(root, 'storage', 'logs', 'e2e-server.log'), 'w');
// O servidor embutido e não o `artisan serve`: este, no Windows, tira o TEMP ao
// processo filho e o SQLite deixa de poder abrir transações encadeadas.
const server = spawn(
    php,
    [
        '-d',
        `auto_prepend_file=${clock}`,
        '-S',
        `127.0.0.1:${port}`,
        join(
            root,
            'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php',
        ),
    ],
    { cwd: join(root, 'public'), env, stdio: ['ignore', log, log] },
);

server.on('exit', (code) => process.exit(code ?? 1));

for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => server.kill(signal));
}

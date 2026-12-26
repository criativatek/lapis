import { copyFileSync, existsSync, readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import { fileURLToPath } from 'node:url';
import settings from './settings.json' with { type: 'json' };

export { settings };

export const port = Number(process.env.E2E_PORT ?? settings.port);
export const baseURL = `http://127.0.0.1:${port}`;

const fromRoot = (path: string): string =>
    fileURLToPath(new URL(`../../../${path}`, import.meta.url));

const databasePath = fromRoot('database/e2e.sqlite');

export const frozenNow = settings.frozenNow;
export const teacherState = fromRoot('tests/e2e/.auth/professor.json');
export const rosterFile = fromRoot('tests/e2e/.auth/lista.xlsx');
export const photosFile = fromRoot('tests/e2e/.auth/fotos.docx');

/** Repõe a base tal como o seeder a deixou. As sessões vivem em ficheiros e não se perdem. */
export async function resetDatabase(): Promise<void> {
    // O servidor atende um pedido de cada vez: quando este responde, o que
    // ficara do teste anterior já acabou.
    const response = await fetch(`${baseURL}/up`);
    const instanceFile = fromRoot('tests/e2e/.auth/instancia');

    if (!existsSync(instanceFile)) {
        throw new Error(
            'Falta tests/e2e/.auth/instancia: corra primeiro o projeto setup, com o servidor dos testes (não use --no-deps).',
        );
    }

    const instance = readFileSync(instanceFile, 'utf8');

    if (response.headers.get('x-e2e-instance') !== instance) {
        throw new Error(
            `O servidor em ${baseURL} não é o destes testes. Indique outra porta em E2E_PORT.`,
        );
    }

    copyFileSync(fromRoot('database/e2e.pristine.sqlite'), databasePath);
}

type Row = Record<string, string | number | null>;

function withDatabase<T>(work: (database: DatabaseSync) => T): T {
    const database = new DatabaseSync(databasePath);

    try {
        database.exec('PRAGMA busy_timeout = 10000');

        return work(database);
    } finally {
        database.close();
    }
}

export function query(sql: string, ...values: (string | number)[]): Row[] {
    return withDatabase(
        (database) => database.prepare(sql).all(...values) as Row[],
    );
}

export function execute(sql: string, ...values: (string | number)[]): void {
    withDatabase((database) => database.prepare(sql).run(...values));
}

export type Grid = {
    classUlid: string;
    instrumentUlid: string;
    path: string;
    itemIds: number[];
};

/** A primeira grelha do cenário: Q1, Q2 e Q3, seis alunos fictícios. */
export function grid(): Grid {
    const [instrument] = query(
        `select instruments.id, instruments.ulid, classes.ulid as class_ulid
           from instruments join classes on classes.id = instruments.class_id
          where instruments.title = ?`,
        'Teste de Compreensão Leitora',
    );

    return {
        classUlid: String(instrument.class_ulid),
        instrumentUlid: String(instrument.ulid),
        path: `/instruments/${instrument.ulid}`,
        itemIds: query(
            'select id from instrument_items where instrument_id = ? order by code',
            Number(instrument.id),
        ).map((item) => Number(item.id)),
    };
}

const scoreOf = `from student_item_scores
    where instrument_item_id = ?
      and enrollment_id = (select id from enrollments where class_number = ?)`;

/** A classificação GRAVADA no servidor (`null` se não há nenhuma). */
export function score(itemId: number, classNumber: number): number | null {
    const [row] = query(`select points_earned ${scoreOf}`, itemId, classNumber);

    return row?.points_earned == null ? null : Number(row.points_earned);
}

/** Outra pessoa grava a mesma célula entretanto (conflito de versões). */
export function changeElsewhere(
    itemId: number,
    classNumber: number,
    points: number,
): void {
    execute(
        `update student_item_scores
            set points_earned = ?, lock_version = lock_version + 1
          where instrument_item_id = ?
            and enrollment_id = (select id from enrollments where class_number = ?)`,
        points,
        itemId,
        classNumber,
    );
}

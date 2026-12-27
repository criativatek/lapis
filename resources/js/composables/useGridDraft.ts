export type CellSnapshot = {
    state: string;
    points: number | null;
    reason: string | null;
};

export type DraftCell = CellSnapshot & {
    /**
     * O que o servidor tinha nesta célula quando o rascunho foi escrito. Ausente nos rascunhos
     * do formato anterior — que, por isso, nunca se aplicam por cima de um valor gravado.
     */
    base?: CellSnapshot;
    /**
     * Quando este valor foi escrito. Fica com a célula enquanto o valor for o mesmo, para que
     * gravar o rascunho outra vez não lhe renove a data nem a validade.
     */
    savedAt?: string;
};

export type GridDraftScope = {
    organizationUlid: string;
    userId: number;
    instrumentUlid: string;
};

type StructuralItem = {
    id: number;
    points_possible: number | null;
    is_bonus: boolean;
    domains: Array<{
        domain_id: number;
        percent: number;
    }>;
};

type GridDraft = {
    cells: Record<string, DraftCell>;
    savedAt: string;
    structuralFingerprint: string;
};

const WRITE_DELAY_MS = 400;
const KEY_PREFIX = 'lapis:grid-draft';

/**
 * Validade de cada valor de um rascunho local. Trinta dias cobrem as férias mais longas a meio do
 * ano letivo sem deixar notas de alunos indefinidamente num browser que pode ser partilhado.
 */
export const DRAFT_TTL_MS = 30 * 24 * 60 * 60 * 1000;

/** Sem data legível não se sabe a idade: conta como expirado. */
function isExpired(savedAt: unknown): boolean {
    const savedTime = typeof savedAt === 'string' ? Date.parse(savedAt) : NaN;

    return Number.isNaN(savedTime) || Date.now() - savedTime > DRAFT_TTL_MS;
}

/**
 * Tira de um rascunho os valores expirados (cada célula pela sua data; no formato anterior, pela
 * do rascunho). Devolve quantos tirou.
 */
function pruneExpiredCells(draft: {
    cells: Record<string, DraftCell>;
    savedAt?: unknown;
}): number {
    let removed = 0;

    for (const [key, cell] of Object.entries(draft.cells)) {
        if (isExpired(cell?.savedAt ?? draft.savedAt)) {
            delete draft.cells[key];
            removed++;
        }
    }

    return removed;
}

/**
 * Apaga os valores expirados de todas as grelhas deste browser — incluindo os de grelhas que
 * nunca mais se abrem. Só toca em chaves próprias com uma data legível. Devolve quantos valores
 * apagou dos rascunhos deste utilizador (os de outras pessoas não lhe são anunciados).
 */
function removeExpiredDrafts(userId: number): number {
    let ownRemoved = 0;

    try {
        const keys = Array.from({ length: localStorage.length }, (_, index) =>
            localStorage.key(index),
        );

        for (const key of keys) {
            if (!key?.startsWith(`${KEY_PREFIX}:`)) {
                continue;
            }

            try {
                const draft = JSON.parse(localStorage.getItem(key) ?? 'null');

                if (Number.isNaN(Date.parse(draft?.savedAt)) || !draft.cells) {
                    continue;
                }

                const removed = pruneExpiredCells(draft);

                if (removed === 0) {
                    continue;
                }

                if (Object.keys(draft.cells).length === 0) {
                    localStorage.removeItem(key);
                } else {
                    localStorage.setItem(key, JSON.stringify(draft));
                }

                // lapis:grid-draft:{organização}:{utilizador}:{instrumento}
                if (key.split(':')[3] === String(userId)) {
                    ownRemoved += removed;
                }
            } catch {
                // Um rascunho ilegível é tratado quando a própria grelha o ler.
            }
        }
    } catch {
        // Browser storage is optional and may be unavailable or blocked.
    }

    return ownRemoved;
}

export function computeStructuralFingerprint(items: StructuralItem[]): string {
    return JSON.stringify(
        items
            .map((item) => ({
                id: item.id,
                points_possible: item.points_possible,
                is_bonus: item.is_bonus,
                domains: item.domains
                    .map((domain) => ({
                        domain_id: domain.domain_id,
                        percent: domain.percent,
                    }))
                    .sort(
                        (first, second) => first.domain_id - second.domain_id,
                    ),
            }))
            .sort((first, second) => first.id - second.id),
    );
}

export function useGridDraft(
    scope: GridDraftScope,
    currentFingerprint: string,
) {
    const storageKey = [
        KEY_PREFIX,
        scope.organizationUlid,
        scope.userId,
        scope.instrumentUlid,
    ].join(':');

    let pendingCells: Record<string, DraftCell> | null = null;
    let pendingFingerprint = currentFingerprint;
    let writeTimer: ReturnType<typeof setTimeout> | null = null;

    let expiredCount = removeExpiredDrafts(scope.userId);
    // O último valor conhecido de cada célula, para lhe conservar a data.
    let knownCells: Record<string, DraftCell> = {};

    function removeStoredDraft(): void {
        try {
            localStorage.removeItem(storageKey);
        } catch {
            // Browser storage is optional and may be unavailable or blocked.
        }
    }

    function isDraftCell(value: unknown): value is DraftCell {
        if (typeof value !== 'object' || value === null) {
            return false;
        }

        const cell = value as Partial<DraftCell>;

        return (
            typeof cell.state === 'string' &&
            (typeof cell.points === 'number' || cell.points === null) &&
            (typeof cell.reason === 'string' || cell.reason === null)
        );
    }

    function isGridDraft(value: unknown): value is GridDraft {
        if (typeof value !== 'object' || value === null) {
            return false;
        }

        const draft = value as Partial<GridDraft>;

        return (
            typeof draft.savedAt === 'string' &&
            typeof draft.structuralFingerprint === 'string' &&
            typeof draft.cells === 'object' &&
            draft.cells !== null &&
            Object.values(draft.cells).every(isDraftCell)
        );
    }

    function persistPendingDraft(): void {
        if (pendingCells === null) {
            return;
        }

        const draft: GridDraft = {
            cells: pendingCells,
            savedAt: new Date().toISOString(),
            structuralFingerprint: pendingFingerprint,
        };

        pendingCells = null;

        try {
            localStorage.setItem(storageKey, JSON.stringify(draft));
        } catch {
            // A local draft must never prevent the grading grid from working.
        }
    }

    /** A data de antes se o valor não mudou; senão, agora. */
    function writtenAt(key: string, cell: DraftCell): string {
        const known = knownCells[key];

        return known?.savedAt &&
            known.state === cell.state &&
            known.points === cell.points &&
            known.reason === cell.reason
            ? known.savedAt
            : new Date().toISOString();
    }

    /**
     * `fingerprint`: a estrutura sobre a qual as células foram escritas, quando não é a atual (um
     * rascunho antigo ainda por decidir mantém o aviso de estrutura alterada).
     */
    function writeDraft(
        cells: Record<string, DraftCell>,
        fingerprint: string = currentFingerprint,
    ): void {
        pendingFingerprint = fingerprint;
        pendingCells = Object.fromEntries(
            Object.entries(cells).map(([key, cell]) => [
                key,
                {
                    state: cell.state,
                    points: cell.points,
                    reason: cell.reason,
                    savedAt: cell.savedAt ?? writtenAt(key, cell),
                    ...(cell.base
                        ? {
                              base: {
                                  state: cell.base.state,
                                  points: cell.base.points,
                                  reason: cell.base.reason,
                              },
                          }
                        : {}),
                },
            ]),
        );

        knownCells = { ...pendingCells };

        if (writeTimer !== null) {
            clearTimeout(writeTimer);
        }

        writeTimer = setTimeout(() => {
            writeTimer = null;
            persistPendingDraft();
        }, WRITE_DELAY_MS);
    }

    function flush(): void {
        if (writeTimer !== null) {
            clearTimeout(writeTimer);
            writeTimer = null;
        }

        persistPendingDraft();
    }

    function readDraft(): GridDraft | null {
        try {
            const storedDraft = localStorage.getItem(storageKey);

            if (storedDraft === null) {
                return null;
            }

            const parsedDraft: unknown = JSON.parse(storedDraft);

            if (!isGridDraft(parsedDraft)) {
                removeStoredDraft();

                return null;
            }

            expiredCount += pruneExpiredCells(parsedDraft);

            if (Object.keys(parsedDraft.cells).length === 0) {
                removeStoredDraft();

                return null;
            }

            for (const cell of Object.values(parsedDraft.cells)) {
                cell.savedAt ??= parsedDraft.savedAt;
            }

            knownCells = { ...parsedDraft.cells, ...pendingCells };

            return parsedDraft;
        } catch {
            removeStoredDraft();

            return null;
        }
    }

    function isCompatible(): boolean {
        return readDraft()?.structuralFingerprint === currentFingerprint;
    }

    function reconcileSaved(savedKeys: string[]): void {
        flush();

        const draft = readDraft();

        if (draft === null) {
            return;
        }

        for (const savedKey of savedKeys) {
            delete draft.cells[savedKey];
            delete knownCells[savedKey];
        }

        if (Object.keys(draft.cells).length === 0) {
            removeStoredDraft();

            return;
        }

        try {
            localStorage.setItem(storageKey, JSON.stringify(draft));
        } catch {
            // A failed reconciliation must not interrupt a successful server save.
        }
    }

    /** O professor voltou a mexer na célula: a próxima escrita data-a de agora. */
    function renewCell(key: string): void {
        delete knownCells[key];
    }

    function clearDraft(): void {
        if (writeTimer !== null) {
            clearTimeout(writeTimer);
            writeTimer = null;
        }

        pendingCells = null;
        knownCells = {};
        removeStoredDraft();
    }

    return {
        writeDraft,
        flush,
        readDraft,
        isCompatible,
        reconcileSaved,
        clearDraft,
        renewCell,
        /** Valores deste utilizador apagados por terem expirado. */
        expiredCount: () => expiredCount,
    };
}

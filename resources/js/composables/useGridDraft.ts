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
 * Validade de um rascunho local. Catorze dias cobrem uma interrupção de duas semanas (a maior
 * pausa habitual a meio de um período) sem deixar notas de alunos indefinidamente num browser que
 * pode ser partilhado; ao fim desse tempo, a grelha gravada já é a referência.
 */
export const DRAFT_TTL_MS = 14 * 24 * 60 * 60 * 1000;

/** Sem data legível não se sabe a idade: conta como expirado. */
function isExpired(savedAt: string): boolean {
    const savedTime = Date.parse(savedAt);

    return Number.isNaN(savedTime) || Date.now() - savedTime > DRAFT_TTL_MS;
}

/**
 * Apaga os rascunhos expirados de todas as grelhas deste browser — incluindo os de grelhas que
 * nunca mais se abrem. Só toca em chaves próprias com uma data comprovadamente antiga.
 */
function removeExpiredDrafts(): void {
    try {
        const keys = Array.from({ length: localStorage.length }, (_, index) =>
            localStorage.key(index),
        );

        for (const key of keys) {
            if (!key?.startsWith(`${KEY_PREFIX}:`)) {
                continue;
            }

            try {
                const savedAt: unknown = JSON.parse(
                    localStorage.getItem(key) ?? 'null',
                )?.savedAt;

                if (typeof savedAt === 'string' && isExpired(savedAt)) {
                    localStorage.removeItem(key);
                }
            } catch {
                // Um rascunho ilegível é tratado quando a própria grelha o ler.
            }
        }
    } catch {
        // Browser storage is optional and may be unavailable or blocked.
    }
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

    removeExpiredDrafts();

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

            if (!isGridDraft(parsedDraft) || isExpired(parsedDraft.savedAt)) {
                removeStoredDraft();

                return null;
            }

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

    function clearDraft(): void {
        if (writeTimer !== null) {
            clearTimeout(writeTimer);
            writeTimer = null;
        }

        pendingCells = null;
        removeStoredDraft();
    }

    return {
        writeDraft,
        flush,
        readDraft,
        isCompatible,
        reconcileSaved,
        clearDraft,
    };
}

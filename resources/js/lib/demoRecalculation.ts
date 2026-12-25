import type { DemoDomain, DemoInstrument, DemoSheet } from '@/lib/demo';

/**
 * O RECÁLCULO LIVRE da turma de demonstração, do lado do cliente.
 *
 * NADA AQUI CALCULA UMA NOTA. O cliente só junta as alterações do professor,
 * envia-as ao servidor (`POST /demonstracao/recalcular`) DEPOIS de concluída
 * cada alteração — no blur, no Enter, ao escolher um estado ou em «Aplicar»,
 * nunca a cada tecla — e mostra o que o motor real devolveu.
 *
 * NUNCA UM RESULTADO DESATUALIZADO: cada envio tem um número de sequência e o
 * anterior é cancelado (AbortController). Uma resposta que chegue depois de
 * outra mais recente, ou depois de «Repor o exemplo», é descartada.
 */

/** Os estados que o professor pode escolher numa célula (a lista fechada do servidor). */
export type DemoCellState = 'assessed' | 'absent' | 'not_applicable' | 'pending';

export const DEMO_CELL_STATES: { value: DemoCellState; label: string }[] = [
    { value: 'assessed', label: 'Avaliado' },
    { value: 'absent', label: 'Faltou' },
    { value: 'not_applicable', label: 'Não aplicável' },
    { value: 'pending', label: 'Por registar' },
];

export type DemoEditorItem = { code: string; label: string; points: number; bonus: boolean };

export type DemoEditorInstrument = { key: string; title: string; applied_on: string; items: DemoEditorItem[] };

/** Uma célula do cenário: pontos, 'absent', 'not_applicable'; sem chave = por registar. */
export type DemoScenarioCell = number | 'absent' | 'not_applicable';

export type DemoEditor = {
    scenario: string;
    maxChanges: number;
    instruments: DemoEditorInstrument[];
    cells: Record<string, Record<string, Record<string, DemoScenarioCell>>>;
    weights: Record<string, string>;
};

export type DemoCellValue = { state: DemoCellState; points: number | null };

export type DemoCellChange = DemoCellValue & { instrument: string; student: string; item: string };

export type DemoAnalysis = {
    global: DemoAnalysisDimension;
    domains: Record<string, DemoAnalysisDimension>;
};

export type DemoAnalysisDimension = {
    universe: number;
    classified: number;
    mean: string | null;
    median: string | null;
    min: string | null;
    max: string | null;
    qualitative: {
        available: boolean;
        total: number;
        unplaced: number;
        categories: { key: string; code: string; label: string; sequence: number; count: number; percent: string | null }[];
    };
};

export type DemoRecalculationResult = {
    sheet: DemoSheet;
    /** Os elementos do exemplo original, com as classificações por registar contadas sobre as alterações. */
    instruments: DemoInstrument[];
    domains: DemoDomain[];
    analysis: DemoAnalysis;
    changes: number;
};

export type DemoRecalculationBody = {
    scenario: string;
    cells: { instrument: string; student: string; item: string; state: DemoCellState; points?: number }[];
    weights?: Record<string, number>;
};

export function cellKey(instrument: string, student: string, item: string): string {
    return `${instrument}|${student}|${item}`;
}

/** O valor de partida de uma célula, tal como está no cenário fictício. */
export function originalCell(editor: DemoEditor, instrument: string, student: string, item: string): DemoCellValue {
    const value = editor.cells[instrument]?.[student]?.[item];

    if (value === undefined) {
        return { state: 'pending', points: null };
    }

    if (value === 'absent' || value === 'not_applicable') {
        return { state: value, points: null };
    }

    return { state: 'assessed', points: value };
}

export function sameCell(left: DemoCellValue, right: DemoCellValue): boolean {
    return left.state === right.state && (left.state !== 'assessed' || left.points === right.points);
}

/**
 * «19,5» ou «19.5» → 19.5. Devolve null para o que não é um número com até duas
 * casas decimais. É só a leitura do campo; os limites decide-os o servidor
 * (e o campo mostra-os antes, para poupar um pedido recusado).
 */
export function parsePoints(text: string): number | null {
    const normalised = text.trim().replace(',', '.');

    if (!/^\d+(\.\d{1,2})?$/.test(normalised)) {
        return null;
    }

    return Number(normalised);
}

/** A soma das ponderações em centésimos, sem erros de vírgula flutuante. */
export function weightsTotal(weights: Record<string, string>): number | null {
    let hundredths = 0;

    for (const text of Object.values(weights)) {
        const value = parsePoints(text);

        if (value === null) {
            return null;
        }

        hundredths += Math.round(value * 100);
    }

    return hundredths / 100;
}

export function weightsChanged(editor: DemoEditor, weights: Record<string, string>): boolean {
    return Object.entries(editor.weights).some(([key, original]) => parsePoints(weights[key] ?? '') !== parsePoints(original));
}

export function buildBody(editor: DemoEditor, changes: DemoCellChange[], weights: Record<string, string> | null): DemoRecalculationBody {
    const body: DemoRecalculationBody = {
        scenario: editor.scenario,
        cells: changes.map((change) =>
            change.state === 'assessed'
                ? { instrument: change.instrument, student: change.student, item: change.item, state: change.state, points: change.points ?? 0 }
                : { instrument: change.instrument, student: change.student, item: change.item, state: change.state },
        ),
    };

    if (weights !== null) {
        body.weights = Object.fromEntries(Object.entries(weights).map(([key, text]) => [key, parsePoints(text) ?? 0]));
    }

    return body;
}

function xsrfToken(): string {
    return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
}

/** Um erro que o servidor explicou (validação, limite de pedidos). */
export class DemoRecalculationRefused extends Error {
    constructor(
        message: string,
        public readonly status: number,
        public readonly errors: Record<string, string[]> = {},
    ) {
        super(message);
    }
}

export type DemoSend = (body: DemoRecalculationBody, signal: AbortSignal) => Promise<DemoRecalculationResult>;

/** O envio real: `fetch` com o token CSRF da sessão. */
export const sendRecalculation: DemoSend = async (body, signal) => {
    const response = await fetch('/demonstracao/recalcular', {
        method: 'POST',
        credentials: 'same-origin',
        signal,
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify(body),
    });

    if (response.status === 429) {
        throw new DemoRecalculationRefused('Muitos recálculos seguidos. Aguarde um minuto e tente de novo.', 429);
    }

    if (response.status === 422) {
        const payload = (await response.json()) as { message?: string; errors?: Record<string, string[]> };
        const first = Object.values(payload.errors ?? {})[0]?.[0];

        throw new DemoRecalculationRefused(first ?? 'A alteração não é válida.', 422, payload.errors ?? {});
    }

    // Uma recusa do servidor com motivo (por exemplo, a assinatura suspensa deixa o módulo das
    // turmas só para consulta): diz-se o motivo real, e não «Tente de novo», que não resolveria.
    if (response.status === 403) {
        const payload = (await response.json().catch(() => ({}))) as { message?: string };

        throw new DemoRecalculationRefused(
            payload.message && payload.message.trim() !== '' ? payload.message : 'Não tem acesso ao recálculo da demonstração nesta organização.',
            403,
        );
    }

    if (!response.ok) {
        throw new DemoRecalculationRefused('Não foi possível recalcular. Tente de novo.', response.status);
    }

    return (await response.json()) as DemoRecalculationResult;
};

export type DemoRecalculatorCallbacks = {
    onPending: () => void;
    onResult: (result: DemoRecalculationResult) => void;
    onError: (error: Error) => void;
};

/**
 * O agendador do recálculo: espera `delayMs` depois da última alteração
 * concluída (várias alterações seguidas, por exemplo ao percorrer os campos com
 * o Tab, dão UM pedido), cancela o pedido anterior e só aceita a resposta do
 * mais recente.
 */
export function createRecalculator(send: DemoSend, callbacks: DemoRecalculatorCallbacks, delayMs = 300) {
    let timer: ReturnType<typeof setTimeout> | null = null;
    let controller: AbortController | null = null;
    let sequence = 0;
    let pendingBody: DemoRecalculationBody | null = null;

    function cancelTimer(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    async function run(body: DemoRecalculationBody): Promise<void> {
        controller?.abort();
        controller = new AbortController();
        sequence += 1;
        const mine = sequence;
        callbacks.onPending();

        try {
            const result = await send(body, controller.signal);

            if (mine === sequence) {
                callbacks.onResult(result);
            }
        } catch (error) {
            // Um pedido cancelado, ou ultrapassado por outro, não é um erro a mostrar.
            if (mine !== sequence || (error instanceof DOMException && error.name === 'AbortError')) {
                return;
            }

            callbacks.onError(error instanceof Error ? error : new Error(String(error)));
        }
    }

    return {
        /** Uma alteração concluída: recalcula depois de uma pausa curta. */
        schedule(body: DemoRecalculationBody): void {
            pendingBody = body;
            cancelTimer();
            timer = setTimeout(() => {
                timer = null;
                const next = pendingBody;
                pendingBody = null;

                if (next !== null) {
                    void run(next);
                }
            }, delayMs);
        },
        /** «Aplicar»: recalcula já. */
        now(body: DemoRecalculationBody): Promise<void> {
            cancelTimer();
            pendingBody = null;

            return run(body);
        },
        /** «Repor o exemplo»: nada pendente, nada em curso, e nenhuma resposta antiga aceite. */
        reset(): void {
            cancelTimer();
            pendingBody = null;
            controller?.abort();
            controller = null;
            sequence += 1;
        },
    };
}

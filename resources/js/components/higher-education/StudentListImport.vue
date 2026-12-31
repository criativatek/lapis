<script setup lang="ts">
/**
 * Importar estudantes por colar uma lista (Ensino Superior).
 *
 * O percurso: colar → reconhecer as colunas → pré-visualizar → ver conflitos e
 * duplicados → confirmar. TUDO O QUE É DECISÃO VEM DO SERVIDOR: o ecrã não
 * classifica nada, só mostra a pré-visualização e envia as escolhas do docente.
 * A confirmação é reclassificada pelo servidor; se o estado mudou entretanto,
 * recusa (409) e devolve a pré-visualização atual, que passa a ser a mostrada.
 * Em QUALQUER pré-visualização nova, as decisões sobre linhas que mudaram são retiradas: o docente
 * volta a decidi-las.
 *
 * O TEXTO COLADO vive só neste componente e é reenviado em cada pedido: o
 * servidor não o guarda em lado nenhum.
 */
import { computed, nextTick, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { Textarea } from '@/components/ui/textarea';

type ColumnRole = 'name' | 'number' | 'ignore';
type Decision = '' | 'associate' | 'other' | 'same';

type PreviewRow = {
    line_number: number;
    name: string;
    number: string | null;
    category: string;
    reason: string;
    action:
        'create_student' | 'associate_existing' | 'none' | 'pending_decision';
    needs_decision: boolean;
    related_lines: number[];
    match: {
        source: 'enrolled' | 'record';
        reference: string | null;
        name: string;
        number: string | null;
    } | null;
    warnings: string[];
    annulled_enrollment?: string | null;
    /** Ficha pendente com UMA só ficha do mesmo número e nome: entra na confirmação coletiva. */
    unambiguous_association: boolean;
    /** Outra linha aponta para a mesma ficha e é essa que a pode usar. */
    same_record_as_line?: number | null;
    /** A outra linha cria ficha nova: a ficha existente continua livre para esta. */
    may_use_record?: boolean;
    /** Há uma ficha com este número que não se pode usar: a ficha nova pede escolha explícita. */
    requires_new_record_choice?: boolean;
};

type Preview = {
    columns: {
        delimiter: string;
        has_header: boolean;
        header_cells: string[] | null;
        count: number;
        roles: ColumnRole[];
        requires_confirmation: boolean;
        sample_rows: string[][];
    };
    rows: PreviewRow[];
    counts_by_category: Record<string, number>;
    to_enroll_count: number;
    pending_decision_count: number;
    can_confirm: boolean;
    /** A lista não cabe no limite experimental: não se confirma. */
    limit_message?: string;
    fingerprint: string;
};

export type StudentListImportResult = {
    enrolled: number;
    created: number;
    associated: number;
    already_applied: boolean;
};

const props = defineProps<{
    /** O ulid da unidade curricular (turma do Ensino Superior) onde se inscreve. */
    classUlid: string;
}>();

const emit = defineEmits<{
    /** A linha traz de volta uma inscrição anulada: a página repõe-a. */
    (event: 'restore', enrollment: string): void;
    /** A inscrição foi confirmada (também quando é repetida e nada se duplica). */
    (event: 'imported', result: StudentListImportResult): void;
    /** O docente desistiu. */
    (event: 'cancel'): void;
}>();

const MAX_ROWS = 500;

const categoryLabels: Record<string, string> = {
    new: 'Nova inscrição',
    homonym_new: 'Nova (homónimo)',
    association_pending: 'Ficha existente',
    conflict: 'Conflito',
    possible_duplicate: 'Possível duplicado',
    already_enrolled: 'Já inscrito',
    repetition: 'Repetida na lista',
    invalid: 'Linha inválida',
};

const categoryClasses: Record<string, string> = {
    new: 'bg-emerald-100 text-emerald-900',
    homonym_new: 'bg-emerald-100 text-emerald-900',
    association_pending: 'bg-amber-100 text-amber-900',
    possible_duplicate: 'bg-amber-100 text-amber-900',
    conflict: 'bg-red-100 text-red-900',
    invalid: 'bg-red-100 text-red-900',
    already_enrolled: 'bg-slate-100 text-slate-800',
    repetition: 'bg-slate-100 text-slate-800',
};

const roleLabels: Record<ColumnRole, string> = {
    name: 'Nome',
    number: 'Número',
    ignore: 'Ignorar',
};

const text = ref('');
const preview = ref<Preview | null>(null);
const loading = ref(false);
const confirming = ref(false);
const failure = ref<string | null>(null);
const notice = ref<string | null>(null);
/**
 * Linhas que mudaram desde que o docente as decidiu e cuja escolha foi retirada. Acumulam-se: uma
 * linha só sai daqui quando é decidida de novo (ou quando o texto muda ou se inscreve).
 */
const droppedLines = ref<number[]>([]);
/** Das acima, as que caíram por uma escolha do docente noutra linha, e não por a informação ter mudado. */
const droppedByChoice = ref<number[]>([]);
/** O que está no ecrã foi calculado com escolhas entretanto retiradas: não serve para confirmar. */
const outdated = ref(false);
const success = ref<StudentListImportResult | null>(null);

/** Só vai no pedido depois de o docente mexer nas colunas. */
const confirmedRoles = ref<ColumnRole[] | null>(null);
const roles = ref<ColumnRole[]>([]);
const firstRowIsHeader = ref<boolean | null>(null);
const decisions = ref<Record<number, Decision>>({});
const operation = ref(newOperationId());
const statusRegion = ref<HTMLElement | null>(null);
const failureRegion = ref<HTMLElement | null>(null);

const idPrefix = `student-list-${Math.random().toString(36).slice(2, 8)}`;

/**
 * As linhas tal como se mostram. Se a pré-visualização foi calculada com escolhas entretanto
 * retiradas e não se conseguiu ler outra, essas linhas voltam a aguardar decisão (é o que o
 * servidor faz a uma linha com opções e sem escolha).
 */
const shownRows = computed(() =>
    (preview.value?.rows ?? []).map((row): PreviewRow =>
        outdated.value &&
        droppedLines.value.includes(row.line_number) &&
        decisionOptions(row).length > 0 &&
        (decisions.value[row.line_number] ?? '') === ''
            ? { ...row, action: 'pending_decision', needs_decision: true }
            : row,
    ),
);
/** Quanto a contagem do servidor muda por causa das linhas acima. */
const staleCounts = computed(() => {
    const before = preview.value?.rows ?? [];
    let enrolled = 0;
    let pending = 0;

    shownRows.value.forEach((row, index) => {
        const original = before[index];

        if (row === original) {
            return;
        }

        if (
            original.action === 'create_student' ||
            original.action === 'associate_existing'
        ) {
            enrolled++;
        }

        if (original.action !== 'pending_decision') {
            pending++;
        }
    });

    return { enrolled, pending };
});
const toEnroll = computed(
    () => (preview.value?.to_enroll_count ?? 0) - staleCounts.value.enrolled,
);
const pendingCount = computed(
    () =>
        (preview.value?.pending_decision_count ?? 0) +
        staleCounts.value.pending,
);
/** Das linhas com a escolha retirada, as que ainda têm algo para decidir. */
const linesToRedecide = computed(() =>
    droppedRows()
        .filter(
            (row) =>
                decisionOptions(row).length > 0 &&
                (decisions.value[row.line_number] ?? '') === '',
        )
        .map((row) => row.line_number),
);
/** Uma frase por causa: a informação mudou, ou o docente mudou outra linha. */
const redecideSentences = computed(() =>
    [false, true].flatMap((byChoice) => {
        const lines = linesToRedecide.value.filter(
            (line) => droppedByChoice.value.includes(line) === byChoice,
        );

        if (lines.length === 0) {
            return [];
        }

        const what =
            lines.length === 1
                ? 'A sua escolha foi retirada'
                : 'As suas escolhas foram retiradas';
        const why = byChoice
            ? 'mudou o que decidiu noutra linha'
            : 'a informação mudou';

        return [`${what} porque ${why}: decida de novo ${lineList(lines)}.`];
    }),
);
/** Numa linha que partilha a ficha com outras, «criar ficha nova» não é a única saída. */
const mayLeaveUndecided = computed(() =>
    droppedRows().some(
        (row) =>
            typeof row.same_record_as_line === 'number' &&
            linesToRedecide.value.includes(row.line_number),
    ),
);
/** As que deixaram de pedir decisão: é preciso dizer porque é que a escolha desapareceu. */
const linesNoLongerDecidable = computed(() =>
    droppedRows()
        .filter((row) => decisionOptions(row).length === 0)
        .map((row) => row.line_number),
);

function droppedRows(): PreviewRow[] {
    return (preview.value?.rows ?? []).filter((row) =>
        droppedLines.value.includes(row.line_number),
    );
}

const noLongerDecidableText = computed(() => {
    const lines = linesNoLongerDecidable.value;

    return lines.length === 1
        ? `A sua escolha na linha ${lines[0]} foi retirada porque a informação mudou: essa linha já não pede decisão (veja a situação na tabela).`
        : `As suas escolhas n${lineList(lines)} foram retiradas porque a informação mudou: essas linhas já não pedem decisão (veja a situação na tabela).`;
});

/** «a linha 4», «as linhas 2 e 3», «as linhas 2, 3 e 5». */
function lineList(lines: number[]): string {
    return lines.length === 1
        ? `a linha ${lines[0]}`
        : `as linhas ${lines.slice(0, -1).join(', ')} e ${lines[lines.length - 1]}`;
}

const canConfirm = computed(
    () =>
        preview.value !== null &&
        preview.value.can_confirm &&
        !loading.value &&
        !confirming.value &&
        !outdated.value &&
        toEnroll.value > 0,
);
/**
 * As linhas que a confirmação coletiva marca: só as inequívocas (uma única ficha com o mesmo
 * número e nome, decidido pelo servidor) e ainda sem decisão. As outras ficam linha a linha.
 */
const unambiguousUndecidedLines = computed(() =>
    (preview.value?.rows ?? [])
        .filter(
            (row) =>
                row.category === 'association_pending' &&
                row.unambiguous_association === true &&
                (decisions.value[row.line_number] ?? '') === '',
        )
        .map((row) => row.line_number),
);
const associateAllLabel = computed(() =>
    unambiguousUndecidedLines.value.length === 1
        ? 'Confirmar a associação com o mesmo número e nome'
        : `Confirmar as ${unambiguousUndecidedLines.value.length} associações com o mesmo número e nome`,
);
const needsColumnConfirmation = computed(
    () => preview.value?.columns.requires_confirmation === true,
);

const summary = computed(() => {
    if (preview.value === null) {
        return '';
    }

    const parts = [
        `${preview.value.rows.length} linhas lidas`,
        `${toEnroll.value} a inscrever`,
    ];

    if (pendingCount.value > 0) {
        parts.push(
            `${pendingCount.value} a aguardar a sua decisão (ficam de fora enquanto não decidir)`,
        );
    }

    const blocked =
        (preview.value.counts_by_category.conflict ?? 0) +
        (preview.value.counts_by_category.invalid ?? 0);

    if (blocked > 0) {
        parts.push(`${blocked} com conflito ou inválidas (não são inscritas)`);
    }

    return `${parts.join('; ')}.`;
});

/** Identificador da operação (ULID): o servidor usa-o para não duplicar um pedido repetido. */
function newOperationId(): string {
    const alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    let time = Date.now();
    let timePart = '';

    for (let index = 0; index < 10; index++) {
        timePart = alphabet[time % 32] + timePart;
        time = Math.floor(time / 32);
    }

    const random = new Uint8Array(16);
    crypto.getRandomValues(random);

    return (
        timePart + Array.from(random, (value) => alphabet[value % 32]).join('')
    );
}

function headers(): Record<string, string> {
    return {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': decodeURIComponent(
            document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
        ),
    };
}

function payload(): Record<string, unknown> {
    const chosen: Record<string, Record<string, boolean>> = {};

    for (const [line, decision] of Object.entries(decisions.value)) {
        if (decision === 'associate') {
            chosen[line] = { confirm_association: true };
        } else if (decision === 'other') {
            chosen[line] = { is_other_person: true };
        } else if (decision === 'same') {
            chosen[line] = { is_same_enrolled: true };
        }
    }

    return {
        text: text.value,
        column_roles: confirmedRoles.value,
        first_row_is_header: firstRowIsHeader.value,
        decisions: chosen,
    };
}

function baseUrl(): string {
    return `/superior/unidades/${props.classUlid}/estudantes/lista`;
}

function firstError(
    body: { message?: string; errors?: Record<string, string[]> } | null,
): string {
    const errors = body?.errors ? Object.values(body.errors).flat() : [];

    return (
        errors[0] ??
        body?.message ??
        'Não foi possível ler a lista. Tente outra vez.'
    );
}

/** Demasiados pedidos seguidos (429): a mensagem do servidor viria em inglês. */
const TOO_MANY_REQUESTS_MESSAGE =
    'Demasiados pedidos seguidos. Aguarde um momento e tente outra vez';

function failureMessage(
    status: number,
    body: {
        message?: string;
        reason?: string;
        errors?: Record<string, string[]>;
    } | null,
): string {
    // Uma falha do servidor traz texto técnico ou em inglês («Server Error»): não se mostra.
    if (status >= 500) {
        return 'Não foi possível concluir o pedido. A sua lista continua aqui: tente outra vez.';
    }

    if (status === 401) {
        return 'A sessão terminou. Copie a lista, inicie sessão de novo e tente outra vez.';
    }

    // O bloqueio das condições do superior diz o que falta fazer.
    if (
        status === 403 &&
        (body?.reason === 'higher_education_conditions' ||
            body?.reason === 'legal_acceptance')
    ) {
        return `${body.message} A sua lista continua aqui.`;
    }

    if (status === 403) {
        return 'Não tem permissão para juntar estudantes a esta unidade curricular.';
    }

    if (status === 419) {
        return 'A sessão expirou. Copie a lista, recarregue a página e tente outra vez.';
    }

    if (status !== 429) {
        return firstError(body);
    }

    // Com escolhas retiradas, não se pode prometer que as decisões se mantêm.
    return droppedLines.value.length > 0
        ? `${TOO_MANY_REQUESTS_MESSAGE}.`
        : `${TOO_MANY_REQUESTS_MESSAGE}: a pré-visualização e as suas decisões mantêm-se.`;
}

async function announceFailure(message: string): Promise<void> {
    failure.value = message;
    await nextTick();
    failureRegion.value?.focus();
}

/** O que a informação diz de uma linha, independentemente das decisões. */
function rowState(row: PreviewRow | undefined): string {
    return JSON.stringify([
        row?.category,
        row?.match?.reference,
        row?.unambiguous_association,
    ]);
}

/**
 * Uma escolha feita sobre uma linha que entretanto mudou (categoria, ficha ou inequivocidade)
 * deixa de valer. Nada disto depende das decisões, por isso a comparação é segura sempre. Sem isto, uma confirmação coletiva continuaria a associar um
 * número que passou a ser de duas fichas. Devolve as linhas cuja escolha foi retirada.
 */
function dropDecisionsOnChangedRows(before: Preview, after: Preview): number[] {
    const changed = before.rows
        .filter((row) => {
            const chosen = decisions.value[row.line_number] ?? '';

            if (chosen === '') {
                return false;
            }

            const next = after.rows.find(
                (candidate) => candidate.line_number === row.line_number,
            );

            // Também quando a escolha deixa de ser oferecida (outra linha ficou com a ficha, ou largou-a).
            return (
                rowState(row) !== rowState(next) ||
                // «É o mesmo estudante da linha N» não passa em silêncio para outra linha.
                (chosen === 'same' &&
                    (row.same_record_as_line ?? null) !==
                        (next?.same_record_as_line ?? null)) ||
                (next !== undefined &&
                    decisionOptions(next).length > 0 &&
                    !decisionOptions(next).some(
                        (option) => option.value === chosen,
                    ))
            );
        })
        .map((row) => row.line_number);

    if (changed.length > 0) {
        const next = { ...decisions.value };

        for (const line of changed) {
            delete next[line];
        }

        decisions.value = next;
    }

    return changed;
}

/** Mostra a pré-visualização, regista e devolve as linhas cuja escolha teve de ser retirada. */
function applyPreview(next: Preview, afterChoice = false): number[] {
    const before = preview.value;
    const dropped =
        before === null ? [] : dropDecisionsOnChangedRows(before, next);
    // Só se culpa a escolha do docente se nada do que a informação diz mudou.
    const byChoice =
        afterChoice &&
        before !== null &&
        before.rows.every(
            (row) =>
                rowState(row) ===
                rowState(
                    next.rows.find(
                        (other) => other.line_number === row.line_number,
                    ),
                ),
        );
    droppedByChoice.value = [
        ...droppedByChoice.value.filter((line) => !dropped.includes(line)),
        ...(byChoice ? dropped : []),
    ];
    preview.value = next;
    roles.value = [...next.columns.roles];
    operation.value = newOperationId();
    outdated.value = dropped.length > 0;
    droppedLines.value = [...new Set([...droppedLines.value, ...dropped])];

    return dropped;
}

/**
 * Pede a pré-visualização ao servidor. Devolve falso se falhar: aí a pré-visualização que já
 * estava (a do mesmo texto — um texto novo anula-a em `onTextChanged`) e as decisões ficam,
 * e quem chamou desfaz a alteração que a pediu.
 */
async function loadPreview(afterChoice = false): Promise<boolean> {
    failure.value = null;
    notice.value = null;
    success.value = null;

    if (text.value.trim() === '') {
        preview.value = null;
        await announceFailure('Cole primeiro a lista de estudantes.');

        return false;
    }

    loading.value = true;

    let applied = false;

    try {
        // Se houver escolhas retiradas, pede de novo: as contagens e a impressão são outras.
        for (;;) {
            const response = await fetch(`${baseUrl()}/pre-visualizar`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers(),
                body: JSON.stringify(payload()),
            });
            const body = await response.json().catch(() => null);

            if (!response.ok) {
                await announceFailure(failureMessage(response.status, body));

                // Já há uma pré-visualização nova no ecrã: quem pediu não desfaz nada.
                return applied;
            }

            const lines = applyPreview(body as Preview, afterChoice);
            applied = true;

            if (lines.length === 0) {
                return true;
            }
        }
    } catch {
        await announceFailure(
            'Não foi possível ler a lista. Verifique a ligação e tente outra vez.',
        );

        return applied;
    } finally {
        loading.value = false;
    }
}

/** Aplica uma alteração e pede a pré-visualização; se o pedido falhar, a alteração é desfeita. */
async function changeAndPreview(
    change: () => void,
    isChoice = false,
): Promise<boolean> {
    const before = {
        roles: [...roles.value],
        confirmedRoles:
            confirmedRoles.value === null ? null : [...confirmedRoles.value],
        firstRowIsHeader: firstRowIsHeader.value,
        decisions: { ...decisions.value },
    };

    change();

    if (!(await loadPreview(isChoice))) {
        roles.value = before.roles;
        confirmedRoles.value = before.confirmedRoles;
        firstRowIsHeader.value = before.firstRowIsHeader;
        decisions.value = before.decisions;

        return false;
    }

    // Uma linha decidida de novo deixa de estar em falta (e «Limpar decisão» não a traz de volta).
    droppedLines.value = droppedLines.value.filter(
        (line) => (decisions.value[line] ?? '') === '',
    );

    return true;
}

/**
 * A página repôs uma inscrição: volta a pré-visualizar o mesmo texto, com as mesmas colunas e
 * decisões, para os restantes estudantes continuarem por inscrever.
 */
/** Devolve falso quando não há pré-visualização a refazer: o foco fica então a cargo da página. */
async function refresh(): Promise<boolean> {
    if (preview.value === null) {
        return false;
    }

    await loadPreview();
    statusRegion.value?.focus();

    return true;
}

defineExpose({ refresh });

function onTextChanged(): void {
    // Texto novo = lista nova: as colunas e as decisões antigas já não valem.
    confirmedRoles.value = null;
    firstRowIsHeader.value = null;
    decisions.value = {};
    droppedLines.value = [];
    droppedByChoice.value = [];
    preview.value = null;
    success.value = null;
}

async function onPaste(): Promise<void> {
    // Só de leitura durante um pedido: o evento de colar dispara na mesma, mas não muda nada.
    if (loading.value || confirming.value) {
        return;
    }

    // O texto colado só chega ao modelo depois do evento.
    await nextTick();
    await new Promise((resolve) => setTimeout(resolve, 0));

    if (text.value.trim() !== '') {
        onTextChanged();
        await loadPreview();
    }
}

async function changeRole(index: number, role: string): Promise<void> {
    await changeAndPreview(() => {
        const next = [...roles.value];
        next[index] = role as ColumnRole;
        roles.value = next;
        confirmedRoles.value = next;
    });
}

async function confirmColumns(): Promise<void> {
    await changeAndPreview(() => {
        confirmedRoles.value = [...roles.value];
    });
}

async function changeHeader(event: Event): Promise<void> {
    const box = event.target as HTMLInputElement;
    const checked = box.checked;
    const applied = await changeAndPreview(() => {
        firstRowIsHeader.value = checked;
        // Mudar o cabeçalho muda as colunas: as propostas voltam a ser as do servidor.
        confirmedRoles.value = null;
    });

    // A caixa nativa já mudou: desfeita a alteração, o ecrã tem de voltar ao valor anterior.
    if (!applied) {
        box.checked = !checked;
    }
}

async function decide(
    line: number,
    decision: Decision,
    event?: Event,
): Promise<void> {
    const applied = await changeAndPreview(() => {
        decisions.value = { ...decisions.value, [line]: decision };
    }, true);

    // O rádio nativo já ficou marcado: desfeita a decisão, o ecrã tem de o mostrar.
    if (!applied && event?.target instanceof HTMLInputElement) {
        event.target.checked = false;
    }
}

/** Confirma de uma vez as associações inequívocas, num só pedido; se falhar, desfaz todas. */
async function associateAllUnambiguous(): Promise<void> {
    const lines = [...unambiguousUndecidedLines.value];

    if (lines.length === 0 || loading.value) {
        return;
    }

    await changeAndPreview(() => {
        const next = { ...decisions.value };

        for (const line of lines) {
            next[line] = 'associate';
        }

        decisions.value = next;
    }, true);
}

async function confirm(): Promise<void> {
    if (!canConfirm.value || preview.value === null) {
        return;
    }

    failure.value = null;
    confirming.value = true;

    try {
        const response = await fetch(baseUrl(), {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers(),
            body: JSON.stringify({
                ...payload(),
                operation: operation.value,
                fingerprint: preview.value.fingerprint,
            }),
        });
        const body = await response.json().catch(() => null);

        if (response.status === 409 && body?.preview) {
            const dropped = applyPreview(body.preview as Preview);

            if (dropped.length > 0) {
                await loadPreview();
            }

            notice.value =
                body.message ??
                'A informação de alguns estudantes foi alterada desde a pré-visualização. Reveja a lista atualizada antes de confirmar a importação.';
            await nextTick();
            statusRegion.value?.focus();

            return;
        }

        if (!response.ok) {
            await announceFailure(failureMessage(response.status, body));

            return;
        }

        const result = body as StudentListImportResult;
        success.value = result;
        notice.value = null;
        droppedLines.value = [];
        droppedByChoice.value = [];
        preview.value = null;
        text.value = '';
        decisions.value = {};
        confirmedRoles.value = null;
        firstRowIsHeader.value = null;
        emit('imported', result);
    } catch {
        // O mesmo identificador de operação é reenviado: se o pedido chegou, não duplica.
        await announceFailure(
            'Não foi possível confirmar. Verifique a ligação e tente outra vez; nada fica duplicado.',
        );
    } finally {
        confirming.value = false;
    }
}

function decisionOptions(
    row: PreviewRow,
): { value: Decision; label: string }[] {
    if (row.category === 'association_pending') {
        return [
            {
                value: 'associate',
                label: 'É a mesma pessoa: usar a ficha existente',
            },
        ];
    }

    if (row.requires_new_record_choice === true) {
        return [{ value: 'other', label: 'Criar ficha nova e inscrever' }];
    }

    if (row.category !== 'possible_duplicate') {
        return [];
    }

    // Outra linha representa o estudante; a ficha só se oferece aqui se essa criar uma nova.
    if (typeof row.same_record_as_line === 'number') {
        const options: { value: Decision; label: string }[] = [
            {
                value: 'same',
                label: `É o mesmo estudante da linha ${row.same_record_as_line}: não inscrever outra vez`,
            },
        ];

        if (row.may_use_record === true) {
            // Nunca «a mesma pessoa» aqui: podia ler-se como «a mesma da outra linha».
            options.push({
                value: 'associate',
                label: `É o estudante da ficha existente «${row.match?.name ?? row.name}»`,
            });
        }

        options.push({
            value: 'other',
            label: 'É outra pessoa: criar ficha nova',
        });

        return options;
    }

    if (row.match?.source === 'record') {
        return [
            {
                value: 'associate',
                label: 'É a mesma pessoa: usar a ficha existente',
            },
            { value: 'other', label: 'É outra pessoa: criar ficha nova' },
        ];
    }

    // Sem ficha nem inscrição: a repetição é de outra linha da lista. «Já inscrito» diria
    // que o estudante já está na unidade, quando ainda não está; a decisão é a mesma (não inscrever).
    const sameLabel =
        row.match === null && row.related_lines.length > 0
            ? sameAsLinesLabel(row.related_lines)
            : 'É o mesmo estudante já inscrito';

    return [
        { value: 'same', label: sameLabel },
        { value: 'other', label: 'É outra pessoa: inscrever' },
    ];
}

/** «da linha 2», «das linhas 2 e 3», «das linhas 2, 3 e 5». */
function linesPhrase(lines: number[]): string {
    if (lines.length === 1) {
        return `da linha ${lines[0]}`;
    }

    return `das linhas ${lines.slice(0, -1).join(', ')} e ${lines[lines.length - 1]}`;
}

/**
 * «Não inscrever outra vez» supõe que a outra linha inscreve o estudante. Se nenhuma das linhas
 * relacionadas pode ser inscrita (conflito de número, linha inválida), diz-se que esta também fica
 * de fora — a decisão enviada é a mesma, só o texto muda.
 */
function sameAsLinesLabel(lines: number[]): string {
    const related = (preview.value?.rows ?? []).filter((candidate) =>
        lines.includes(candidate.line_number),
    );
    const noneEnrolled =
        related.length > 0 &&
        related.every(
            (candidate) =>
                candidate.category === 'conflict' ||
                candidate.category === 'invalid',
        );

    if (noneEnrolled) {
        return lines.length === 1
            ? `É o mesmo estudante da linha ${lines[0]}, que tem um problema e não é inscrita: esta linha também fica de fora`
            : `É o mesmo estudante ${linesPhrase(lines)}, que têm um problema e não são inscritas: esta linha também fica de fora`;
    }

    return `É o mesmo estudante ${linesPhrase(lines)}: não inscrever outra vez`;
}

/** O motivo é só o selo com ponto final (ex.: «Nova inscrição.»): não acrescenta nada. */
function reasonRepeatsLabel(row: PreviewRow): boolean {
    const label = categoryLabels[row.category];

    return (
        label !== undefined && row.reason.trim().replace(/\.$/, '') === label
    );
}

function actionLabel(row: PreviewRow): string {
    switch (row.action) {
        case 'create_student':
            return 'Criar ficha e inscrever';
        case 'associate_existing':
            return 'Inscrever a ficha existente';
        case 'pending_decision':
            return 'Aguarda a sua decisão';
        default:
            return 'Não inscrever';
    }
}

function columnExample(index: number): string {
    const sample = preview.value?.columns.sample_rows[0]?.[index] ?? '';
    const header = preview.value?.columns.has_header
        ? preview.value.columns.header_cells?.[index]
        : null;

    return header ? `«${header}»` : sample !== '' ? `ex.: «${sample}»` : '';
}
</script>

<template>
    <section
        class="space-y-4"
        aria-labelledby="student-list-title"
        data-test="student-list-import"
    >
        <div>
            <!-- O título visível é o da secção que acolhe o painel («Colar uma lista de estudantes»);
                 este fica para os leitores de ecrã, que anunciam a secção pelo seu nome. -->
            <h3 id="student-list-title" class="sr-only">
                Inscrever estudantes por lista
            </h3>
            <p :id="`${idPrefix}-help`" class="text-sm text-muted-foreground">
                Copie a lista do Excel (ou de outra tabela), com o nome e, se
                tiver, o número de cada estudante, e cole-a abaixo. Até
                {{ MAX_ROWS }} linhas. Nada é inscrito antes de confirmar.
            </p>
        </div>

        <div class="space-y-2">
            <Label :for="`${idPrefix}-text`">Lista colada</Label>
            <Textarea
                :id="`${idPrefix}-text`"
                v-model="text"
                rows="6"
                class="font-mono"
                :aria-describedby="`${idPrefix}-help`"
                :aria-invalid="
                    failure !== null && preview === null ? 'true' : undefined
                "
                :disabled="confirming"
                :readonly="loading"
                data-test="student-list-text"
                @input="onTextChanged"
                @paste="onPaste"
            />
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    :disabled="loading || confirming || text.trim() === ''"
                    data-test="student-list-preview"
                    @click="loadPreview()"
                >
                    {{ loading ? 'A ler…' : 'Pré-visualizar' }}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    :disabled="confirming"
                    @click="emit('cancel')"
                    >Cancelar</Button
                >
            </div>
        </div>

        <p
            v-if="failure"
            ref="failureRegion"
            role="alert"
            tabindex="-1"
            class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-900"
            data-test="student-list-failure"
        >
            {{ failure }}
        </p>

        <p
            v-if="success"
            role="status"
            class="rounded-md border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900"
            data-test="student-list-success"
        >
            <template v-if="success.already_applied"
                >Esta operação já tinha sido feita:
                {{ success.enrolled }} inscritos, nada foi duplicado.</template
            >
            <template v-else-if="success.enrolled === 0"
                >Nenhum estudante novo para inscrever.</template
            >
            <template v-else>
                {{ success.enrolled }}
                {{
                    success.enrolled === 1
                        ? 'estudante inscrito'
                        : 'estudantes inscritos'
                }}
                ({{ success.created }}
                {{ success.created === 1 ? 'ficha nova' : 'fichas novas' }},
                {{ success.associated }}
                {{
                    success.associated === 1
                        ? 'ficha existente'
                        : 'fichas existentes'
                }}).
            </template>
        </p>

        <template v-if="preview">
            <p
                v-if="preview.limit_message"
                role="alert"
                class="rounded-md border border-destructive/50 p-3 text-sm text-destructive"
                data-test="student-list-limit"
            >
                {{ preview.limit_message }}
            </p>
            <div
                ref="statusRegion"
                tabindex="-1"
                role="status"
                aria-live="polite"
                class="space-y-2"
                data-test="student-list-summary"
            >
                <p
                    v-if="
                        notice ||
                        outdated ||
                        linesToRedecide.length > 0 ||
                        linesNoLongerDecidable.length > 0
                    "
                    class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
                    data-test="student-list-notice"
                >
                    {{ notice }}
                    <span
                        v-if="linesToRedecide.length > 0"
                        class="mt-1 block"
                        data-test="student-list-redecide"
                    >
                        {{ redecideSentences.join(' ') }}
                        <template v-if="mayLeaveUndecided">
                            Também é válido não decidir agora: uma linha por
                            decidir não é inscrita nem cria ficha.
                        </template>
                    </span>
                    <span
                        v-if="linesNoLongerDecidable.length > 0"
                        class="mt-1 block"
                        data-test="student-list-dropped"
                    >
                        {{ noLongerDecidableText }}
                    </span>
                    <span
                        v-if="outdated && !loading && !confirming"
                        class="mt-1 block font-medium"
                        data-test="student-list-outdated"
                    >
                        A lista no ecrã está desatualizada: volte a premir
                        «Pré-visualizar» antes de inscrever.
                    </span>
                </p>
                <p class="text-sm font-medium">{{ summary }}</p>
            </div>

            <fieldset
                class="space-y-3 rounded-md border p-3"
                data-test="student-list-columns"
            >
                <legend class="px-1 text-sm font-medium">Colunas</legend>
                <p
                    v-if="needsColumnConfirmation"
                    class="text-sm text-amber-900"
                    data-test="student-list-columns-required"
                >
                    Não foi possível reconhecer as colunas com segurança.
                    Indique qual é o nome e qual é o número (se existir) e
                    confirme.
                </p>
                <div class="flex items-center gap-2">
                    <input
                        :id="`${idPrefix}-header`"
                        type="checkbox"
                        class="size-4"
                        :checked="preview.columns.has_header"
                        :disabled="loading || confirming"
                        data-test="student-list-header"
                        @change="changeHeader"
                    />
                    <Label :for="`${idPrefix}-header`"
                        >A primeira linha é o cabeçalho</Label
                    >
                </div>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <div
                        v-for="(role, index) in roles"
                        :key="index"
                        class="space-y-1"
                    >
                        <Label :for="`${idPrefix}-col-${index}`">
                            Coluna {{ index + 1 }}
                            <span class="font-normal text-muted-foreground">{{
                                columnExample(index)
                            }}</span>
                        </Label>
                        <NativeSelect
                            :id="`${idPrefix}-col-${index}`"
                            :model-value="role"
                            :disabled="loading || confirming"
                            :data-test="`student-list-col-${index}`"
                            @update:model-value="
                                (value) => changeRole(index, String(value))
                            "
                        >
                            <option
                                v-for="(label, value) in roleLabels"
                                :key="value"
                                :value="value"
                            >
                                {{ label }}
                            </option>
                        </NativeSelect>
                    </div>
                </div>
                <Button
                    v-if="needsColumnConfirmation"
                    type="button"
                    variant="secondary"
                    :disabled="loading || confirming"
                    data-test="student-list-confirm-columns"
                    @click="confirmColumns"
                >
                    Confirmar colunas
                </Button>
            </fieldset>

            <div
                v-if="
                    !needsColumnConfirmation &&
                    unambiguousUndecidedLines.length > 0
                "
                class="space-y-1 rounded-md border border-amber-300 bg-amber-50 p-3"
                data-test="student-list-associate-all-panel"
            >
                <Button
                    type="button"
                    variant="secondary"
                    :disabled="loading || confirming"
                    :aria-describedby="`${idPrefix}-associate-all-help`"
                    data-test="student-list-associate-all"
                    @click="associateAllUnambiguous"
                >
                    {{ associateAllLabel }}
                </Button>
                <p
                    :id="`${idPrefix}-associate-all-help`"
                    class="text-sm text-amber-900"
                >
                    Só as linhas com uma única ficha com o mesmo número e o
                    mesmo nome. As outras continuam a pedir decisão linha a
                    linha.
                </p>
            </div>

            <div v-if="!needsColumnConfirmation" class="overflow-x-auto">
                <table class="w-full text-sm" data-test="student-list-rows">
                    <caption class="sr-only">
                        Pré-visualização da lista: cada linha com a sua situação
                        e o motivo.
                    </caption>
                    <thead>
                        <tr class="border-b text-left">
                            <th scope="col" class="px-2 py-1">Linha</th>
                            <th scope="col" class="px-2 py-1">Nome</th>
                            <th scope="col" class="px-2 py-1">Número</th>
                            <th scope="col" class="px-2 py-1">Situação</th>
                            <th scope="col" class="px-2 py-1">Decisão</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in shownRows"
                            :key="row.line_number"
                            class="border-b align-top"
                            :data-line="row.line_number"
                        >
                            <td class="px-2 py-1 tabular-nums">
                                {{ row.line_number }}
                            </td>
                            <td class="px-2 py-1">{{ row.name || '—' }}</td>
                            <td class="px-2 py-1">{{ row.number ?? '—' }}</td>
                            <td class="px-2 py-1">
                                <span
                                    class="inline-block rounded px-1.5 py-0.5 text-xs font-medium"
                                    :class="categoryClasses[row.category]"
                                >
                                    {{
                                        categoryLabels[row.category] ??
                                        row.category
                                    }}
                                </span>
                                <!-- O motivo só se mostra quando diz mais do que o selo («Nova inscrição.» repetia-o). -->
                                <p
                                    v-if="!reasonRepeatsLabel(row)"
                                    class="mt-1 text-muted-foreground"
                                >
                                    {{ row.reason }}
                                </p>
                                <Button
                                    v-if="row.annulled_enrollment"
                                    type="button"
                                    variant="outline"
                                    class="mt-1 min-h-11"
                                    :data-test="`student-list-restore-${row.line_number}`"
                                    @click="
                                        emit('restore', row.annulled_enrollment)
                                    "
                                    >Repor essa inscrição</Button
                                >
                                <p
                                    v-for="warning in row.warnings"
                                    :key="warning"
                                    class="mt-1 text-amber-900"
                                >
                                    {{ warning }}
                                </p>
                            </td>
                            <td class="px-2 py-1">
                                <fieldset
                                    v-if="decisionOptions(row).length > 0"
                                    class="space-y-1"
                                >
                                    <legend class="sr-only">
                                        Decisão para a linha
                                        {{ row.line_number }} ({{ row.name }})
                                    </legend>
                                    <label
                                        v-for="option in decisionOptions(row)"
                                        :key="option.value"
                                        class="flex items-start gap-2"
                                    >
                                        <input
                                            type="radio"
                                            class="mt-1"
                                            :name="`${idPrefix}-decision-${row.line_number}`"
                                            :checked="
                                                (decisions[row.line_number] ??
                                                    '') === option.value
                                            "
                                            :disabled="loading || confirming"
                                            @change="
                                                decide(
                                                    row.line_number,
                                                    option.value,
                                                    $event,
                                                )
                                            "
                                        />
                                        <span>{{ option.label }}</span>
                                    </label>
                                    <button
                                        v-if="
                                            (decisions[row.line_number] ??
                                                '') !== ''
                                        "
                                        type="button"
                                        class="text-xs underline"
                                        :disabled="loading || confirming"
                                        @click="decide(row.line_number, '')"
                                    >
                                        Limpar decisão
                                    </button>
                                </fieldset>
                                <span v-else>{{ actionLabel(row) }}</span>
                                <p
                                    v-if="decisionOptions(row).length > 0"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    {{ actionLabel(row) }}
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    :disabled="!canConfirm"
                    data-test="student-list-confirm"
                    @click="confirm"
                >
                    {{ confirming ? 'A inscrever…' : `Inscrever ${toEnroll}` }}
                </Button>
            </div>
        </template>
    </section>
</template>

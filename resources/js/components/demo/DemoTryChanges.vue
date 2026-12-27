<script setup lang="ts">
import { Calculator, RotateCcw } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { compareSheets } from '@/lib/demo';
import type { DemoDomain, DemoSheet, DemoStudent } from '@/lib/demo';
import {
    DEMO_CELL_STATES,
    buildBody,
    cellKey,
    createRecalculator,
    originalCell,
    parsePoints,
    sameCell,
    sendRecalculation,
    weightsChanged,
    weightsTotal,
} from '@/lib/demoRecalculation';
import type { DemoCellChange, DemoCellState, DemoEditor, DemoRecalculationResult, DemoSend } from '@/lib/demoRecalculation';
import { pct } from '@/lib/results';
import DemoComparison from './DemoComparison.vue';

/**
 * «Experimente alterar» — o RECÁLCULO LIVRE sobre os dados fictícios.
 *
 * O professor altera as classificações de um elemento (por aluno), os estados
 * e as ponderações dos domínios. Cada alteração CONCLUÍDA (ao sair do campo,
 * com Enter, ao escolher um estado, ou em «Aplicar») pede ao servidor que
 * volte a calcular a pauta com o motor real, em memória; nada é guardado.
 * Escrever num campo não dispara pedido nenhum.
 *
 * Os limites que o campo mostra (a cotação, o máximo do bónus, a soma 100) só
 * poupam um pedido recusado: quem decide é o Form Request do servidor.
 *
 * Reutilizável: recebe o editor (os factos do cenário) e devolve o resultado
 * pelo evento `result`; cada página decide onde o mostra.
 */
const props = withDefaults(
    defineProps<{
        editor: DemoEditor;
        students: DemoStudent[];
        domains: DemoDomain[];
        canonical: DemoSheet;
        send?: DemoSend;
        delayMs?: number;
        /** Onde está a pauta, quando fica acima desta caixa: depois de recalcular há um atalho para ela. */
        sheetHref?: string;
    }>(),
    { send: undefined, delayMs: 300, sheetHref: undefined },
);

const emit = defineEmits<{ result: [result: DemoRecalculationResult | null] }>();

const instrumentKey = ref(props.editor.instruments[0]?.key ?? '');
const studentKey = ref(props.students[0]?.key ?? '');
const changes = ref<Record<string, DemoCellChange>>({});
const drafts = ref<Record<string, string>>({});
const fieldErrors = ref<Record<string, string>>({});
const weights = ref<Record<string, string>>({ ...props.editor.weights });
const status = ref<'idle' | 'pending' | 'done' | 'error'>('idle');
const message = ref('');
const result = ref<DemoRecalculationResult | null>(null);
/** Muda quando uma escolha de estado é recusada, para o <select> voltar a mostrar o guardado. */
const stateRevision = ref(0);

const recalculator = createRecalculator(props.send ?? sendRecalculation, {
    onPending: () => {
        status.value = 'pending';
        message.value = 'A recalcular…';
    },
    onResult: (next) => {
        result.value = next;
        status.value = 'done';
        message.value = next.changes === 0 && !weightsChanged(props.editor, weights.value) ? 'Recalculado: é o exemplo original.' : 'Recalculado com as alterações.';
        emit('result', next);
    },
    onError: (error) => {
        status.value = 'error';
        message.value = result.value === null ? error.message : `${error.message} A pauta mostrada ainda não inclui a última alteração.`;
    },
}, props.delayMs);

onBeforeUnmount(() => recalculator.reset());

const instrument = computed(() => props.editor.instruments.find((candidate) => candidate.key === instrumentKey.value) ?? null);
const changeList = computed(() => Object.values(changes.value));
const total = computed(() => weightsTotal(weights.value));
const weightsValid = computed(() => total.value === 100);
const hasChanges = computed(() => changeList.value.length > 0 || weightsChanged(props.editor, weights.value));
const comparison = computed(() => (result.value === null ? [] : compareSheets(props.canonical, result.value.sheet)));

function current(item: string): DemoCellChange {
    const key = cellKey(instrumentKey.value, studentKey.value, item);

    return changes.value[key] ?? { instrument: instrumentKey.value, student: studentKey.value, item, ...originalCell(props.editor, instrumentKey.value, studentKey.value, item) };
}

function original(item: string): string {
    const value = originalCell(props.editor, instrumentKey.value, studentKey.value, item);
    const state = DEMO_CELL_STATES.find((option) => option.value === value.state)?.label ?? '';

    return value.state === 'assessed' ? String(value.points).replace('.', ',') : state.toLowerCase();
}

function fieldId(item: string, suffix: string): string {
    return `demo-try-${instrumentKey.value}-${studentKey.value}-${item}-${suffix}`;
}

function pointsText(item: string): string {
    const key = cellKey(instrumentKey.value, studentKey.value, item);

    if (key in drafts.value) {
        return drafts.value[key];
    }

    const value = current(item);

    return value.points === null ? '' : String(value.points).replace('.', ',');
}

/**
 * Guarda a alteração (em memória do ecrã, nunca no servidor). Uma célula NOVA
 * para lá do máximo é recusada e a célula fica como estava.
 */
function record(change: DemoCellChange): boolean {
    const key = cellKey(change.instrument, change.student, change.item);
    const next = { ...changes.value };

    if (sameCell(change, originalCell(props.editor, change.instrument, change.student, change.item))) {
        delete next[key];
    } else if (!(key in next) && Object.keys(next).length >= props.editor.maxChanges) {
        status.value = 'error';
        message.value = `No máximo ${props.editor.maxChanges} alterações. Reponha o exemplo para começar de novo.`;

        return false;
    } else {
        next[key] = change;
    }

    changes.value = next;

    return true;
}

function draftPoints(item: string, text: string): void {
    drafts.value = { ...drafts.value, [cellKey(instrumentKey.value, studentKey.value, item)]: text };
}

/** O fim de uma alteração de pontos: blur ou Enter. */
function commitPoints(item: string, maximum: number): void {
    const key = cellKey(instrumentKey.value, studentKey.value, item);

    if (!(key in drafts.value)) {
        return;
    }

    const text = drafts.value[key];
    const points = parsePoints(text);
    const errors = { ...fieldErrors.value };

    if (points === null || points > maximum) {
        errors[key] = `Indique um valor entre 0 e ${String(maximum).replace('.', ',')}, com até duas casas decimais.`;
        fieldErrors.value = errors;

        return;
    }

    delete errors[key];
    fieldErrors.value = errors;
    const nextDrafts = { ...drafts.value };
    delete nextDrafts[key];
    drafts.value = nextDrafts;

    if (record({ instrument: instrumentKey.value, student: studentKey.value, item, state: 'assessed', points })) {
        schedule();
    }
}

function chooseState(item: string, state: DemoCellState): void {
    const key = cellKey(instrumentKey.value, studentKey.value, item);
    const before = current(item);
    const errors = { ...fieldErrors.value };
    delete errors[key];
    fieldErrors.value = errors;
    const nextDrafts = { ...drafts.value };
    delete nextDrafts[key];
    drafts.value = nextDrafts;

    const fallback = originalCell(props.editor, instrumentKey.value, studentKey.value, item).points ?? 0;
    const recorded = record({
        instrument: instrumentKey.value,
        student: studentKey.value,
        item,
        state,
        points: state === 'assessed' ? (before.points ?? fallback) : null,
    });

    if (recorded) {
        schedule();
    } else {
        // O <select> já mostra a escolha recusada: volta a mostrar o estado guardado.
        stateRevision.value++;
    }
}

function commitWeight(domainKey: string): void {
    if (parsePoints(weights.value[domainKey] ?? '') === null) {
        return;
    }

    schedule();
}

function body() {
    return buildBody(props.editor, changeList.value, weightsChanged(props.editor, weights.value) ? weights.value : null);
}

/** Porque é que o recálculo não pode seguir agora; null quando pode. */
function blockedReason(): string | null {
    if (!weightsValid.value) {
        return 'As ponderações têm de somar 100 % para recalcular.';
    }

    if (Object.keys(fieldErrors.value).length > 0) {
        return 'Corrija os campos assinalados para recalcular.';
    }

    return null;
}

/**
 * Quando não pode seguir, também nada do que estava pendente ou em curso pode
 * chegar depois: seria o resultado de um estado que já não é o do ecrã.
 */
function block(reason: string): void {
    recalculator.reset();
    status.value = 'error';
    message.value = result.value === null ? reason : `${reason} A pauta mostrada ainda não inclui a última alteração.`;
}

function schedule(): void {
    const reason = blockedReason();

    if (reason !== null) {
        block(reason);

        return;
    }

    recalculator.schedule(body());
}

/** «Aplicar»: conclui o que estiver escrito nos campos do elemento e recalcula já. */
function applyNow(): void {
    for (const item of instrument.value?.items ?? []) {
        if (cellKey(instrumentKey.value, studentKey.value, item.code) in drafts.value) {
            commitPoints(item.code, item.points);
        }
    }

    const reason = blockedReason();

    if (reason !== null) {
        block(reason);

        return;
    }

    void recalculator.now(body());
}

function reset(): void {
    recalculator.reset();
    changes.value = {};
    drafts.value = {};
    fieldErrors.value = {};
    weights.value = { ...props.editor.weights };
    result.value = null;
    status.value = 'idle';
    message.value = 'O exemplo foi reposto.';
    emit('result', null);
}

defineExpose({ reset });

watch(
    () => props.editor,
    () => reset(),
);

function studentName(key: string): string {
    const student = props.students.find((candidate) => candidate.key === key);

    return student === undefined ? key : `${student.number}. ${student.name}`;
}

function changeText(change: DemoCellChange): string {
    const element = props.editor.instruments.find((candidate) => candidate.key === change.instrument);
    const state = DEMO_CELL_STATES.find((option) => option.value === change.state)?.label ?? change.state;
    const value = change.state === 'assessed' ? `${String(change.points).replace('.', ',')} pontos` : state.toLowerCase();

    return `${studentName(change.student)} · ${element?.title ?? change.instrument} · ${change.item}: ${value}`;
}

const weightsSummary = computed(() =>
    total.value === null ? 'Uma ponderação não é um número válido.' : `Soma: ${String(total.value).replace('.', ',')} %`,
);
</script>

<template>
    <section aria-labelledby="demo-try-title" class="space-y-4 rounded-[14px] border border-border bg-card p-4 sm:p-6" data-testid="demo-try">
        <div class="space-y-1">
            <h2 id="demo-try-title" class="text-[17px] leading-6 font-semibold">Experimente alterar</h2>
            <p class="text-sm text-muted-foreground" data-testid="demo-try-notice">
                Recálculo sobre os dados fictícios, feito pela aplicação com as mesmas regras das turmas reais. Nada é
                guardado: ao repor o exemplo ou sair da página, tudo volta ao exemplo original. As alterações partem
                sempre do exemplo original.
            </p>
        </div>

        <fieldset class="space-y-3">
            <legend class="text-sm font-semibold">Classificações de um elemento</legend>
            <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1">
                    <label for="demo-try-instrument" class="text-sm font-medium">Elemento</label>
                    <select
                        id="demo-try-instrument"
                        v-model="instrumentKey"
                        class="block min-h-11 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        data-testid="demo-try-instrument"
                    >
                        <option v-for="option in editor.instruments" :key="option.key" :value="option.key">{{ option.title }}</option>
                    </select>
                </div>
                <div class="space-y-1">
                    <label for="demo-try-student" class="text-sm font-medium">Aluno</label>
                    <select
                        id="demo-try-student"
                        v-model="studentKey"
                        class="block min-h-11 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        data-testid="demo-try-student"
                    >
                        <option v-for="student in students" :key="student.key" :value="student.key">{{ student.number }}. {{ student.name }}</option>
                    </select>
                </div>
            </div>

            <ul v-if="instrument" class="divide-y divide-border rounded-[10px] border border-border" data-testid="demo-try-items">
                <li v-for="item in instrument.items" :key="item.code" class="grid gap-2 p-3 sm:grid-cols-[1fr_auto_auto] sm:items-end">
                    <div class="text-sm">
                        <p class="font-medium">{{ item.code }} · {{ item.label }}</p>
                        <p class="text-muted-foreground">
                            {{ item.bonus ? `Bónus, máximo ${String(item.points).replace('.', ',')}` : `Cotação ${String(item.points).replace('.', ',')}` }}
                            · no exemplo: {{ original(item.code) }}
                        </p>
                    </div>
                    <div class="space-y-1">
                        <label :for="fieldId(item.code, 'state')" class="text-xs font-medium">Estado</label>
                        <select
                            :id="fieldId(item.code, 'state')"
                            :key="`${fieldId(item.code, 'state')}-${stateRevision}`"
                            :value="current(item.code).state"
                            class="block min-h-11 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary sm:w-40"
                            :data-testid="`demo-try-state-${item.code}`"
                            @change="chooseState(item.code, ($event.target as HTMLSelectElement).value as DemoCellState)"
                        >
                            <option v-for="option in DEMO_CELL_STATES" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </select>
                    </div>
                    <div class="space-y-1">
                        <label :for="fieldId(item.code, 'points')" class="text-xs font-medium">Pontos (0 a {{ String(item.points).replace('.', ',') }})</label>
                        <input
                            :id="fieldId(item.code, 'points')"
                            type="text"
                            inputmode="decimal"
                            autocomplete="off"
                            :value="pointsText(item.code)"
                            :disabled="current(item.code).state !== 'assessed'"
                            :aria-invalid="fieldErrors[cellKey(instrumentKey, studentKey, item.code)] ? 'true' : undefined"
                            :aria-describedby="fieldErrors[cellKey(instrumentKey, studentKey, item.code)] ? fieldId(item.code, 'error') : undefined"
                            class="block min-h-11 w-full rounded-md border border-input bg-background px-3 text-sm tabular-nums focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60 sm:w-28"
                            :data-testid="`demo-try-points-${item.code}`"
                            @input="draftPoints(item.code, ($event.target as HTMLInputElement).value)"
                            @blur="commitPoints(item.code, item.points)"
                            @keydown.enter.prevent="commitPoints(item.code, item.points)"
                        />
                    </div>
                    <p
                        v-if="fieldErrors[cellKey(instrumentKey, studentKey, item.code)]"
                        :id="fieldId(item.code, 'error')"
                        class="text-sm text-destructive sm:col-span-3"
                    >
                        {{ fieldErrors[cellKey(instrumentKey, studentKey, item.code)] }}
                    </p>
                </li>
            </ul>
        </fieldset>

        <fieldset class="space-y-3">
            <legend class="text-sm font-semibold">Ponderações dos domínios</legend>
            <div class="grid gap-3 sm:grid-cols-5">
                <div v-for="domain in domains" :key="domain.key" class="space-y-1">
                    <label :for="`demo-try-weight-${domain.key}`" class="text-sm font-medium">{{ domain.name }} (%)</label>
                    <input
                        :id="`demo-try-weight-${domain.key}`"
                        v-model="weights[domain.key]"
                        type="text"
                        inputmode="decimal"
                        autocomplete="off"
                        :aria-describedby="'demo-try-weights-total'"
                        class="block min-h-11 w-full rounded-md border border-input bg-background px-3 text-sm tabular-nums focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        :data-testid="`demo-try-weight-${domain.key}`"
                        @blur="commitWeight(domain.key)"
                        @keydown.enter.prevent="commitWeight(domain.key)"
                    />
                </div>
            </div>
            <p id="demo-try-weights-total" class="text-sm" :class="weightsValid ? 'text-muted-foreground' : 'text-destructive'" data-testid="demo-try-weights-total">
                {{ weightsSummary }}<template v-if="total !== null && !weightsValid"> — têm de somar 100 %.</template>
            </p>
        </fieldset>

        <div class="flex flex-wrap items-center gap-2">
            <Button
                type="button"
                class="min-h-11"
                data-testid="demo-try-apply"
                @click="applyNow"
            >
                <Calculator class="size-4" aria-hidden="true" />
                Aplicar
            </Button>
            <Button variant="outline"
                type="button"
                class="min-h-11"
                data-testid="demo-try-reset"
                :disabled="!hasChanges && result === null"
                @click="reset"
            >
                <RotateCcw class="size-4" aria-hidden="true" />
                Repor o exemplo
            </Button>
            <p class="text-sm text-muted-foreground" data-testid="demo-try-count">
                {{ changeList.length }} {{ changeList.length === 1 ? 'alteração' : 'alterações' }} de {{ editor.maxChanges }} possíveis
            </p>
        </div>

        <p role="status" aria-live="polite" class="text-sm" :class="status === 'error' ? 'text-destructive' : ''" data-testid="demo-try-status">{{ message }}</p>
        <Button v-if="result && sheetHref" as-child variant="outline" class="min-h-11">
            <a :href="sheetHref" data-testid="demo-jump-sheet">Ver o resultado na pauta</a>
        </Button>

        <details v-if="changeList.length" class="text-sm">
            <summary class="min-h-11 cursor-pointer py-2 font-medium">Ver as alterações</summary>
            <ul class="list-disc space-y-0.5 pl-5" data-testid="demo-try-changes">
                <li v-for="change in changeList" :key="cellKey(change.instrument, change.student, change.item)">{{ changeText(change) }}</li>
            </ul>
        </details>

        <div v-if="result" class="space-y-3" data-testid="demo-try-result">
            <p v-if="weightsChanged(editor, weights)" class="text-sm">
                Ponderações usadas:
                <span v-for="(domain, index) in result.domains" :key="domain.key">{{ index ? ' · ' : '' }}{{ domain.name }} {{ pct(domain.weight_percent) }}</span>
            </p>
            <DemoComparison :comparison="comparison" caption="Resultado global de cada aluno antes e depois das alterações" testid="demo-try-comparison" />
        </div>
    </section>
</template>

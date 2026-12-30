<script setup lang="ts">
/**
 * Correção por questões: Estudante | Q1 | … | Total | Classificação. Grava sozinha; a pauta só
 * muda na conferência.
 */
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, reactive, ref } from 'vue';
import GridCommentDialog from '@/components/higher-education/GridCommentDialog.vue';
import type { GridComment } from '@/components/higher-education/GridCommentDialog.vue';
import GridRow from '@/components/higher-education/GridRow.vue';
import PageHeader from '@/components/PageHeader.vue';
import SyntheticDataNotice from '@/components/teaching-levels/SyntheticDataNotice.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { GridDraftScope } from '@/composables/useGridDraft';
import { useHigherEducationConditionsLink } from '@/composables/useHigherEducationConditionsLink';
import {
    cellKey,
    studentKey,
    useHigherEducationGridSync,
} from '@/composables/useHigherEducationGridSync';
import type { Stored } from '@/composables/useHigherEducationGridSync';
import {
    cellText,
    formatPoints,
    itemName,
    parseCell,
    searchKey,
    tally,
} from '@/lib/higherEducationGrid';
import type { GridItem } from '@/lib/higherEducationGrid';

type Student = {
    enrollment: string;
    name: string;
    number: string | null;
    groups: string[];
};

const props = defineProps<{
    unit: {
        ulid: string;
        name: string;
        code: string | null;
        label: string;
        year_label: string;
    };
    grid: {
        ulid: string;
        title: string;
        exam: boolean;
        applied_on: string | null;
        total: string;
        scale: string;
        confirmed_at: string | null;
    };
    items: GridItem[];
    students: Student[];
    groups: { ulid: string; name: string }[];
    cells: Record<string, Stored>;
    statuses: Record<string, { status: string; version: number }>;
    scope: GridDraftScope;
    canEdit: boolean;
    conditionsNotice?: string | null;
    commentsEnabled?: boolean;
    comments?: Record<string, GridComment>;
}>();

const comments = reactive<Record<string, GridComment>>({ ...props.comments });
const commenting = ref<string | null>(null);
const commentingName = computed(
    () =>
        props.students.find(
            (student) => student.enrollment === commenting.value,
        )?.name ?? '',
);

// Sem 2FA, os avisos do portão levam a Configurações › Segurança; senão, às condições.
const conditionsLink = useHigherEducationConditionsLink();
// A ligação da falha de gravação: a do servidor; sem ela, a da faixa (nenhuma em suporte técnico sem 2FA).
const saveFailureLink = computed(
    () => sync.conditionsAction.value ?? conditionsLink.value,
);
const base = `/superior/grelhas/${props.grid.ulid}`;
const unitUrl = `/superior/unidades/${props.unit.ulid}?separador=classificacoes`;

const initial: Record<string, Stored> = { ...props.cells };

for (const [enrollment, student] of Object.entries(props.statuses)) {
    initial[studentKey(enrollment)] = {
        state: student.status,
        points: null,
        version: student.version,
    };
}

const sync = useHigherEducationGridSync({
    url: `${base}/celulas`,
    scope: props.scope,
    fingerprint: JSON.stringify(
        props.items.map((item) => [item.ulid, item.max_points]),
    ),
    initial,
    keys: () =>
        new Set(
            props.students.flatMap((student) => [
                studentKey(student.enrollment),
                ...props.items.map((item) =>
                    cellKey(student.enrollment, item.ulid),
                ),
            ]),
        ),
});

/* ─── O que se escreve ─── */
const texts = reactive<Record<string, string>>({});
const invalid = reactive<Record<string, string>>({});
const timers = new Map<string, ReturnType<typeof setTimeout>>();

function typed(key: string, text: string, max: string): void {
    texts[key] = text;
    delete invalid[key];
    clearTimeout(timers.get(key));
    timers.set(
        key,
        setTimeout(() => commit(key, max, false), 900),
    );
}

/** `leaving`: saiu da célula — aí mostra-se a forma limpa do que ficou («7,50» → «7,5»). */
function commit(key: string, max: string, leaving = true): void {
    clearTimeout(timers.get(key));

    if (texts[key] === undefined) {
        return;
    }

    const parsed = parseCell(texts[key], max);

    if (parsed.kind === 'incomplete') {
        if (leaving) {
            invalid[key] = 'Número incompleto.';
        }

        return;
    }

    if (parsed.kind === 'invalid') {
        // Fica à vista, assinalado, e nada se grava por cima do que lá estava.
        invalid[key] = parsed.message;

        return;
    }

    sync.set(key, parsed.value);

    if (leaving) {
        delete texts[key];
    }
}

function setValue(key: string, state: string, points: string | null): void {
    delete texts[key];
    delete invalid[key];
    sync.set(key, { state, points });
}

function setStatus(enrollment: string, status: string): void {
    sync.set(studentKey(enrollment), { state: status, points: null });
}

/* ─── Célula ativa (botões para o toque) ─── */
const active = ref<{ key: string; max: string; label: string } | null>(null);

const activeCriterion = computed(
    () =>
        props.items.find(
            (item) => item.ulid === active.value?.key.split(':')[1],
        )?.criterion ?? null,
);

/* ─── Teclado ─── */
const table = ref<HTMLElement | null>(null);

function focusCell(row: number, column: number): boolean {
    const input = table.value?.querySelector<HTMLInputElement>(
        `input[data-grid-row="${row}"][data-grid-col="${column}"]`,
    );

    if (!input) {
        return false;
    }

    if (input.disabled) {
        return false;
    }

    input.focus();
    input.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });

    return true;
}

/** Salta as linhas sem caixa ativa (faltou, dispensado). */
function move(row: number, column: number, step: 1 | -1): void {
    for (
        let next = row + step;
        next >= 0 && next < visible.value.length;
        next += step
    ) {
        if (focusCell(next, column)) {
            return;
        }
    }
}

function onKey(
    event: KeyboardEvent,
    row: number,
    column: number,
    enrollment: string,
): void {
    const input = event.target as HTMLInputElement;
    const all =
        input.selectionStart === 0 && input.selectionEnd === input.value.length;

    if (
        event.key === 'ArrowDown' ||
        (event.key === 'Enter' && !event.shiftKey)
    ) {
        event.preventDefault();
        move(row, column, 1);
    } else if (event.key === 'ArrowUp' || event.key === 'Enter') {
        event.preventDefault();
        move(row, column, -1);
    } else if (
        event.key === 'ArrowRight' &&
        (all || input.selectionStart === input.value.length)
    ) {
        if (focusCell(row, column + 1)) {
            event.preventDefault();
        }
    } else if (event.key === 'ArrowLeft' && (all || input.selectionEnd === 0)) {
        if (focusCell(row, column - 1)) {
            event.preventDefault();
        }
    } else if (
        (event.key === 'f' || event.key === 'F') &&
        !event.ctrlKey &&
        !event.metaKey &&
        !event.altKey
    ) {
        event.preventDefault();
        delete texts[cellKey(enrollment, props.items[column].ulid)];
        setStatus(enrollment, 'absent');
        void nextTick(() => move(row, column, 1));
    } else if (event.key === 'Escape') {
        const key = cellKey(enrollment, props.items[column].ulid);
        delete texts[key];
        delete invalid[key];
    }
}

/*
 * Turmas grandes: cada linha é uma grelha CSS que o browser só desenha quando está à vista
 * (`content-visibility`). Sem isto, cada célula escrita numa turma de 250 voltava a calcular o
 * estilo de seis mil elementos (≈300 ms contra ≈100 ms, medidos).
 */
const large = computed(() => props.students.length > 60);

/* ─── Pesquisa, ordenação e filtro ─── */
const search = ref('');
const group = ref('');
const sort = ref<'name' | 'number' | 'total'>('name');
const compact = ref(true);
/** A ordem calcula-se quando se pede, não a cada tecla: as linhas não saltam durante a correção. */
const order = ref<Student[]>([...props.students]);

function applySort(): void {
    const sorted = [...props.students];

    if (sort.value === 'number') {
        sorted.sort((left, right) =>
            (left.number ?? '').localeCompare(right.number ?? '', 'pt', {
                numeric: true,
            }),
        );
    } else if (sort.value === 'total') {
        const total = new Map(
            sorted.map((student) => [
                student.enrollment,
                tally(
                    props.items,
                    props.items.map((item) =>
                        sync.valueOf(cellKey(student.enrollment, item.ulid)),
                    ),
                ).obtained,
            ]),
        );
        sorted.sort(
            (left, right) =>
                total.get(right.enrollment)! - total.get(left.enrollment)!,
        );
    }

    order.value = sorted;
}

const visible = computed(() => {
    const needle = searchKey(search.value);

    return order.value.filter(
        (student) =>
            (group.value === '' || student.groups.includes(group.value)) &&
            (needle === '' ||
                searchKey(`${student.number ?? ''} ${student.name}`).includes(
                    needle,
                )),
    );
});

const progress = computed(() => {
    const counts = { complete: 0, partial: 0, untouched: 0, out: 0 };

    for (const student of props.students) {
        if (sync.valueOf(studentKey(student.enrollment)).state !== 'pending') {
            counts.out++;

            continue;
        }

        const result = tally(
            props.items,
            props.items.map((item) =>
                sync.valueOf(cellKey(student.enrollment, item.ulid)),
            ),
        );
        counts[
            result.complete
                ? 'complete'
                : result.started
                  ? 'partial'
                  : 'untouched'
        ]++;
    }

    return counts;
});

const groupHeaders = computed(() => {
    if (props.items.every((item) => !item.group)) {
        return [];
    }

    const headers: { label: string; span: number }[] = [];

    for (const item of props.items) {
        const last = headers[headers.length - 1];

        if (last && last.label === (item.group ?? '')) {
            last.span++;
        } else {
            headers.push({ label: item.group ?? '', span: 1 });
        }
    }

    return headers;
});

/* ─── Estado da gravação ─── */
const invalidCount = computed(() => Object.keys(invalid).length);
const conflictList = computed(() =>
    Object.keys(sync.conflicts).map((key) => {
        const [enrollment, item] = key.split(':');
        const student = props.students.find(
            (candidate) => candidate.enrollment === enrollment,
        );
        const label =
            item === 's'
                ? 'estado'
                : itemName(
                      props.items.find((candidate) => candidate.ulid === item)!,
                  );
        const show = (value: { state: string; points: string | null }) =>
            item === 's'
                ? ({ pending: '—', absent: 'Faltou', excused: 'Dispensado' }[
                      value.state
                  ] ?? value.state)
                : cellText(value) || 'por corrigir';

        return {
            key,
            title: `${student?.name ?? ''} · ${label}`,
            mine: show(sync.valueOf(key)),
            theirs: show(sync.storedOf(key)),
        };
    }),
);

const statusLabel = computed(() => {
    if (sync.status.value === 'conflict') {
        return `Em conflito (${Object.keys(sync.conflicts).length})`;
    }

    if (sync.status.value === 'saving') {
        return 'A guardar…';
    }

    return sync.status.value === 'unsaved' || invalidCount.value > 0
        ? 'Por guardar'
        : 'Guardado';
});

function keepStored(key: string): void {
    delete texts[key];
    sync.keepStored(key);
}

/** Porque é que ainda não se pode conferir: nada avança com o valor anterior em silêncio. */
const blocked = ref<string | null>(null);

/** Grava o que falta antes de sair da correção; com células assinaladas ou por guardar, fica-se aqui. */
async function leaveTo(url: string, purpose: string): Promise<void> {
    blocked.value = null;

    for (const key of Object.keys(texts)) {
        const item = props.items.find(
            (candidate) => candidate.ulid === key.split(':')[1],
        );
        commit(key, item?.max_points ?? '0');
    }

    const bad = new Set([...Object.keys(invalid), ...Object.keys(sync.errors)])
        .size;

    if (bad > 0) {
        blocked.value = `Há ${bad} ${bad === 1 ? 'célula assinalada' : 'células assinaladas'}: corrija ou apague antes de ${purpose}.`;
        search.value = '';
        group.value = '';
        await nextTick();
        table.value
            ?.querySelector<HTMLInputElement>('input[aria-invalid="true"]')
            ?.focus();

        return;
    }

    if (!(await sync.flush())) {
        // O motivo certo: condições por aceitar, sessão, sem ligação ou conflito.
        blocked.value =
            sync.failure.value ??
            (Object.keys(sync.conflicts).length > 0
                ? `Há valores em conflito. Decida quais ficam antes de ${purpose}.`
                : `Ainda há alterações por guardar. Resolva-as antes de ${purpose}.`);

        return;
    }

    router.visit(url);
}
</script>

<template>
    <Head :title="`${grid.title} — ${unit.name}`" />

    <div class="space-y-3 p-4">
        <p>
            <Link
                :href="unitUrl"
                class="inline-flex min-h-11 items-center text-sm text-primary underline-offset-4 hover:underline"
                >← {{ unit.name }}</Link
            >
        </p>
        <SyntheticDataNotice />
        <p
            v-if="conditionsNotice"
            class="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
            role="note"
            data-test="conditions-notice"
        >
            {{ conditionsNotice }}
            <a
                v-if="conditionsLink"
                :href="conditionsLink.href"
                target="_blank"
                rel="noopener"
                class="text-primary underline"
                data-test="conditions-notice-link"
                >{{ conditionsLink.label }}</a
            >
        </p>
        <PageHeader
            :title="grid.title"
            :description="`${unit.name} · ${unit.label} · ${unit.year_label} · cotação total ${formatPoints(grid.total)} · classificação em ${formatPoints(grid.scale)}`"
        >
            <template #actions>
                <Button as-child variant="outline">
                    <Link :href="`${base}/questoes`">Questões</Link>
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="items.length === 0"
                    data-test="open-print"
                    @click="leaveTo(`${base}/imprimir`, 'exportar')"
                    >Exportar ou imprimir</Button
                >
                <Button
                    type="button"
                    :disabled="items.length === 0"
                    data-test="open-review"
                    @click="leaveTo(`${base}/conferencia`, 'conferir')"
                    >Conferir e confirmar</Button
                >
            </template>
        </PageHeader>

        <p
            v-if="items.length === 0"
            class="rounded-lg border border-border p-4"
        >
            Esta grelha ainda não tem questões.
            <Link :href="`${base}/questoes`" class="text-primary underline"
                >Definir as questões</Link
            >
        </p>

        <template v-else>
            <div class="flex flex-wrap items-center gap-2">
                <Input
                    v-model="search"
                    type="search"
                    placeholder="Procurar por nome ou número"
                    aria-label="Procurar estudante"
                    class="w-full sm:w-64"
                    data-test="grid-search"
                />
                <label class="flex items-center gap-1 text-sm">
                    Ordenar
                    <select
                        v-model="sort"
                        class="h-9 rounded-md border border-input bg-background px-2 pointer-coarse:h-11"
                        data-test="grid-sort"
                        @change="applySort"
                    >
                        <option value="name">Nome</option>
                        <option value="number">Número</option>
                        <option value="total">Total</option>
                    </select>
                </label>
                <label
                    v-if="groups.length > 0"
                    class="flex items-center gap-1 text-sm"
                >
                    Turno
                    <select
                        v-model="group"
                        class="h-9 rounded-md border border-input bg-background px-2 pointer-coarse:h-11"
                    >
                        <option value="">Todos</option>
                        <option
                            v-for="option in groups"
                            :key="option.ulid"
                            :value="option.ulid"
                        >
                            {{ option.name }}
                        </option>
                    </select>
                </label>
                <label class="flex min-h-11 items-center gap-1 text-sm">
                    <input v-model="compact" type="checkbox" class="size-4" />
                    Compacta
                </label>
                <p
                    class="ml-auto rounded-full border px-3 py-1 text-sm font-medium"
                    :class="{
                        'border-destructive text-destructive':
                            sync.status.value === 'conflict',
                        'border-amber-500':
                            sync.status.value === 'unsaved' || invalidCount > 0,
                        'border-border': sync.status.value === 'saved',
                    }"
                    role="status"
                    aria-live="polite"
                    data-test="save-status"
                >
                    {{ statusLabel }}
                </p>
            </div>

            <p class="text-sm text-muted-foreground" data-test="grid-progress">
                {{ progress.complete }} corrigidos ·
                {{ progress.partial + progress.untouched }} por corrigir ({{
                    progress.partial
                }}
                em curso)<template v-if="progress.out > 0">
                    · {{ progress.out }} faltaram ou dispensados</template
                >
            </p>
            <p class="text-xs text-muted-foreground">
                Vazio é «por corrigir», não é zero. Escreva B para «em branco»
                (vale zero), N/A para «não aplicável» (sai da cotação) e F para
                falta. Enter passa ao estudante seguinte, Tab à questão
                seguinte.
            </p>

            <p
                v-if="blocked"
                class="rounded-lg border border-destructive p-3 text-sm"
                role="alert"
                data-test="review-blocked"
            >
                {{ blocked }}
            </p>
            <p
                v-if="sync.failure.value"
                class="rounded-lg border border-destructive p-3 text-sm"
                role="alert"
                data-test="save-failure"
            >
                {{ sync.failure.value }}
                <a
                    v-if="sync.conditions.value && saveFailureLink"
                    :href="saveFailureLink.href"
                    target="_blank"
                    rel="noopener"
                    class="text-primary underline"
                    data-test="save-failure-conditions-link"
                    >{{ saveFailureLink.label }}</a
                >
            </p>
            <p
                v-if="sync.restored.value > 0"
                class="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
                role="status"
                data-test="draft-restored"
            >
                Recuperámos deste dispositivo {{ sync.restored.value }}
                {{
                    sync.restored.value === 1
                        ? 'alteração que não tinha sido guardada'
                        : 'alterações que não tinham sido guardadas'
                }}.
            </p>
            <div
                v-if="conflictList.length > 0"
                class="space-y-2 rounded-lg border border-destructive p-3 text-sm"
                data-test="grid-conflicts"
            >
                <p class="font-medium">
                    Estes valores foram alterados noutra janela ou noutro
                    aparelho. Nada foi substituído: decida.
                </p>
                <ul class="max-h-48 space-y-2 overflow-auto">
                    <li
                        v-for="conflict in conflictList"
                        :key="conflict.key"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <span class="min-w-0 flex-1">{{ conflict.title }}</span>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            data-test="keep-stored"
                            @click="keepStored(conflict.key)"
                            >Manter o guardado ({{ conflict.theirs }})</Button
                        >
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            data-test="use-mine"
                            @click="sync.useMine(conflict.key)"
                            >Usar o meu ({{ conflict.mine }})</Button
                        >
                    </li>
                </ul>
            </div>

            <p
                v-if="students.length === 0"
                class="rounded-lg border border-border p-4"
            >
                Ainda não há estudantes nesta unidade curricular.
            </p>
            <div
                v-else
                ref="table"
                class="max-h-[70vh] overflow-auto rounded-lg border border-border"
            >
                <table
                    role="table"
                    class="w-max min-w-full border-separate border-spacing-0 text-sm"
                    :class="{ 'large-grid': large }"
                    :style="{ '--grid-items': items.length }"
                >
                    <thead role="rowgroup" class="sticky top-0 z-20 bg-muted">
                        <tr v-if="groupHeaders.length > 0" role="row">
                            <th
                                class="sticky left-0 z-30 border-r border-border bg-muted"
                                colspan="1"
                            ></th>
                            <th
                                v-for="(header, index) in groupHeaders"
                                :key="index"
                                :colspan="header.span"
                                :style="{ gridColumn: `span ${header.span}` }"
                                scope="colgroup"
                                class="border-b border-l border-border bg-muted px-2 py-1 text-center"
                            >
                                {{ header.label }}
                            </th>
                            <th
                                class="bg-muted"
                                colspan="3"
                                style="grid-column: span 3"
                            ></th>
                        </tr>
                        <tr role="row">
                            <th
                                scope="col"
                                class="sticky left-0 z-30 border-r border-b border-border bg-muted px-2 py-1.5 text-left"
                            >
                                Estudante
                            </th>
                            <th
                                v-for="item in items"
                                :key="item.ulid"
                                scope="col"
                                class="border-b border-border bg-muted px-1 py-1.5 text-center"
                            >
                                <span class="block">{{ item.label }}</span>
                                <span
                                    class="block text-xs font-normal text-muted-foreground"
                                    >/ {{ formatPoints(item.max_points) }}</span
                                >
                            </th>
                            <th
                                scope="col"
                                class="border-b border-border bg-muted px-1"
                            >
                                Estado
                            </th>
                            <th
                                scope="col"
                                class="border-b border-l border-border bg-muted px-2 text-right"
                            >
                                Total
                            </th>
                            <th
                                scope="col"
                                class="border-b border-border bg-muted px-2 text-right"
                            >
                                Classificação
                            </th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        <GridRow
                            v-for="(student, index) in visible"
                            :key="student.enrollment"
                            :student="student"
                            :row-index="index"
                            :items="items"
                            :scale="grid.scale"
                            :can-edit="canEdit"
                            :compact="compact"
                            :sync="sync"
                            :texts="texts"
                            :invalid="invalid"
                            :comment="
                                commentsEnabled &&
                                (canEdit || comments[student.enrollment])
                                    ? {
                                          has: !!comments[student.enrollment]
                                              ?.comment,
                                      }
                                    : undefined
                            "
                            @comment="commenting = $event"
                            @typed="typed"
                            @commit="commit"
                            @key="onKey"
                            @focused="
                                (key, max, label) =>
                                    (active = { key, max, label })
                            "
                            @status="setStatus"
                        />
                    </tbody>
                </table>
            </div>

            <GridCommentDialog
                v-if="commentsEnabled"
                :url="`${base}/comentario`"
                :enrollment="commenting"
                :name="commentingName"
                :names="
                    Object.fromEntries(
                        students.map((student) => [
                            student.enrollment,
                            student.name,
                        ]),
                    )
                "
                :comments="comments"
                :can-edit="canEdit"
                @close="commenting = null"
                @saved="
                    (enrollment, comment) => (comments[enrollment] = comment)
                "
            />

            <div
                v-if="canEdit && active"
                class="sticky bottom-0 z-30 flex flex-wrap items-center gap-2 rounded-lg border border-border bg-card p-2 text-sm shadow-lg"
                data-test="cell-actions"
            >
                <details
                    v-if="activeCriterion"
                    :key="active.key.split(':')[1]"
                    class="w-full"
                    data-test="active-criterion"
                >
                    <summary class="min-h-8 cursor-pointer content-center">
                        Critério de correção
                    </summary>
                    <p class="max-h-32 overflow-auto whitespace-pre-wrap">
                        {{ activeCriterion }}
                    </p>
                </details>
                <span class="min-w-0 truncate">{{ active.label }}</span>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    @mousedown.prevent
                    @click="
                        setValue(
                            active.key,
                            'scored',
                            Number(active.max).toFixed(2),
                        )
                    "
                    >Cotação toda</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    @mousedown.prevent
                    @click="setValue(active.key, 'scored', '0.00')"
                    >Zero</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    @mousedown.prevent
                    @click="setValue(active.key, 'blank', null)"
                    >Em branco</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    @mousedown.prevent
                    @click="setValue(active.key, 'not_applicable', null)"
                    >Não aplicável</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @mousedown.prevent
                    @click="setValue(active.key, 'pending', null)"
                    >Por corrigir</Button
                >
            </div>
        </template>
    </div>
</template>

<style scoped>
.large-grid,
.large-grid thead,
.large-grid :deep(tbody) {
    display: block;
}

.large-grid :deep(tr) {
    --name-column: 7rem;
    display: grid;
    grid-template-columns:
        var(--name-column) repeat(var(--grid-items), 5rem)
        9rem 13rem 8rem;
    width: max-content;
}

@media (min-width: 640px) {
    .large-grid :deep(tr) {
        --name-column: 15rem;
    }
}

.large-grid :deep(tbody tr) {
    content-visibility: auto;
    contain-intrinsic-size: auto 3.25rem;
}
</style>

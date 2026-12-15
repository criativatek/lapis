<script setup lang="ts" generic="T extends GridBlock">
import { Plus } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { freeCells, gridRange, placeBlocks, toTime } from '@/lib/weekGrid';
import type { FreeCell, GridBlock, GridDay } from '@/lib/weekGrid';

/**
 * A GRELHA SEMANAL (0.267.0), uma só para o horário do professor, «Horários e apoios» e o horário
 * do aluno: dias × horas, os blocos na sua hora, os que se cruzam lado a lado, e as horas livres
 * prontas a escolher. SÓ APRESENTAÇÃO: recebe itens, desenha-os pelo `slot` da página e emite
 * `free` com o dia e as horas. Não guarda nada nem conhece permissões — a página diz se se pode
 * marcar (`canCreate`) e trata do resto com os formulários de sempre.
 *
 * NO TELEMÓVEL não há grelha espremida: um dia de cada vez, com as mesmas horas livres e alvos de
 * 44 px. Na impressão a grelha sai; cada página imprime a sua lista.
 *
 * TECLADO: os blocos são botões normais; as horas livres são UMA paragem de Tab, e as setas andam
 * entre elas (cima/baixo no dia, esquerda/direita entre dias).
 */
const props = withDefaults(
    defineProps<{
        days: GridDay<T>[];
        /** O nome da região («Horário semanal»). */
        label: string;
        canCreate?: boolean;
        /** O que a célula livre faz, para o seu nome: «marcar apoio». */
        action?: string;
        duration?: number;
        /** O que se diz num dia sem blocos. */
        emptyText?: string;
        /**
         * ARRASTAR (0.276.0): que blocos se podem arrastar. Ausente, nenhum. Arrastar só liga um bloco a uma hora
         * livre (`drop`); quem move é a página, e há sempre uma alternativa por menu, teclado e toque.
         */
        canDrag?: (item: T) => boolean;
    }>(),
    { canCreate: false, action: 'marcar', duration: 50, emptyText: 'Nada marcado', canDrag: undefined },
);

const emit = defineEmits<{ free: [cell: FreeCell]; drop: [cell: FreeCell, key: string] }>();

defineSlots<{ item(props: { item: T; day: GridDay<T> }): unknown }>();

/** Um tempo de 50 minutos mostra as três linhas do bloco por inteiro. */
const PX_WIDE = 80;
/** Meia hora, a célula mais curta, dá 44 px já com a folga entre células. */
const PX_NARROW = 92;

// Sem `matchMedia` (testes, navegadores antigos) lê-se como um ecrã largo.
const supportsQuery = typeof window !== 'undefined' && typeof window.matchMedia === 'function';
const matchesWide = useMediaQuery('(min-width: 1024px)');
const wide = computed(() => !supportsQuery || matchesWide.value);
const pxPerHour = computed(() => (wide.value ? PX_WIDE : PX_NARROW));

// ----------------------------------------------------------- os dias à vista

const weekendShown = ref(false);
const weekendHasItems = computed(() => props.days.some((day) => day.weekday >= 6 && day.items.length > 0));
/** Sábado e domingo só aparecem quando têm alguma coisa, ou quando se pedem. */
const shownDays = computed(() => props.days.filter((day) => day.weekday <= 5 || day.items.length > 0 || weekendShown.value));

const selected = ref<number | null>(null);
const selectedDay = computed(
    () => shownDays.value.find((day) => day.weekday === selected.value) ?? shownDays.value.find((day) => day.isToday) ?? shownDays.value[0],
);
const visibleDays = computed(() => (wide.value ? shownDays.value : selectedDay.value ? [selectedDay.value] : []));

function stepDay(offset: number): boolean {
    const index = shownDays.value.findIndex((day) => day.weekday === selectedDay.value?.weekday);
    const next = shownDays.value[index + offset];

    if (next === undefined) {
        return false;
    }

    selected.value = next.weekday;

    return true;
}

// ------------------------------------------------------------- onde fica tudo

const range = computed(() => gridRange(shownDays.value));
const hours = computed(() => {
    const marks: number[] = [];

    for (let at = range.value.start; at <= range.value.end; at += 60) {
        marks.push(at);
    }

    return marks;
});
const height = computed(() => ((range.value.end - range.value.start) / 60) * pxPerHour.value);

function y(minutes: number): number {
    return ((minutes - range.value.start) / 60) * pxPerHour.value;
}

const columns = computed(() =>
    visibleDays.value.map((day) => ({
        day,
        blocks: placeBlocks(day.items).map((block) => ({
            ...block,
            style: {
                top: `${y(block.start)}px`,
                height: `${y(block.end) - y(block.start) - 2}px`,
                left: `${(block.lane / block.lanes) * 100}%`,
                width: `calc(${100 / block.lanes}% - 2px)`,
            },
        })),
        cells: props.canCreate ? freeCells(day, range.value, props.duration) : [],
    })),
);

// ------------------------------------------------------- as horas livres

const root = ref<HTMLElement | null>(null);
const activeKey = ref<string | null>(null);
const allCells = computed(() => columns.value.flatMap((column) => column.cells));
/** A célula que o Tab encontra: a última em que se esteve, senão a primeira de hoje, senão a primeira. */
const tabStop = computed(() => {
    const keys = allCells.value;
    const today = columns.value.find((column) => column.day.isToday)?.cells[0];

    return (keys.find((cell) => cell.key === activeKey.value) ?? today ?? keys[0])?.key ?? null;
});

watch(
    () => props.days.map((day) => day.date).join('|'),
    () => (activeKey.value = null),
);

function cellName(day: GridDay<T>, cell: FreeCell): string {
    return `${day.name}, ${cell.startsAt}, livre — ${props.action}`;
}

function focusCell(cell: FreeCell | undefined): void {
    if (cell === undefined) {
        return;
    }

    activeKey.value = cell.key;
    void nextTick(() => root.value?.querySelector<HTMLElement>(`[data-free-cell="${cell.key}"]`)?.focus());
}

function closest(cells: FreeCell[], top: number): FreeCell | undefined {
    return [...cells].sort((a, b) => Math.abs(a.top - top) - Math.abs(b.top - top))[0];
}

function move(event: KeyboardEvent, columnIndex: number, cell: FreeCell): void {
    const cells = columns.value[columnIndex].cells;
    const index = cells.findIndex((candidate) => candidate.key === cell.key);
    const sideways = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        focusCell(cells[index + (event.key === 'ArrowDown' ? 1 : -1)]);

        return;
    }

    if (event.key === 'Home' || event.key === 'End') {
        event.preventDefault();
        focusCell(event.key === 'Home' ? cells[0] : cells[cells.length - 1]);

        return;
    }

    if (sideways === 0) {
        return;
    }

    event.preventDefault();

    if (!wide.value) {
        // Um dia de cada vez: a seta muda de dia e fica na hora mais próxima.
        if (stepDay(sideways)) {
            void nextTick(() => focusCell(closest(allCells.value, cell.top)));
        }

        return;
    }

    // Um dia sem horas livres (fechado ou cheio) salta-se.
    for (let next = columnIndex + sideways; next >= 0 && next < columns.value.length; next += sideways) {
        if (columns.value[next].cells.length > 0) {
            focusCell(closest(columns.value[next].cells, cell.top));

            return;
        }
    }
}

function choose(cell: FreeCell): void {
    activeKey.value = cell.key;
    emit('free', cell);
}

// ------------------------------------------------------------- arrastar

const dragging = ref<string | null>(null);
const dropTarget = ref<string | null>(null);

function startDrag(event: DragEvent, item: T): void {
    dragging.value = item.key;
    event.dataTransfer?.setData('text/plain', item.key);

    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
    }
}

function endDrag(): void {
    dragging.value = null;
    dropTarget.value = null;
}

function overCell(event: DragEvent, cell: FreeCell): void {
    if (dragging.value === null) {
        return;
    }

    event.preventDefault();
    dropTarget.value = cell.key;

    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move';
    }
}

function dropOn(event: DragEvent, cell: FreeCell): void {
    const key = dragging.value ?? event.dataTransfer?.getData('text/plain') ?? null;
    event.preventDefault();
    endDrag();

    if (key !== null && key !== '') {
        emit('drop', cell, key);
    }
}
</script>

<template>
    <section ref="root" class="space-y-2 print:hidden" :aria-label="label" data-testid="week-grid">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p v-if="canCreate" class="text-xs text-muted-foreground">
                {{ wide ? 'Clique' : 'Toque' }} numa hora livre para {{ action }}.
            </p>
            <Button
                v-if="!weekendHasItems && canCreate"
                type="button"
                variant="ghost"
                size="sm"
                class="ml-auto min-h-11"
                :aria-pressed="weekendShown"
                data-testid="toggle-weekend"
                @click="weekendShown = !weekendShown"
                >{{ weekendShown ? 'Esconder o fim de semana' : 'Mostrar o fim de semana' }}</Button
            >
        </div>

        <!-- TELEMÓVEL: um dia de cada vez. -->
        <nav v-if="!wide" class="flex items-center gap-1" aria-label="Dia da semana" data-testid="day-picker">
            <div class="flex min-w-0 flex-1 justify-between gap-1">
                <button
                    v-for="day in shownDays"
                    :key="day.weekday"
                    type="button"
                    class="flex min-h-11 min-w-0 flex-1 flex-col items-center justify-center rounded-md border text-xs outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    :class="day.weekday === selectedDay?.weekday ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                    :aria-pressed="day.weekday === selectedDay?.weekday"
                    :aria-label="`${day.label}${day.items.length > 0 ? `, ${day.items.length} ${day.items.length === 1 ? 'marcação' : 'marcações'}` : ''}`"
                    @click="selected = day.weekday"
                >
                    <span class="font-medium">{{ day.name.slice(0, 3) }}</span>
                    <span aria-hidden="true" class="size-1 rounded-full" :class="day.items.length > 0 ? 'bg-current' : ''"></span>
                </button>
            </div>
        </nav>

        <div
            class="grid rounded-xl border border-border bg-card"
            :style="{ gridTemplateColumns: `3.25rem repeat(${visibleDays.length}, minmax(0, 1fr))` }"
            data-testid="week-grid-columns"
        >
            <!-- O eixo das horas. -->
            <div aria-hidden="true">
                <div class="h-14"></div>
                <div class="relative" :style="{ height: `${height}px` }">
                    <span
                        v-for="hour in hours.slice(0, -1)"
                        :key="hour"
                        class="absolute right-2 -translate-y-1/2 text-xs text-muted-foreground tabular-nums first:translate-y-0"
                        :style="{ top: `${y(hour)}px` }"
                        >{{ toTime(hour) }}</span
                    >
                </div>
            </div>

            <section
                v-for="(column, columnIndex) in columns"
                :key="column.day.weekday"
                class="min-w-0 border-l border-border"
                :class="column.day.isToday ? 'bg-primary/[0.03]' : ''"
                :aria-label="column.day.label"
                :aria-current="column.day.isToday ? 'date' : undefined"
                data-testid="grid-day"
            >
                <header class="flex h-14 flex-col justify-center gap-0.5 border-b border-border px-2">
                    <h2 class="truncate text-sm font-semibold" :class="column.day.isToday ? 'text-primary' : ''">
                        {{ column.day.label }}
                    </h2>
                    <p v-if="column.day.closed" class="truncate text-xs text-muted-foreground" data-testid="grid-day-closed">{{ column.day.closed }}</p>
                    <p v-else-if="column.day.items.length === 0" class="truncate text-xs text-muted-foreground">{{ emptyText }}</p>
                    <p v-else-if="column.day.isToday" class="text-xs text-primary">hoje</p>
                </header>

                <div class="relative" :class="column.day.closed ? 'bg-muted/40' : ''" :style="{ height: `${height}px` }">
                    <div v-for="hour in hours.slice(1, -1)" :key="hour" aria-hidden="true" class="absolute inset-x-0 border-t border-border/60" :style="{ top: `${y(hour)}px` }"></div>

                    <ul>
                        <li
                            v-for="block in column.blocks"
                            :key="block.item.key"
                            class="absolute z-10 overflow-hidden rounded-md border border-border bg-card shadow-xs focus-within:z-20"
                            :class="[canDrag?.(block.item) ? 'cursor-grab' : '', dragging === block.item.key ? 'opacity-50' : '']"
                            :style="block.style"
                            :data-lanes="block.lanes"
                            data-testid="grid-block"
                            :draggable="canDrag?.(block.item) ? 'true' : undefined"
                            @dragstart="canDrag?.(block.item) && startDrag($event, block.item)"
                            @dragend="endDrag"
                        >
                            <slot name="item" :item="block.item" :day="column.day" />
                        </li>
                    </ul>

                    <button
                        v-for="cell in column.cells"
                        :key="cell.key"
                        type="button"
                        class="group absolute inset-x-0.5 flex items-center justify-center rounded-md border border-dashed text-xs text-muted-foreground outline-none hover:border-primary/60 hover:bg-primary/5 hover:text-primary focus-visible:border-primary focus-visible:bg-primary/5 focus-visible:text-primary focus-visible:ring-2 focus-visible:ring-ring"
                        :class="dragging !== null ? (dropTarget === cell.key ? 'border-primary bg-primary/10 text-primary' : 'border-primary/40') : 'border-transparent'"
                        :style="{ top: `${y(cell.top) + 1}px`, height: `${y(cell.bottom) - y(cell.top) - 2}px` }"
                        :tabindex="cell.key === tabStop ? 0 : -1"
                        :aria-label="cellName(column.day, cell)"
                        :data-free-cell="cell.key"
                        @click="choose(cell)"
                        @focus="activeKey = cell.key"
                        @keydown="move($event, columnIndex, cell)"
                        @dragover="overCell($event, cell)"
                        @dragleave="dropTarget === cell.key && (dropTarget = null)"
                        @drop="dropOn($event, cell)"
                    >
                        <span
                            class="flex items-center gap-1 tabular-nums"
                            :class="
                                dragging !== null
                                    ? dropTarget === cell.key
                                        ? 'opacity-100'
                                        : 'opacity-60'
                                    : wide
                                      ? 'opacity-0 group-hover:opacity-100 group-focus-visible:opacity-100'
                                      : 'opacity-60'
                            "
                            aria-hidden="true"
                            ><Plus class="size-3.5" /> {{ cell.startsAt }}</span
                        >
                    </button>
                </div>
            </section>
        </div>
    </section>
</template>

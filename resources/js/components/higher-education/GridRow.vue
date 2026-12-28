<script setup lang="ts">
/**
 * Um estudante da grelha de correção. É um componente à parte para que escrever numa célula só
 * redesenhe a sua linha: há unidades com 250 estudantes.
 */
import { MessageSquare, MessageSquarePlus } from '@lucide/vue';
import { computed } from 'vue';
import { cellKey, studentKey } from '@/composables/useHigherEducationGridSync';
import type { useHigherEducationGridSync } from '@/composables/useHigherEducationGridSync';
import {
    cellText,
    formatCents,
    itemName,
    onScale,
    partialText,
    tally,
} from '@/lib/higherEducationGrid';
import type { GridItem } from '@/lib/higherEducationGrid';

const props = defineProps<{
    student: { enrollment: string; name: string; number: string | null };
    rowIndex: number;
    items: GridItem[];
    scale: string;
    canEdit: boolean;
    compact: boolean;
    sync: ReturnType<typeof useHigherEducationGridSync>;
    /** O que se está a escrever e ainda não é um valor (ou foi recusado), por chave de célula. */
    texts: Record<string, string>;
    invalid: Record<string, string>;
    /** Ausente: os comentários não estão disponíveis. */
    comment?: { has: boolean };
}>();

const emit = defineEmits<{
    typed: [key: string, text: string, max: string];
    commit: [key: string, max: string];
    key: [
        event: KeyboardEvent,
        row: number,
        column: number,
        enrollment: string,
    ];
    focused: [key: string, max: string, label: string];
    status: [enrollment: string, status: string];
    comment: [enrollment: string];
}>();

const status = computed(
    () => props.sync.valueOf(studentKey(props.student.enrollment)).state,
);
const out = computed(() => status.value !== 'pending');
const result = computed(() =>
    tally(
        props.items,
        props.items.map((item) =>
            props.sync.valueOf(cellKey(props.student.enrollment, item.ulid)),
        ),
    ),
);

function keyOf(item: GridItem): string {
    return cellKey(props.student.enrollment, item.ulid);
}

function shown(item: GridItem): string {
    const key = keyOf(item);

    return props.texts[key] ?? cellText(props.sync.valueOf(key));
}

function problem(key: string): string | undefined {
    if (props.invalid[key]) {
        return props.invalid[key];
    }

    if (props.sync.errors[key]) {
        return props.sync.errors[key];
    }

    return props.sync.conflicts[key]
        ? 'Alterada noutra janela. Decida acima.'
        : undefined;
}
</script>

<template>
    <tr role="row" :data-test="`grid-row-${student.enrollment}`">
        <th
            scope="row"
            class="sticky left-0 z-10 w-28 max-w-28 border-r border-b border-border bg-card px-2 py-1 text-left font-medium sm:w-60 sm:max-w-60"
        >
            <span
                class="block truncate"
                :title="`${student.number ?? ''} ${student.name}`"
                >{{ student.name }}</span
            >
            <span
                class="block text-xs font-normal text-muted-foreground tabular-nums"
                >{{ student.number ?? 'sem número' }}</span
            >
            <button
                v-if="comment"
                type="button"
                class="inline-flex min-h-7 items-center gap-1 text-xs font-normal text-primary pointer-coarse:min-h-11"
                :aria-label="`${comment.has ? 'Ver o comentário' : 'Comentar'} sobre ${student.name}`"
                :data-test="`grid-comment-${student.enrollment}`"
                @click="emit('comment', student.enrollment)"
            >
                <component
                    :is="comment.has ? MessageSquare : MessageSquarePlus"
                    class="size-3.5"
                    aria-hidden="true"
                />
                {{ comment.has ? 'Comentário' : 'Comentar' }}
            </button>
        </th>
        <td
            v-for="(item, column) in items"
            :key="item.ulid"
            class="border-b border-border px-1 py-0.5 text-center align-top"
        >
            <input
                :value="shown(item)"
                :aria-label="`${itemName(item)} de ${student.name}`"
                :aria-invalid="problem(keyOf(item)) ? 'true' : undefined"
                :title="problem(keyOf(item))"
                :disabled="!canEdit || out"
                :data-grid-row="rowIndex"
                :data-grid-col="column"
                :data-test="`cell-${student.enrollment}-${item.ulid}`"
                inputmode="decimal"
                autocomplete="off"
                enterkeyhint="next"
                class="rounded-md border border-input bg-background px-1 text-right tabular-nums disabled:opacity-50 aria-invalid:border-2 aria-invalid:border-destructive pointer-coarse:h-11"
                :class="[
                    compact ? 'h-7 w-14' : 'h-10 w-16',
                    sync.isDirty(keyOf(item))
                        ? 'bg-amber-50 dark:bg-amber-950/40'
                        : '',
                ]"
                @input="
                    emit(
                        'typed',
                        keyOf(item),
                        ($event.target as HTMLInputElement).value,
                        item.max_points,
                    )
                "
                @change="emit('commit', keyOf(item), item.max_points)"
                @blur="emit('commit', keyOf(item), item.max_points)"
                @focus="
                    ($event.target as HTMLInputElement).select();
                    emit(
                        'focused',
                        keyOf(item),
                        item.max_points,
                        `${itemName(item)} · ${student.name}`,
                    );
                "
                @keydown="
                    emit('key', $event, rowIndex, column, student.enrollment)
                "
            />
            <p
                v-if="problem(keyOf(item))"
                class="mx-auto max-w-32 text-[11px] leading-tight text-destructive"
                role="alert"
            >
                {{ problem(keyOf(item)) }}
            </p>
        </td>
        <td class="border-b border-border px-1 py-0.5">
            <select
                :value="status"
                :aria-label="`Estado de ${student.name}`"
                :disabled="!canEdit"
                class="h-9 rounded-md border border-input bg-background px-1 text-sm pointer-coarse:h-11"
                :class="{
                    'border-destructive':
                        sync.conflicts[studentKey(student.enrollment)],
                }"
                :data-test="`grid-status-${student.enrollment}`"
                @change="
                    emit(
                        'status',
                        student.enrollment,
                        ($event.target as HTMLSelectElement).value,
                    )
                "
            >
                <option value="pending">—</option>
                <option value="absent">Faltou</option>
                <option value="excused">Dispensado</option>
            </select>
        </td>
        <td
            class="border-b border-l border-border px-2 py-1 text-right tabular-nums"
            :data-test="`grid-total-${student.enrollment}`"
        >
            <template v-if="out">—</template>
            <template v-else-if="result.complete"
                >{{ formatCents(result.obtained) }} /
                {{ formatCents(result.applicable) }}</template
            >
            <span
                v-else-if="result.started"
                class="ml-auto block w-44 text-right text-xs whitespace-normal text-muted-foreground"
                >{{ partialText(result) }}</span
            >
            <span v-else class="text-xs text-muted-foreground"
                >por corrigir</span
            >
        </td>
        <td
            class="border-b border-border px-2 py-1 text-right font-semibold tabular-nums"
            :data-test="`grid-grade-${student.enrollment}`"
        >
            <span v-if="status === 'absent'">Faltou</span>
            <span v-else-if="status === 'excused'">Dispensado</span>
            <span v-else-if="result.complete">{{
                onScale(result, scale)
            }}</span>
            <span v-else class="font-normal text-muted-foreground">—</span>
        </td>
    </tr>
</template>

<script setup lang="ts">
/**
 * A grelha como documento: imprimir, ou levar em Excel ou CSV. Só leitura; os critérios e os
 * comentários só saem quando o docente os marca.
 */
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PrintableDocument from '@/components/documents/PrintableDocument.vue';
import PageHeader from '@/components/PageHeader.vue';
import SyntheticDataNotice from '@/components/teaching-levels/SyntheticDataNotice.vue';
import { Button } from '@/components/ui/button';
import { formatPoints, itemName } from '@/lib/higherEducationGrid';

type SheetStudent = {
    number: string | null;
    name: string;
    cells: { state: string; points: string | null }[];
    subtotals: ({ obtained: string; applicable: string } | null)[];
    record_value: string | null;
    record_status: string;
    obtained: string | null;
    applicable: string | null;
    value: string | null;
    status: string;
    comment: string | null;
};

const props = defineProps<{
    gridUlid: string;
    disclaimer: string;
    sheet: {
        unit: string;
        class_label: string;
        year_label: string;
        title: string;
        applied_on: string | null;
        total: string;
        scale: string;
        items: {
            group: string | null;
            label: string;
            max_points: string;
            criterion: string | null;
        }[];
        groups: { label: string; max_points: string }[];
        students: SheetStudent[];
    };
}>();

/** Com muitas questões, a tabela parte-se em blocos que cabem na folha. */
const PER_BLOCK = 12;

const blocks = computed(() => {
    const result: { start: number; items: typeof props.sheet.items }[] = [];

    for (let start = 0; start < props.sheet.items.length; start += PER_BLOCK) {
        result.push({
            start,
            items: props.sheet.items.slice(start, start + PER_BLOCK),
        });
    }

    return result;
});

const hasCriteria = computed(() =>
    props.sheet.items.some((item) => item.criterion),
);
const hasComments = computed(() =>
    props.sheet.students.some((student) => student.comment),
);
const withCriteria = ref(false);
const withComments = ref(false);

const base = `/superior/grelhas/${props.gridUlid}`;
const exportUrl = (format: 'xlsx' | 'csv') =>
    `${base}/exportar?formato=${format}${withComments.value ? '&comentarios=1' : ''}`;

function cellLabel(cell: { state: string; points: string | null }): string {
    if (cell.state === 'blank') {
        return 'B';
    }

    if (cell.state === 'not_applicable') {
        return 'N/A';
    }

    return cell.state === 'scored' && cell.points !== null
        ? formatPoints(cell.points)
        : '';
}

const shown = (value: string | null) =>
    value === null ? '—' : formatPoints(value);

function print(): void {
    window.print();
}
</script>

<template>
    <Head :title="`${sheet.title} — ${sheet.unit}`" />

    <div class="space-y-3 p-4">
        <div class="space-y-3 print:hidden">
            <p>
                <Link
                    :href="base"
                    class="inline-flex min-h-11 items-center text-sm text-primary underline-offset-4 hover:underline"
                    >← Voltar à correção</Link
                >
            </p>
            <SyntheticDataNotice />
            <PageHeader
                :title="`Exportar ou imprimir · ${sheet.title}`"
                :description="`${sheet.unit} · ${sheet.class_label} · ${sheet.year_label}`"
            >
                <template #actions>
                    <Button as-child variant="outline">
                        <a :href="exportUrl('xlsx')" data-test="export-xlsx"
                            >Excel</a
                        >
                    </Button>
                    <Button as-child variant="outline">
                        <a :href="exportUrl('csv')" data-test="export-csv"
                            >CSV</a
                        >
                    </Button>
                    <Button type="button" data-test="print" @click="print"
                        >Imprimir</Button
                    >
                </template>
            </PageHeader>
            <div v-if="hasCriteria || hasComments" class="flex flex-wrap gap-4">
                <label
                    v-if="hasCriteria"
                    class="flex min-h-11 items-center gap-2 text-sm"
                >
                    <input
                        v-model="withCriteria"
                        type="checkbox"
                        class="size-4"
                        data-test="with-criteria"
                    />
                    Imprimir os critérios de correção
                </label>
                <label
                    v-if="hasComments"
                    class="flex min-h-11 items-center gap-2 text-sm"
                >
                    <input
                        v-model="withComments"
                        type="checkbox"
                        class="size-4"
                        data-test="with-comments"
                    />
                    Incluir os comentários sobre os estudantes
                </label>
            </div>
        </div>

        <PrintableDocument
            orientation="landscape"
            compact
            page-numbers
            :header="`${sheet.unit} · ${sheet.title}`"
            :footer="disclaimer"
            class="space-y-4 overflow-x-auto rounded-lg border border-border bg-card p-3"
        >
            <div>
                <h2 class="text-base font-semibold">
                    Grelha de correção · {{ sheet.title }}
                </h2>
                <p class="text-sm">
                    {{ sheet.unit }} · {{ sheet.class_label }} ·
                    {{ sheet.year_label }} · cotação
                    {{ formatPoints(sheet.total) }} · classificação em
                    {{ formatPoints(sheet.scale) }}
                </p>
                <p class="text-xs text-muted-foreground">
                    B = em branco (zero) · N/A = não aplicável · vazio = por
                    corrigir. {{ disclaimer }}
                </p>
            </div>

            <table
                v-for="(block, blockIndex) in blocks"
                :key="block.start"
                class="w-full border-collapse text-xs"
                :data-test="`print-block-${blockIndex}`"
            >
                <thead>
                    <tr>
                        <th class="border border-border px-1 text-left">
                            Estudante
                        </th>
                        <th
                            v-for="item in block.items"
                            :key="itemName({ ...item, ulid: '' })"
                            class="border border-border px-1"
                        >
                            {{ itemName({ ...item, ulid: '' }) }}
                            <span class="block font-normal"
                                >/ {{ formatPoints(item.max_points) }}</span
                            >
                        </th>
                        <template v-if="blockIndex === blocks.length - 1">
                            <th
                                v-for="group in sheet.groups"
                                :key="group.label"
                                class="border border-border px-1"
                            >
                                {{ group.label }}
                                <span class="block font-normal"
                                    >/
                                    {{ formatPoints(group.max_points) }}</span
                                >
                            </th>
                            <th class="border border-border px-1">Total</th>
                            <th class="border border-border px-1">
                                Classificação pela grelha
                            </th>
                            <th class="border border-border px-1">Estado</th>
                            <th class="border border-border px-1">Na pauta</th>
                        </template>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(student, position) in sheet.students"
                        :key="position"
                        class="break-inside-avoid"
                    >
                        <th
                            class="border border-border px-1 text-left font-normal"
                        >
                            {{ student.number }} {{ student.name }}
                        </th>
                        <td
                            v-for="(_item, column) in block.items"
                            :key="column"
                            class="border border-border px-1 text-right tabular-nums"
                        >
                            {{ cellLabel(student.cells[block.start + column]) }}
                        </td>
                        <template v-if="blockIndex === blocks.length - 1">
                            <td
                                v-for="(subtotal, index) in student.subtotals"
                                :key="index"
                                class="border border-border px-1 text-right tabular-nums"
                            >
                                <template v-if="subtotal"
                                    >{{ shown(subtotal.obtained) }} /
                                    {{ shown(subtotal.applicable) }}</template
                                >
                                <template v-else>—</template>
                            </td>
                            <td
                                class="border border-border px-1 text-right tabular-nums"
                            >
                                <template v-if="student.obtained !== null"
                                    >{{ shown(student.obtained) }} /
                                    {{ shown(student.applicable) }}</template
                                >
                                <template v-else>—</template>
                            </td>
                            <td
                                class="border border-border px-1 text-right font-semibold tabular-nums"
                            >
                                {{ shown(student.value) }}
                            </td>
                            <td class="border border-border px-1">
                                {{ student.status }}
                            </td>
                            <td class="border border-border px-1">
                                <template v-if="student.record_value !== null">
                                    {{ formatPoints(student.record_value) }} ·
                                </template>
                                {{ student.record_status }}
                            </td>
                        </template>
                    </tr>
                </tbody>
            </table>

            <div v-if="withCriteria" data-test="print-criteria">
                <h3 class="text-sm font-semibold">Critérios de correção</h3>
                <dl class="text-xs">
                    <template v-for="item in sheet.items">
                        <template v-if="item.criterion">
                            <dt
                                :key="`t-${itemName({ ...item, ulid: '' })}`"
                                class="font-medium"
                            >
                                {{ itemName({ ...item, ulid: '' }) }}
                            </dt>
                            <dd
                                :key="`d-${itemName({ ...item, ulid: '' })}`"
                                class="mb-1 whitespace-pre-wrap"
                            >
                                {{ item.criterion }}
                            </dd>
                        </template>
                    </template>
                </dl>
            </div>

            <div v-if="withComments" data-test="print-comments">
                <h3 class="text-sm font-semibold">Comentários</h3>
                <dl class="text-xs">
                    <template
                        v-for="(student, position) in sheet.students"
                        :key="position"
                    >
                        <template v-if="student.comment">
                            <dt class="font-medium">
                                {{ student.number }} {{ student.name }}
                            </dt>
                            <dd class="mb-1 whitespace-pre-wrap">
                                {{ student.comment }}
                            </dd>
                        </template>
                    </template>
                </dl>
            </div>
        </PrintableDocument>
    </div>
</template>

<script setup lang="ts">
/** As questões de uma grelha: grupo (opcional), designação e cotação. */
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import SyntheticDataNotice from '@/components/teaching-levels/SyntheticDataNotice.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { cents, formatCents, formatPoints } from '@/lib/higherEducationGrid';

const props = defineProps<{
    unit: { ulid: string; name: string; label: string; year_label: string };
    grid: {
        ulid: string;
        title: string;
        applied_on: string | null;
        revision: number;
    };
    items: {
        ulid: string;
        group: string | null;
        label: string;
        max_points: string;
        has_scores: boolean;
    }[];
    deletable: boolean;
    canEdit: boolean;
    conditionsNotice?: string | null;
}>();

type Row = {
    key: number;
    ulid: string | null;
    group: string;
    label: string;
    max_points: string;
};

const base = `/superior/grelhas/${props.grid.ulid}`;
const unitUrl = `/superior/unidades/${props.unit.ulid}?separador=classificacoes`;
let next = 0;

function row(
    label: string,
    max = '',
    group = '',
    ulid: string | null = null,
): Row {
    return { key: next++, ulid, group, label, max_points: max };
}

const form = useForm({
    revision: props.grid.revision,
    applied_on: props.grid.applied_on ?? '',
    expected_total: '',
    items:
        props.items.length > 0
            ? props.items.map((item) =>
                  row(
                      item.label,
                      formatPoints(item.max_points),
                      item.group ?? '',
                      item.ulid,
                  ),
              )
            : [row('Q1'), row('Q2'), row('Q3')],
});
useUnsavedForm(form, {
    label: 'nas questões da grelha',
    submit: () => save(),
});

const hasScores = computed(
    () =>
        new Set(
            props.items
                .filter((item) => item.has_scores)
                .map((item) => item.ulid),
        ),
);
const total = computed(() =>
    formatCents(
        form.items.reduce((sum, item) => {
            const value = cents(item.max_points.trim() || '0');

            return sum + (Number.isNaN(value) ? 0 : value);
        }, 0),
    ),
);
const errors = computed(() => form.errors as Record<string, string>);

const bulkCount = ref('5');
const bulkPoints = ref('');

function add(): void {
    form.items.push(row(`Q${form.items.length + 1}`));
}

function addMany(): void {
    const count = Math.min(Number.parseInt(bulkCount.value, 10) || 0, 50);

    // As linhas ainda em branco dão lugar às novas.
    form.items = form.items.filter(
        (item) => item.ulid !== null || item.max_points.trim() !== '',
    );

    for (let index = 0; index < count; index++) {
        form.items.push(row(`Q${form.items.length + 1}`, bulkPoints.value));
    }
}

function save(): void {
    form.transform((data) => ({
        ...data,
        applied_on: data.applied_on || null,
        expected_total: data.expected_total || null,
        items: data.items.map(({ ulid, group, label, max_points }) => ({
            ulid,
            group: group || null,
            label,
            max_points,
        })),
    })).put(`${base}/questoes`, { preserveScroll: true });
}

const confirmingDelete = ref(false);

function destroy(): void {
    confirmingDelete.value = false;
    form.defaults();
    router.delete(base);
}
</script>

<template>
    <Head :title="`Questões — ${grid.title}`" />

    <div class="mx-auto w-full max-w-3xl space-y-4 p-4">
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
            <a href="/superior/condicoes" class="text-primary underline"
                >Ver condições</a
            >
        </p>
        <PageHeader
            :title="`Questões · ${grid.title}`"
            :description="`${unit.name} · ${unit.label} · ${unit.year_label}. A cotação total é a que quiser (10, 20, 100, 200…).`"
        />

        <form class="space-y-4" novalidate @submit.prevent="save">
            <div class="grid gap-3 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="applied-on">Data da prova (opcional)</Label>
                    <Input
                        id="applied-on"
                        v-model="form.applied_on"
                        type="date"
                        :disabled="!canEdit"
                    />
                    <InputError :message="errors.applied_on" />
                </div>
                <div class="grid gap-2">
                    <Label for="expected-total"
                        >Cotação total, para conferir (opcional)</Label
                    >
                    <Input
                        id="expected-total"
                        v-model="form.expected_total"
                        inputmode="decimal"
                        :disabled="!canEdit"
                    />
                    <InputError :message="errors.expected_total" />
                </div>
            </div>

            <fieldset class="space-y-2">
                <legend class="text-sm font-semibold">Questões</legend>
                <div
                    class="hidden grid-cols-[1fr_1fr_7rem_2.75rem] gap-2 text-xs text-muted-foreground sm:grid"
                    aria-hidden="true"
                >
                    <span>Grupo (opcional)</span><span>Questão</span
                    ><span>Cotação</span><span></span>
                </div>
                <div
                    v-for="(item, index) in form.items"
                    :key="item.key"
                    class="grid grid-cols-[1fr_1fr_5rem_2.75rem] items-start gap-2 sm:grid-cols-[1fr_1fr_7rem_2.75rem]"
                >
                    <Input
                        v-model="item.group"
                        maxlength="60"
                        :aria-label="`Grupo da questão ${index + 1}`"
                        placeholder="Grupo"
                        :disabled="!canEdit"
                    />
                    <div class="grid gap-1">
                        <Input
                            v-model="item.label"
                            maxlength="60"
                            :aria-label="`Designação da questão ${index + 1}`"
                            :data-test="`item-label-${index}`"
                            :disabled="!canEdit"
                        />
                        <InputError :message="errors[`items.${index}.label`]" />
                    </div>
                    <div class="grid gap-1">
                        <Input
                            v-model="item.max_points"
                            inputmode="decimal"
                            :aria-label="`Cotação da questão ${index + 1}`"
                            :data-test="`item-max-${index}`"
                            :disabled="!canEdit"
                        />
                        <InputError
                            :message="errors[`items.${index}.max_points`]"
                        />
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="`Remover a questão ${item.label || index + 1}`"
                        :disabled="
                            !canEdit ||
                            form.items.length === 1 ||
                            (item.ulid !== null && hasScores.has(item.ulid))
                        "
                        @click="form.items.splice(index, 1)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>
                <InputError :message="errors.items ?? errors.conditions" />
                <p class="text-sm font-semibold" data-test="items-total">
                    Total: {{ total }} pontos
                </p>
            </fieldset>

            <div v-if="canEdit" class="flex flex-wrap items-end gap-2">
                <Button
                    type="button"
                    variant="outline"
                    data-test="add-item"
                    @click="add"
                    >Adicionar questão</Button
                >
                <div class="flex items-end gap-1">
                    <div class="grid gap-1">
                        <Label for="bulk-count" class="text-xs">Quantas</Label>
                        <Input
                            id="bulk-count"
                            v-model="bulkCount"
                            inputmode="numeric"
                            class="w-16"
                        />
                    </div>
                    <div class="grid gap-1">
                        <Label for="bulk-points" class="text-xs"
                            >Cotação de cada</Label
                        >
                        <Input
                            id="bulk-points"
                            v-model="bulkPoints"
                            inputmode="decimal"
                            class="w-24"
                        />
                    </div>
                    <Button type="button" variant="outline" @click="addMany"
                        >Juntar várias</Button
                    >
                </div>
            </div>

            <div v-if="canEdit" class="flex flex-wrap items-center gap-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="save-items"
                    >Guardar e corrigir</Button
                >
                <Button as-child variant="ghost">
                    <Link :href="props.items.length > 0 ? base : unitUrl"
                        >Cancelar</Link
                    >
                </Button>
                <Button
                    v-if="deletable"
                    type="button"
                    variant="destructive-soft"
                    class="ml-auto"
                    @click="confirmingDelete = true"
                    >Eliminar grelha</Button
                >
            </div>
        </form>

        <Dialog v-model:open="confirmingDelete">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Eliminar a grelha?</DialogTitle>
                    <DialogDescription>
                        Ainda não há correção lançada. As questões são apagadas;
                        a prova e a pauta não mudam.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" @click="confirmingDelete = false"
                        >Cancelar</Button
                    >
                    <Button variant="destructive" @click="destroy"
                        >Eliminar</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

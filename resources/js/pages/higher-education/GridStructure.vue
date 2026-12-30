<script setup lang="ts">
/**
 * As questões de uma grelha: grupo (opcional), designação, cotação e, se quiser, o critério. Numa
 * grelha nova podem copiar-se as de outra, sem pontuações nem estudantes.
 */
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { MoreVertical, Trash2 } from '@lucide/vue';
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
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useHigherEducationConditionsLink } from '@/composables/useHigherEducationConditionsLink';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import {
    cents,
    formatCents,
    formatPoints,
    groupTotals,
    isPart,
    splitIntoParts,
} from '@/lib/higherEducationGrid';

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
        criterion: string | null;
        has_scores: boolean;
    }[];
    sources?: {
        ulid: string;
        title: string;
        items: {
            group: string | null;
            label: string;
            max_points: string;
            criterion: string | null;
        }[];
    }[];
    deletable: boolean;
    canEdit: boolean;
    conditionsNotice?: string | null;
}>();

// Sem 2FA, o aviso do portão leva a Configurações › Segurança; senão, às condições.
const conditionsLink = useHigherEducationConditionsLink();

type Row = {
    key: number;
    ulid: string | null;
    group: string;
    label: string;
    max_points: string;
    criterion: string;
    showCriterion: boolean;
};

const base = `/superior/grelhas/${props.grid.ulid}`;
const unitUrl = `/superior/unidades/${props.unit.ulid}?separador=classificacoes`;
let next = 0;

function row(
    label: string,
    max = '',
    group = '',
    ulid: string | null = null,
    criterion = '',
): Row {
    return {
        key: next++,
        ulid,
        group,
        label,
        max_points: max,
        criterion,
        showCriterion: criterion !== '',
    };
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
                      item.criterion ?? '',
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

const subtotals = computed(() => groupTotals(form.items));

function split(index: number): void {
    form.items = splitIntoParts(
        form.items,
        index,
        (label, max, group, criterion) =>
            row(label, max, group, null, criterion),
    );
}

const source = ref('');
/** As linhas do docente que ficaram na cópia: o aviso conta as que ainda não têm cotação. */
const keptRows = ref<number[]>([]);
const notice = computed(() => {
    const incomplete = form.items.filter(
        (item) =>
            keptRows.value.includes(item.key) && item.max_points.trim() === '',
    ).length;

    if (incomplete === 0) {
        return null;
    }

    return `Mantivemos ${incomplete} ${incomplete === 1 ? 'linha sua sem cotação: preencha-a ou remova-a' : 'linhas suas sem cotação: preencha-as ou remova-as'} antes de guardar.`;
});

/** Entram depois do que já foi escrito; as linhas de exemplo ainda em branco saem. Nada se grava aqui. */
function copyFrom(): void {
    const chosen = props.sources?.find((other) => other.ulid === source.value);

    if (!chosen) {
        return;
    }

    // Só saem as linhas de exemplo por preencher: o que o docente escreveu fica, mesmo sem cotação.
    const kept = form.items.filter(
        (item) =>
            item.ulid !== null ||
            item.max_points.trim() !== '' ||
            item.criterion.trim() !== '' ||
            item.group.trim() !== '' ||
            !/^(Q\d+)?$/.test(item.label.trim()),
    );
    keptRows.value = kept.map((item) => item.key);
    form.items = [
        ...kept,
        ...chosen.items.map((item) =>
            row(
                item.label,
                formatPoints(item.max_points),
                item.group ?? '',
                null,
                item.criterion ?? '',
            ),
        ),
    ];
    source.value = '';
}

function save(): void {
    form.transform((data) => ({
        ...data,
        applied_on: data.applied_on || null,
        expected_total: data.expected_total || null,
        items: data.items.map(
            ({ ulid, group, label, max_points, criterion }) => ({
                ulid,
                group: group || null,
                label,
                max_points,
                criterion: criterion.trim() || null,
            }),
        ),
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

            <div
                v-if="canEdit && sources && sources.length > 0"
                class="flex flex-wrap items-end gap-2 rounded-lg border border-border p-3"
                data-test="copy-structure"
            >
                <div class="grid min-w-0 flex-1 gap-1">
                    <Label for="copy-source"
                        >Partir de uma grelha que já fez (opcional)</Label
                    >
                    <select
                        id="copy-source"
                        v-model="source"
                        class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm pointer-coarse:h-11"
                        data-test="copy-source"
                    >
                        <option value="">Escolher…</option>
                        <option
                            v-for="other in sources"
                            :key="other.ulid"
                            :value="other.ulid"
                        >
                            {{ other.title }}
                        </option>
                    </select>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="source === ''"
                    data-test="copy-apply"
                    @click="copyFrom"
                    >Copiar questões</Button
                >
                <p class="w-full text-xs text-muted-foreground">
                    Copia questões, cotações e critérios. Não copia pontuações
                    nem estudantes, e nada fica guardado até guardar.
                </p>
            </div>

            <p
                v-if="notice"
                class="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
                role="status"
                data-test="copy-notice"
            >
                {{ notice }}
            </p>

            <fieldset class="space-y-2">
                <legend class="text-sm font-semibold">Questões</legend>
                <p class="text-xs text-muted-foreground">
                    Num trabalho ou numa apresentação, cada linha é um critério.
                </p>
                <div
                    class="hidden grid-cols-[1fr_1fr_7rem_2.75rem_2.75rem] gap-2 text-xs text-muted-foreground sm:grid"
                    aria-hidden="true"
                >
                    <span>Grupo (opcional)</span><span>Questão</span
                    ><span>Cotação</span><span></span><span></span>
                </div>
                <div
                    v-for="(item, index) in form.items"
                    :key="item.key"
                    class="grid grid-cols-[1fr_4rem_2.75rem_2.75rem] items-start gap-2 border-b border-border pb-2 sm:grid-cols-[1fr_1fr_7rem_2.75rem_2.75rem] sm:border-b-0 sm:pb-0"
                >
                    <Input
                        v-model="item.group"
                        maxlength="60"
                        :aria-label="`Grupo da questão ${index + 1}`"
                        placeholder="Grupo"
                        class="col-span-full sm:col-span-1"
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
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :aria-label="`Mais opções da questão ${item.label || index + 1}`"
                                :data-test="`item-menu-${index}`"
                                :disabled="!canEdit"
                            >
                                <MoreVertical class="size-4" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem
                                :data-test="`toggle-criterion-${index}`"
                                @select="
                                    item.showCriterion = !item.showCriterion
                                "
                            >
                                {{
                                    item.showCriterion
                                        ? 'Fechar o critério'
                                        : item.criterion !== ''
                                          ? 'Ver o critério de correção'
                                          : 'Juntar critério de correção'
                                }}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="isPart(item.label)"
                                :data-test="`split-${index}`"
                                @select="split(index)"
                            >
                                Juntar alínea
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-else-if="
                                    !(
                                        item.ulid !== null &&
                                        hasScores.has(item.ulid)
                                    )
                                "
                                :data-test="`split-${index}`"
                                @select="split(index)"
                            >
                                Dividir em alíneas
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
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
                    <div
                        v-if="item.showCriterion"
                        class="col-span-full grid gap-1"
                    >
                        <Textarea
                            v-model="item.criterion"
                            rows="3"
                            maxlength="10000"
                            :aria-label="`Critério de correção da questão ${item.label || index + 1}`"
                            :data-test="`item-criterion-${index}`"
                            :readonly="!canEdit"
                        />
                        <InputError
                            :message="errors[`items.${index}.criterion`]"
                        />
                    </div>
                </div>
                <InputError :message="errors.items ?? errors.conditions" />
                <p class="text-sm font-semibold" data-test="items-total">
                    Total: {{ total }} pontos
                </p>
                <p
                    v-if="subtotals.length > 0"
                    class="text-xs text-muted-foreground"
                    data-test="group-totals"
                >
                    <template
                        v-for="(subtotal, position) in subtotals"
                        :key="subtotal.group"
                        ><template v-if="position > 0"> · </template
                        >{{ subtotal.group }}: {{ subtotal.total }}</template
                    >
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

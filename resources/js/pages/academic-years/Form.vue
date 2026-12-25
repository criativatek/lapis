<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Option = { value: string; label: string };

type Period = {
    // Present for a period loaded from an existing year — its identity across
    // saves. Absent for a period added client-side via addPeriod(): the
    // backend then knows this is a brand-new period, never one being renamed.
    ulid?: string;
    label: string;
    kind: string;
    sequence: number;
    starts_on: string;
    ends_on: string;
};

/**
 * O QUE ESTE FORMULÁRIO GRAVA: a etiqueta, o estado, as datas do ano e os seus
 * períodos de avaliação — e nada mais.
 *
 * AS EXCEÇÕES LETIVAS SAÍRAM DAQUI. Durante a Fase 5.4 estiveram neste mesmo
 * `useForm`, e o «Guardar ano letivo» lá em baixo gravava-as com os períodos.
 * Não voltam: cada feriado e cada interrupção tem agora os seus próprios botões
 * de «Editar», «Guardar» e «Eliminar», em ExceptionsManager.vue, e cada um faz
 * um pedido a sério. O que este botão diz que faz e o que ele faz voltaram a ser
 * a mesma coisa.
 *
 * OS PERÍODOS FICARAM, e é deliberado: são dois ou três, nascem com o ano, e a
 * ordem de cada um é uma propriedade do conjunto — mudar um de sequência mexe
 * nos outros. Isso é uma gravação em bloco, e continua a ser uma.
 */
export type YearData = {
    label: string;
    starts_on: string;
    ends_on: string;
    status: string;
    country_code: string;
    region_code: string | null;
    periods: Period[];
};

const props = defineProps<{
    statuses: Option[];
    periodKinds: Option[];
    initial?: YearData;
    submitUrl: string;
    method: 'post' | 'put';
}>();

const form = useForm<YearData>(
    props.initial ?? {
        label: '',
        starts_on: '',
        ends_on: '',
        status: 'draft',
        country_code: 'PT',
        region_code: null,
        periods: [
            {
                label: '1.º Semestre',
                kind: 'semester',
                sequence: 1,
                starts_on: '',
                ends_on: '',
            },
            {
                label: '2.º Semestre',
                kind: 'semester',
                sequence: 2,
                starts_on: '',
                ends_on: '',
            },
        ],
    },
);

function addPeriod(): void {
    form.periods.push({
        label: '',
        kind: 'semester',
        sequence: form.periods.length + 1,
        starts_on: '',
        ends_on: '',
    });
}

function removePeriod(index: number): void {
    form.periods.splice(index, 1);
}

// Period errors arrive under dot-keys (periods.0.starts_on) that the typed
// error map does not know about, so read them through a string index.
function periodError(index: number, field: string): string | undefined {
    return (form.errors as Record<string, string>)[`periods.${index}.${field}`];
}

function kindLabel(value: string): string {
    return props.periodKinds.find((kind) => kind.value === value)?.label ?? value;
}

function submit(): void {
    form.submit(props.method, props.submitUrl, { preserveScroll: true });
}
</script>

<template>
    <form class="space-y-8" @submit.prevent="submit">
        <section class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="label">Designação</Label>
                    <Input
                        id="label"
                        v-model="form.label"
                        placeholder="Ex.: 2026/2027"
                    />
                    <InputError :message="form.errors.label" />
                </div>
                <div class="grid gap-2">
                    <Label for="status">Estado</Label>
                    <select
                        id="status"
                        v-model="form.status"
                        class="min-h-11 rounded-md border border-input bg-transparent px-3 text-sm sm:min-h-9"
                    >
                        <option
                            v-for="status in statuses"
                            :key="status.value"
                            :value="status.value"
                        >
                            {{ status.label }}
                        </option>
                    </select>
                    <InputError :message="form.errors.status" />
                </div>
                <div class="grid gap-2">
                    <Label for="starts_on">Início</Label>
                    <Input
                        id="starts_on"
                        v-model="form.starts_on"
                        type="date"
                    />
                    <InputError :message="form.errors.starts_on" />
                </div>
                <div class="grid gap-2">
                    <Label for="ends_on">Fim</Label>
                    <Input id="ends_on" v-model="form.ends_on" type="date" />
                    <InputError :message="form.errors.ends_on" />
                </div>
            </div>
        </section>

        <section class="space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-semibold">Períodos de avaliação</h2>
                    <p class="text-sm text-muted-foreground">
                        Semestres, trimestres ou outra divisão. Cada período tem
                        de estar dentro do ano.
                    </p>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="min-h-11 shrink-0 sm:min-h-9"
                    @click="addPeriod"
                >
                    <Plus class="size-4" /> Adicionar período
                </Button>
            </div>
            <InputError :message="form.errors.periods" />

            <!-- Cada período pede o que o professor sabe de cor (nome e datas). O tipo
                 e a ordem já vêm preenchidos e abrem-se a pedido. -->
            <div
                v-for="(period, index) in form.periods"
                :key="index"
                class="grid items-end gap-3 rounded-lg border border-border p-4 sm:grid-cols-[1fr_1fr_1fr_auto]"
                data-test="period-row"
            >
                <div class="grid gap-1.5">
                    <Label :for="`period-label-${index}`" class="text-xs"
                        >Designação</Label
                    >
                    <Input
                        :id="`period-label-${index}`"
                        v-model="period.label"
                        placeholder="Ex.: 1.º Semestre"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label :for="`period-start-${index}`" class="text-xs"
                        >Início</Label
                    >
                    <Input
                        :id="`period-start-${index}`"
                        v-model="period.starts_on"
                        type="date"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label :for="`period-end-${index}`" class="text-xs"
                        >Fim</Label
                    >
                    <Input
                        :id="`period-end-${index}`"
                        v-model="period.ends_on"
                        type="date"
                    />
                </div>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="size-11 sm:size-9"
                    :disabled="form.periods.length <= 1"
                    aria-label="Remover período"
                    @click="removePeriod(index)"
                >
                    <Trash2 class="size-4" />
                </Button>
                <InputError
                    v-for="field in ['label', 'starts_on', 'ends_on']"
                    :key="field"
                    class="sm:col-span-4"
                    :message="periodError(index, field)"
                />
                <!-- Um erro no tipo ou na ordem abre o grupo: nunca fica escondido. A ordem
                     repetida chega na chave `periods`, por isso abre todos os grupos. -->
                <details
                    class="sm:col-span-4"
                    :open="Boolean(form.errors.periods || periodError(index, 'kind') || periodError(index, 'sequence')) || undefined"
                    data-test="period-more"
                >
                    <summary class="cursor-pointer py-3 text-sm text-muted-foreground sm:py-2">
                        Tipo e ordem: {{ kindLabel(period.kind) }}, {{ period.sequence }}.º
                    </summary>
                    <div class="grid gap-3 pt-1 sm:grid-cols-[1fr_6rem]">
                        <div class="grid gap-1.5">
                            <Label :for="`period-kind-${index}`" class="text-xs"
                                >Tipo</Label
                            >
                            <select
                                :id="`period-kind-${index}`"
                                v-model="period.kind"
                                class="min-h-11 rounded-md border border-input bg-transparent px-3 text-sm sm:min-h-9"
                            >
                                <option
                                    v-for="kind in periodKinds"
                                    :key="kind.value"
                                    :value="kind.value"
                                >
                                    {{ kind.label }}
                                </option>
                            </select>
                            <InputError :message="periodError(index, 'kind')" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label :for="`period-seq-${index}`" class="text-xs"
                                >Ordem</Label
                            >
                            <Input
                                :id="`period-seq-${index}`"
                                v-model.number="period.sequence"
                                type="number"
                                min="1"
                            />
                            <InputError :message="periodError(index, 'sequence')" />
                        </div>
                    </div>
                </details>
            </div>
        </section>

        <div class="flex items-center gap-3">
            <Button type="submit" class="min-h-11 sm:min-h-9" :disabled="form.processing"
                >Guardar ano letivo</Button
            >
        </div>
    </form>
</template>

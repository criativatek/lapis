<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { TriangleAlert } from '@lucide/vue';
import { computed, reactive } from 'vue';
import type { ImpactRow } from '@/components/classes/ProposalImpactTable.vue';
import ProposalImpactTable from '@/components/classes/ProposalImpactTable.vue';
import Heading from '@/components/Heading.vue';

/** Removido da versão atual (só os de origem), novo (nenhum elemento o usa ainda) ou inalterado (já em uso). */
type DomainStatus = 'new' | 'removed' | 'changed' | 'unchanged';

type Source = {
    id: number;
    ulid: string;
    name: string;
    subject: string | null;
    last_version_number: number | null;
    note: string | null;
    status: DomainStatus;
    element_count: number;
    item_count: number;
    has_scores: boolean;
    suggested_target_id: number | null;
};
type Target = { id: number; ulid: string; name: string; status: DomainStatus };
type Preview = {
    periods: string[];
    unit_count?: number;
    rows: ImpactRow[];
    affected_enrollment_count: number;
    recalculated_result_count: number;
    kept_result_count: number;
    mapped_count: number;
    kept_outside_count: number;
};

const props = defineProps<{
    schoolClass: { ulid: string; label: string; subject: string };
    profileName: string | null;
    profileVersionNumber: number | null;
    state: { sources: Source[]; targets: Target[]; has_profile: boolean };
    /** O que o professor escolheu quando pediu o impacto (domínio de origem => domínio de destino ou vazio). */
    chosen?: Record<string, string | null> | null;
    preview: Preview | null;
}>();

const statusLabels: Record<DomainStatus, string> = { new: 'novo', removed: 'removido', changed: 'alterado', unchanged: 'inalterado' };

const targetUlidById = computed(() => new Map(props.state.targets.map((target) => [target.id, target.ulid])));

// A sugestão por nome igual é só o ponto de partida: o professor confirma ou muda.
const choices = reactive<Record<string, string>>(
    Object.fromEntries(
        props.state.sources.map((source) => [
            source.ulid,
            props.chosen?.[source.ulid] ?? (props.chosen ? '' : (targetUlidById.value.get(source.suggested_target_id ?? -1) ?? '')),
        ]),
    ),
);

const form = useForm({ mapping: {} as Record<string, string>, reason: '' });

function normalised(map: Record<string, string | null | undefined>): string {
    return JSON.stringify(Object.keys(map).sort().map((key) => [key, map[key] ?? '']));
}

// O impacto mostrado só vale para o que está escolhido agora: mudar uma escolha
// invalida-o e obriga a vê-lo outra vez antes de confirmar.
const previewIsCurrent = computed(() => props.preview !== null && props.chosen != null && normalised(props.chosen) === normalised(choices));
const anyMapped = computed(() => Object.values(choices).some((value) => value !== ''));

function showImpact(): void {
    router.get(
        `/classes/${props.schoolClass.ulid}/domain-reassociation`,
        { map: { ...choices } },
        { preserveScroll: true, preserveState: true, only: ['preview', 'chosen'] },
    );
}

function submit(): void {
    form.mapping = { ...choices };
    form.post(`/classes/${props.schoolClass.ulid}/domain-reassociation`);
}

function counted(count: number, one: string, many: string): string {
    return `${count} ${count === 1 ? one : many}`;
}
</script>

<template>
    <Head :title="`Associar elementos aos domínios — ${schoolClass.label}`" />

    <div class="space-y-4 p-4">
        <div>
            <Heading :title="`Associar elementos aos domínios — ${schoolClass.label}`" :description="schoolClass.subject" />
            <Link :href="`/classes/${schoolClass.ulid}`" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline">← Voltar à turma</Link>
        </div>

        <p v-if="!state.has_profile" class="rounded-lg border border-border p-4 text-sm text-muted-foreground" data-testid="no-profile">
            Esta turma não tem um perfil de avaliação: não há domínios a que associar os elementos.
        </p>

        <p v-else-if="state.sources.length === 0" class="rounded-lg border border-border p-4 text-sm text-muted-foreground" data-testid="nothing-to-do">
            Todos os elementos de avaliação desta turma já estão associados a domínios do perfil atual
            ({{ profileName }}, versão {{ profileVersionNumber }}).
        </p>

        <template v-else>
            <p class="text-sm text-muted-foreground">
                Perfil atual da turma: <span class="font-medium text-foreground">{{ profileName }}</span>, versão {{ profileVersionNumber }}.
                Os domínios abaixo foram <strong>removidos</strong> da versão atual: as perguntas dos elementos continuam associadas a eles, mas fora do cálculo do período.
                Diga a que domínio atual passa cada um.
            </p>

            <div class="overflow-x-auto rounded-lg border border-border">
                <table class="w-full text-sm" data-testid="sources-table">
                    <caption class="sr-only">
                        Domínios fora do cálculo do período e o domínio do perfil atual a que passam
                    </caption>
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="px-3 py-2 font-medium">Domínio fora do cálculo do período</th>
                            <th class="px-3 py-2 font-medium">Elementos e perguntas</th>
                            <th class="px-3 py-2 font-medium">Domínio do perfil atual</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr v-for="source in state.sources" :key="source.ulid" :data-testid="`source-${source.ulid}`">
                            <td class="px-3 py-2 align-top">
                                <span class="font-medium">{{ source.name }}</span>
                                <span class="ml-2 text-xs font-semibold text-sky-800 dark:text-sky-300" :data-status="source.status">{{ statusLabels[source.status] }}</span>
                                <span class="block text-xs text-muted-foreground">
                                    {{ source.subject ?? '—' }}<template v-if="source.note"> · {{ source.note }}</template>
                                </span>
                            </td>
                            <td class="px-3 py-2 align-top text-muted-foreground">
                                {{ counted(source.element_count, 'elemento', 'elementos') }} · {{ counted(source.item_count, 'pergunta', 'perguntas') }}
                                <span v-if="source.has_scores" class="block text-xs">com pontuações lançadas</span>
                            </td>
                            <td class="px-3 py-2 align-top">
                                <label class="sr-only" :for="`target-${source.ulid}`">Domínio de destino para {{ source.name }}</label>
                                <select
                                    :id="`target-${source.ulid}`"
                                    v-model="choices[source.ulid]"
                                    class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2 sm:min-h-0"
                                >
                                    <option value="">Manter fora do cálculo do período</option>
                                    <option v-for="target in state.targets" :key="target.ulid" :value="target.ulid">
                                        {{ target.name }} ({{ statusLabels[target.status] }})
                                    </option>
                                </select>
                                <span v-if="source.suggested_target_id !== null" class="mt-1 block text-xs text-muted-foreground">Sugestão: o domínio com o mesmo nome.</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    class="min-h-11 rounded-md border border-border px-4 py-3 text-sm font-medium hover:bg-muted/40 disabled:opacity-50 sm:min-h-0"
                    :disabled="!anyMapped"
                    data-testid="show-impact"
                    @click="showImpact"
                >
                    Ver impacto
                </button>
                <span v-if="!anyMapped" class="text-xs text-muted-foreground">Escolha pelo menos um domínio de destino para ver o impacto.</span>
            </div>

            <section v-if="preview && previewIsCurrent" class="space-y-3" aria-labelledby="reassociation-impact" data-testid="impact">
                <h2 id="reassociation-impact" class="font-semibold">Impacto nas propostas</h2>
                <p class="text-sm text-muted-foreground">
                    {{ counted(preview.affected_enrollment_count, 'aluno com a proposta alterada', 'alunos com a proposta alterada') }} ·
                    {{ counted(preview.recalculated_result_count, 'proposta recalculada', 'propostas recalculadas') }} ·
                    {{ counted(preview.kept_result_count, 'decisão mantida', 'decisões mantidas') }}
                </p>

                <p class="flex items-start gap-2 rounded-md border border-sky-300 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200">
                    <TriangleAlert class="mt-0.5 size-4 shrink-0" />
                    Só as propostas em aberto são recalculadas. As decisões confirmadas ou publicadas e os momentos guardados não mudam, e as
                    pontuações e cotações também não. O estado anterior das associações fica registado.
                </p>

                <ProposalImpactTable :periods="preview.periods" :unit-count="preview.unit_count" :rows="preview.rows" />

                <form class="space-y-3 rounded-lg border border-border p-4" @submit.prevent="submit">
                    <label class="block text-sm">
                        <span class="mb-1 block font-medium">Motivo (obrigatório)</span>
                        <input
                            v-model="form.reason"
                            type="text"
                            maxlength="500"
                            class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2"
                            placeholder="Ex.: a turma passou para o perfil de Francês e os elementos mantêm-se"
                            :aria-describedby="form.errors.reason ? 'reassociation-reason-error' : undefined"
                        />
                    </label>
                    <p v-if="form.errors.reason" id="reassociation-reason-error" class="text-xs text-red-600">{{ form.errors.reason }}</p>
                    <p v-if="form.errors.mapping" class="text-xs text-red-600">{{ form.errors.mapping }}</p>
                    <div class="flex gap-2">
                        <Link :href="`/classes/${schoolClass.ulid}`" class="inline-flex min-h-11 items-center rounded-md border border-border px-4 py-3 text-sm hover:bg-muted/40">
                            Cancelar
                        </Link>
                        <button
                            type="submit"
                            class="min-h-11 rounded-md bg-primary px-4 py-3 text-sm font-medium text-primary-foreground hover:opacity-90 disabled:opacity-50"
                            :disabled="form.processing"
                        >
                            Confirmar
                        </button>
                    </div>
                </form>
            </section>
            <p v-else-if="preview" class="text-sm text-muted-foreground" data-testid="impact-stale">
                A escolha mudou desde que o impacto foi calculado: volte a carregar em «Ver impacto» antes de confirmar.
            </p>
        </template>
    </div>
</template>

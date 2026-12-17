<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed, ref, useId, watch } from 'vue';
import { useClassAccess } from '@/composables/useClassAccess';
import { percent } from '@/lib/assessmentComparison';
import { countOf } from '@/lib/classStrengths';
import type { StrengthsPoint, StrengthsRow } from '@/lib/classStrengths';
import { strategyHref, studentsMatching } from '@/lib/studentReading';
import type { CriterionCode, ReadingCriterion, ReadingStudent, StudentReading } from '@/lib/studentReading';

/**
 * «Selecionar alunos» (E17): os alunos de um momento e de um domínio, para os levar a uma estratégia.
 *
 * RECOLHIDA POR DEFEITO: quem vem só ler a análise não encontra nada de diferente. O critério
 * pré-marca a lista e o professor altera-a como quiser; um aluno sem valor aparece como «sem dados»,
 * nunca como zero. Sem linha entre positivo e negativo na escala do momento, só a escolha é livre.
 */

const props = defineProps<{
    classUlid: string;
    reading: StudentReading;
    points: StrengthsPoint[];
    domains: StrengthsRow[];
}>();

const emit = defineEmits<{ selectMoment: [momentKey: string]; selectDomain: [ulid: string | null] }>();

const { canUpdate } = useClassAccess();
const page = usePage();
const mayCreate = computed(() => canUpdate.value && ((page.props.modules as string[] | undefined)?.includes('interventions') ?? true));

const open = ref(false);
const panelId = useId();

const criterion = ref<CriterionCode>('free_selection');
const selected = ref<string[]>([]);

const inClass = computed(() => props.reading.students.filter((student) => student.in_class));
const withValue = computed(() => inClass.value.filter((student) => student.has_value).length);
const lineKnown = computed(() => props.reading.negative_line.known);

const criteria = computed<ReadingCriterion[]>(() => Object.values(props.reading.criteria));
/** Sem linha entre positivo e negativo não se enunciam critérios que dependem dela: só o motivo, uma vez. */
const offered = computed(() => criteria.value.filter((item) => item.eligible || lineKnown.value));
const withoutLineReason = computed(() =>
    lineKnown.value ? null : (criteria.value.find((item) => !item.eligible)?.reason ?? null),
);

function apply(code: CriterionCode): void {
    criterion.value = code;

    // A escolha livre parte do que já está marcado; os outros critérios refazem a lista.
    if (code !== 'free_selection') {
        selected.value = studentsMatching(code, props.reading.students);
    }
}

// Outro momento ou outro domínio: a lista do critério refaz-se; a escolha livre mantém-se.
watch(
    () => `${props.reading.point.key}|${props.reading.domain?.ulid ?? ''}`,
    () => {
        if (!props.reading.criteria[criterion.value]?.eligible) {
            criterion.value = 'free_selection';
            selected.value = [];
        } else {
            apply(criterion.value);
        }
    },
);

const chosen = computed(() => inClass.value.filter((student) => selected.value.includes(student.enrollment_ulid)).map((student) => student.enrollment_ulid));
const href = computed(() => strategyHref(props.classUlid, props.reading, criterion.value, chosen.value));

function valueText(student: ReadingStudent): string {
    if (!student.has_value) {
        return 'sem dados';
    }

    return `${percent(student.value)}${student.band_label ? ` · ${student.band_label}` : ''}`;
}

function chooseDomain(event: Event): void {
    const value = (event.target as HTMLSelectElement).value;

    emit('selectDomain', value === '' ? null : value);
}

function chooseMoment(event: Event): void {
    emit('selectMoment', (event.target as HTMLSelectElement).value);
}
</script>

<template>
    <section class="rounded-lg border border-border" data-test="student-selection">
        <button
            type="button"
            class="flex min-h-11 w-full items-center justify-between gap-3 rounded-lg px-4 py-3 text-left hover:bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :aria-expanded="open"
            :aria-controls="panelId"
            data-test="student-selection-toggle"
            @click="open = !open"
        >
            <span>
                <span class="block text-sm font-semibold">Selecionar alunos</span>
                <span class="block text-xs text-muted-foreground">Escolher alunos deste momento para criar uma estratégia.</span>
            </span>
            <ChevronDown class="size-4 shrink-0 text-muted-foreground transition-transform" :class="open ? 'rotate-180' : ''" aria-hidden="true" />
        </button>

        <div v-if="open" :id="panelId" class="space-y-4 border-t border-border p-4 text-sm">
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="block space-y-1">
                    <span class="font-medium">Momento</span>
                    <select :value="reading.point.key" class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2" data-test="selection-moment" @change="chooseMoment">
                        <option v-for="point in points" :key="point.key" :value="point.key">{{ point.label }} — {{ point.basis.kind === 'frozen' ? point.basis.label : 'hoje' }}</option>
                    </select>
                </label>
                <label class="block space-y-1">
                    <span class="font-medium">Domínio</span>
                    <select :value="reading.domain?.ulid ?? ''" class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-2" data-test="selection-domain" @change="chooseDomain">
                        <option value="">Resultado global</option>
                        <option v-for="domain in domains" :key="domain.ulid ?? ''" :value="domain.ulid">{{ domain.name }}</option>
                    </select>
                </label>
            </div>

            <p v-if="reading.state !== 'ready'" class="text-muted-foreground" data-test="selection-unavailable">{{ reading.reason }}</p>

            <template v-else>
                <fieldset class="space-y-1">
                    <legend class="mb-1 font-medium">Critério</legend>
                    <label v-for="item in offered" :key="item.code" class="flex min-h-11 items-center gap-2" :class="item.eligible ? '' : 'text-muted-foreground'" :data-test="`criterion-${item.code}`">
                        <input type="radio" name="selection-criterion" :value="item.code" :checked="criterion === item.code" :disabled="!item.eligible" @change="apply(item.code)" />
                        <span>
                            {{ item.label }}
                            <span v-if="!item.eligible && item.reason" class="block text-xs">{{ item.reason }}</span>
                        </span>
                    </label>
                    <p v-if="withoutLineReason" class="text-xs text-muted-foreground" data-test="selection-no-line">{{ withoutLineReason }}</p>
                </fieldset>

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p data-test="selection-count" aria-live="polite">
                        <span class="font-semibold">{{ countOf(chosen.length, inClass.length) }}</span> na seleção
                        <span class="text-muted-foreground">· {{ countOf(withValue, inClass.length) }} com resultado</span>
                    </p>
                    <button v-if="selected.length > 0" type="button" class="inline-flex min-h-11 items-center text-xs text-muted-foreground hover:underline" data-test="selection-clear" @click="selected = []">Limpar seleção</button>
                </div>

                <ul class="max-h-96 divide-y divide-border overflow-y-auto rounded-md border border-border">
                    <li v-for="student in reading.students" :key="student.enrollment_ulid" data-test="selection-student">
                        <label class="flex min-h-11 items-center gap-3 px-3 py-1.5" :class="student.in_class ? 'cursor-pointer hover:bg-muted/40' : 'text-muted-foreground'">
                            <input v-model="selected" type="checkbox" :value="student.enrollment_ulid" :disabled="!student.in_class" class="rounded border-border" />
                            <span class="w-6 shrink-0 text-right text-xs text-muted-foreground tabular-nums">{{ student.class_number ?? '' }}</span>
                            <span class="min-w-0 flex-1">
                                {{ student.name }}
                                <span v-if="!student.in_class" class="text-xs">(já não está na turma)</span>
                            </span>
                            <span class="shrink-0 text-right text-xs tabular-nums" :class="student.has_value ? '' : 'text-muted-foreground'">{{ valueText(student) }}</span>
                        </label>
                    </li>
                </ul>

                <div v-if="mayCreate" class="flex justify-end">
                    <Link
                        v-if="chosen.length > 0"
                        :href="href"
                        class="inline-flex min-h-11 items-center justify-center rounded-md bg-primary px-4 py-2 font-medium text-primary-foreground hover:opacity-90"
                        data-test="selection-create"
                        >Criar estratégia para estes alunos</Link
                    >
                    <button v-else type="button" disabled class="min-h-11 rounded-md bg-primary px-4 py-2 font-medium text-primary-foreground opacity-50" data-test="selection-create-disabled">
                        Criar estratégia para estes alunos
                    </button>
                </div>
            </template>
        </div>
    </section>
</template>

<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { synthesisDate } from '@/lib/syntheses';
import type { SynthesisChoices, SynthesisPreset, SynthesisStudentOption } from '@/lib/syntheses';

/**
 * «Preparar síntese» (E13, contributo 1, decisão 1): escolher o aluno (fixo quando se
 * parte da página dele) e o intervalo — um atalho (período em curso, últimos 30 dias, ano
 * letivo) ou duas datas. O servidor junta só o que quem prepara pode ler e devolve um
 * RASCUNHO para rever; nada se finaliza aqui. Sem IA.
 *
 * Abre no lugar (sem janela por cima): no telemóvel a 375 px cabe numa coluna, com alvos
 * de 44 px. O servidor valida tudo de novo — o intervalo termina, no máximo, hoje.
 */
const props = defineProps<{
    presets: SynthesisPreset[];
    /** O aluno da página; sem ele, escolhe-se da lista. */
    studentUlid?: string | null;
    students?: SynthesisStudentOption[];
}>();

const open = ref(false);
const selectedStudent = ref<string>(props.studentUlid ?? props.students?.[0]?.ulid ?? '');

const form = useForm<{
    preset: SynthesisPreset['key'] | 'custom';
    starts_on: string;
    ends_on: string;
    /** Só estas medidas e objetivos; `null` são todos (EE21-4). */
    selection: { measures: string[]; goals: string[] } | null;
    exception_notes: boolean;
}>({
    preset: props.presets[0]?.key ?? 'custom',
    starts_on: '',
    ends_on: '',
    selection: null,
    exception_notes: false,
});

const target = computed(() => props.studentUlid ?? selectedStudent.value);
const ready = computed(() => target.value !== '' && (form.preset !== 'custom' || (form.starts_on !== '' && form.ends_on !== '')));

/** O que há para escolher no intervalo; lê-se só quando se pede. */
const choices = ref<SynthesisChoices | null>(null);
const loadingChoices = ref(false);
const choicesError = ref<string | null>(null);
let serial = 0;

// Outro aluno ou outro intervalo: a escolha anterior já não quer dizer nada. Volta a «todos».
watch([target, () => form.preset, () => form.starts_on, () => form.ends_on], () => {
    serial++;
    choices.value = null;
    choicesError.value = null;
    loadingChoices.value = false;
    form.selection = null;
});

async function choose(): Promise<void> {
    if (!ready.value || loadingChoices.value) {
        return;
    }

    const mine = ++serial;
    loadingChoices.value = true;
    choicesError.value = null;

    const query = new URLSearchParams({ preset: form.preset });

    if (form.preset === 'custom') {
        query.set('starts_on', form.starts_on);
        query.set('ends_on', form.ends_on);
    }

    try {
        const reply = await fetch(`/acompanhamento/alunos/${target.value}/sinteses/opcoes?${query}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        const body = (await reply.json()) as SynthesisChoices & { message?: string };

        if (mine !== serial) {
            return;
        }

        if (!reply.ok) {
            choicesError.value = reply.status === 422 && body.message ? body.message : 'Não foi possível ler as medidas e os objetivos. Tente novamente.';

            return;
        }

        choices.value = body;
        form.selection = { measures: body.measures.map((row) => row.ulid), goals: body.goals.map((row) => row.ulid) };
    } catch {
        if (mine === serial) {
            choicesError.value = 'Não foi possível ler as medidas e os objetivos. Tente novamente.';
        }
    } finally {
        if (mine === serial) {
            loadingChoices.value = false;
        }
    }
}

function includeAll(): void {
    choices.value = null;
    form.selection = null;
}

const groups = computed(() => [
    { kind: 'measures' as const, title: 'Medidas', rows: (choices.value?.measures ?? []).map((row) => ({ ...row, detail: row.scope as string | null })) },
    { kind: 'goals' as const, title: 'Objetivos', rows: (choices.value?.goals ?? []).map((row) => ({ ...row, detail: null as string | null })) },
]);

function submit(): void {
    if (!ready.value) {
        return;
    }

    form.post(`/acompanhamento/alunos/${target.value}/sinteses`, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-3" data-testid="synthesis-prepare">
        <Button v-if="!open" type="button" class="min-h-11" data-testid="synthesis-open" @click="open = true">Preparar síntese</Button>

        <form v-else class="space-y-4 rounded-lg border border-border p-3" aria-labelledby="synthesis-prepare-title" @submit.prevent="submit">
            <div class="space-y-1">
                <h3 id="synthesis-prepare-title" class="text-sm font-semibold">Preparar síntese de avaliação</h3>
                <p class="text-xs text-muted-foreground">
                    Junta, num rascunho, o que está registado no intervalo e que pode consultar: sessões e presenças, atividades,
                    objetivos e observações, apreciações, medidas e revisões. Nada é concluído por si — reveja e edite cada secção.
                </p>
            </div>

            <div v-if="!studentUlid" class="space-y-1">
                <label for="synthesis-student" class="text-sm font-medium">Aluno</label>
                <select
                    id="synthesis-student"
                    v-model="selectedStudent"
                    class="min-h-11 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                    data-testid="synthesis-student"
                >
                    <option v-for="student in students ?? []" :key="student.ulid" :value="student.ulid">{{ student.identification }}</option>
                </select>
                <p v-if="(students ?? []).length === 0" class="text-xs text-muted-foreground">Não acompanha nenhum aluno hoje.</p>
            </div>

            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">Intervalo</legend>
                <label
                    v-for="preset in presets"
                    :key="preset.key"
                    class="flex min-h-11 cursor-pointer items-center gap-3 rounded-md border border-border px-3 py-2 text-sm"
                    data-testid="synthesis-preset"
                >
                    <input v-model="form.preset" type="radio" name="preset" :value="preset.key" class="size-4" />
                    <span>
                        <span class="font-medium">{{ preset.label }}</span>
                        <span class="block text-xs text-muted-foreground">{{ synthesisDate(preset.starts_on) }} a {{ synthesisDate(preset.ends_on) }}</span>
                    </span>
                </label>
                <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-md border border-border px-3 py-2 text-sm" data-testid="synthesis-preset-custom">
                    <input v-model="form.preset" type="radio" name="preset" value="custom" class="size-4" />
                    <span class="font-medium">Outro intervalo</span>
                </label>
                <div v-if="form.preset === 'custom'" class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <div class="space-y-1">
                        <label for="synthesis-from" class="text-xs font-medium">De</label>
                        <input id="synthesis-from" v-model="form.starts_on" type="date" class="min-h-11 w-full rounded-md border border-input px-3 text-sm" data-testid="synthesis-from" />
                    </div>
                    <div class="space-y-1">
                        <label for="synthesis-to" class="text-xs font-medium">A</label>
                        <input id="synthesis-to" v-model="form.ends_on" type="date" class="min-h-11 w-full rounded-md border border-input px-3 text-sm" data-testid="synthesis-to" />
                    </div>
                </div>
                <InputError :message="form.errors.preset ?? form.errors.starts_on ?? form.errors.ends_on" />
            </fieldset>

            <div class="space-y-2" data-testid="synthesis-choice">
                <button
                    v-if="choices === null"
                    type="button"
                    class="inline-flex min-h-11 items-center text-left text-sm text-primary underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50"
                    :disabled="!ready || loadingChoices"
                    data-testid="synthesis-choose"
                    @click="choose"
                >
                    {{ loadingChoices ? 'A ler…' : 'Escolher as medidas e os objetivos a incluir' }}
                </button>
                <template v-else>
                    <fieldset v-for="group in groups" :key="group.kind" class="space-y-1">
                        <legend class="text-sm font-medium">{{ group.title }}</legend>
                        <p v-if="group.rows.length === 0" class="text-xs text-muted-foreground">Nada registado neste intervalo.</p>
                        <label v-for="row in group.rows" :key="row.ulid" class="flex min-h-11 cursor-pointer items-center gap-3 text-sm">
                            <input v-model="form.selection![group.kind]" type="checkbox" class="size-4 shrink-0" :value="row.ulid" :data-testid="`synthesis-choice-${group.kind}`" />
                            <span class="min-w-0 break-words">
                                {{ row.label }}
                                <span v-if="row.detail" class="block text-xs text-muted-foreground">{{ row.detail }}</span>
                            </span>
                        </label>
                    </fieldset>
                    <p class="text-xs text-muted-foreground">Sem todas, o documento diz que a síntese é parcial.</p>
                    <button type="button" class="inline-flex min-h-11 items-center text-sm text-primary underline underline-offset-4" @click="includeAll">Incluir todos</button>
                </template>
                <p v-if="choices === null && !choicesError" class="text-xs text-muted-foreground">Por omissão entram todos.</p>
                <InputError :message="choicesError ?? form.errors.selection" />
            </div>

            <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm">
                <input v-model="form.exception_notes" type="checkbox" class="size-4 shrink-0" data-testid="synthesis-exception-notes" />
                <span>
                    Incluir as notas das exceções à aplicação de adaptações
                    <span class="block text-xs text-muted-foreground">Sem isto, entra só o facto: o elemento, a data e o que aconteceu.</span>
                </span>
            </label>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="!ready || form.processing" data-testid="synthesis-submit">Preparar rascunho</Button>
                <Button type="button" variant="outline" class="min-h-11" @click="open = false">Cancelar</Button>
            </div>
        </form>
    </div>
</template>

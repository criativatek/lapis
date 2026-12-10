<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { synthesisDate } from '@/lib/syntheses';
import type { SynthesisPreset, SynthesisStudentOption } from '@/lib/syntheses';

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

const form = useForm<{ preset: SynthesisPreset['key'] | 'custom'; starts_on: string; ends_on: string }>({
    preset: props.presets[0]?.key ?? 'custom',
    starts_on: '',
    ends_on: '',
});

const target = computed(() => props.studentUlid ?? selectedStudent.value);
const ready = computed(() => target.value !== '' && (form.preset !== 'custom' || (form.starts_on !== '' && form.ends_on !== '')));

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

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="!ready || form.processing" data-testid="synthesis-submit">Preparar rascunho</Button>
                <Button type="button" variant="outline" class="min-h-11" @click="open = false">Cancelar</Button>
            </div>
        </form>
    </div>
</template>

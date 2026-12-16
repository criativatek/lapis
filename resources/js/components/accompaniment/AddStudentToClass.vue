<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';

/**
 * «Adicionar a uma turma», a partir da ficha do aluno acompanhado: inscreve o mesmo aluno (não
 * cria outro) numa turma onde quem lê escreve. Usa o mesmo gesto de «Adicionar aluno existente»
 * da lista da turma — o servidor volta a verificar a turma e o aluno, e recusa uma inscrição
 * ativa repetida.
 */
export type EnrollableClass = {
    ulid: string;
    label: string;
    subject: string;
    academic_year: string;
    /** A data de entrada sugerida (hoje, limitada ao ano letivo da turma). */
    entry_date: string;
};

const props = defineProps<{
    studentUlid: string;
    classes: EnrollableClass[];
}>();

const chosen = ref('');
const done = ref(false);

const form = useForm({ student_ulid: props.studentUlid, enrolled_on: '' });

const selected = computed(
    () => props.classes.find((row) => row.ulid === chosen.value) ?? null,
);

// Escolher outra turma apaga a confirmação e os erros; limpar o campo depois de adicionar não.
watch(chosen, (value) => {
    if (value !== '') {
        done.value = false;
        form.clearErrors();
    }
});

function submit(): void {
    if (selected.value === null || form.processing) {
        return;
    }

    form.transform((data) => ({
        ...data,
        enrolled_on: selected.value?.entry_date ?? data.enrolled_on,
    })).post(`/classes/${selected.value.ulid}/existing-students`, {
        preserveScroll: true,
        onSuccess: () => {
            done.value = true;
            chosen.value = '';
        },
    });
}
</script>

<template>
    <form
        class="space-y-2 border-t border-border pt-3"
        data-testid="add-to-class"
        @submit.prevent="submit"
    >
        <p class="text-sm font-medium">Adicionar a uma turma</p>
        <p
            v-if="classes.length === 0"
            class="text-sm text-muted-foreground"
            data-testid="add-to-class-none"
        >
            Não há turmas onde possa inscrever este aluno: só aparecem as turmas
            em que escreve e que não estão arquivadas.
        </p>
        <template v-else>
            <div class="space-y-1">
                <Label for="add-to-class-select">Turma</Label>
                <NativeSelect
                    id="add-to-class-select"
                    v-model="chosen"
                    data-testid="add-to-class-select"
                >
                    <option value="">Escolha uma turma</option>
                    <option
                        v-for="row in classes"
                        :key="row.ulid"
                        :value="row.ulid"
                    >
                        {{ row.label }} · {{ row.subject }} ·
                        {{ row.academic_year }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.student_ulid" />
            </div>
            <p v-if="selected" class="text-xs text-muted-foreground">
                O aluno entra em {{ selected.label }} com a data de hoje; o que
                já tem (medidas, objetivos, registos) continua no mesmo aluno.
            </p>
            <Button
                type="submit"
                variant="outline"
                size="sm"
                class="min-h-11"
                :disabled="selected === null || form.processing"
                data-testid="add-to-class-submit"
            >
                Adicionar à turma
            </Button>
            <p
                v-if="done"
                role="status"
                class="text-sm text-muted-foreground"
                data-testid="add-to-class-done"
            >
                Aluno adicionado à turma.
            </p>
        </template>
    </form>
</template>

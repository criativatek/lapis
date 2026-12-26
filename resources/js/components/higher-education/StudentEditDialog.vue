<script lang="ts">
export type StudentCorrection = {
    previous: { name?: string | null; number?: string | null } | null;
    new: { name?: string | null; number?: string | null } | null;
    by: string | null;
    at: string;
};
</script>

<script setup lang="ts">
/**
 * Corrigir o nome e o número de um estudante. Mostra o que está agora, o que já foi mudado (com o
 * valor anterior) e onde a correção se aplica.
 */
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import InputError from '@/components/InputError.vue';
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

const props = defineProps<{
    base: string;
    student: { enrollment: string; name: string; number: string | null } | null;
    history: StudentCorrection[];
}>();

const emit = defineEmits<{
    (event: 'close'): void;
    /** A página decide como lançar o pedido sem perder o que está escrito na grelha. */
    (event: 'submit', request: () => void): void;
}>();

const form = useForm({
    name: '',
    number: '',
    // O que se via ao abrir: o servidor recusa a correção se entretanto mudou.
    seen_name: '',
    seen_number: '',
});

watch(
    () => props.student,
    (student) => {
        form.clearErrors();
        form.name = student?.name ?? '';
        form.number = student?.number ?? '';
        form.seen_name = student?.name ?? '';
        form.seen_number = student?.number ?? '';
    },
    { immediate: true },
);

function save(): void {
    const enrollment = props.student?.enrollment;

    if (!enrollment) {
        return;
    }

    emit('submit', () =>
        form.put(`${props.base}/estudantes/${enrollment}`, {
            preserveScroll: true,
            onSuccess: () => emit('close'),
        }),
    );
}

function line(correction: StudentCorrection): string {
    const before = correction.previous;

    if (!before) {
        return 'Valor anterior removido.';
    }

    const when = new Date(correction.at).toLocaleString('pt-PT', {
        dateStyle: 'short',
        timeStyle: 'short',
    });

    return `Antes: ${before.name ?? '—'} · ${before.number ?? 'sem número'} (até ${when}${correction.by ? `, ${correction.by}` : ''})`;
}
</script>

<template>
    <Dialog :open="student !== null" @update:open="!$event && emit('close')">
        <DialogContent>
            <form data-test="student-edit" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>Corrigir estudante</DialogTitle>
                    <DialogDescription
                        >A correção aplica-se em todas as unidades em que está
                        inscrito, e também muda o nome nas turmas da escola onde
                        o estudante esteja. As classificações não
                        mudam.</DialogDescription
                    >
                </DialogHeader>
                <div class="grid gap-4 py-4">
                    <div class="grid gap-2">
                        <Label for="edit-student-name">Nome</Label>
                        <Input
                            id="edit-student-name"
                            v-model="form.name"
                            maxlength="120"
                            required
                        />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="edit-student-number"
                            >Número (opcional)</Label
                        >
                        <Input
                            id="edit-student-number"
                            v-model="form.number"
                            maxlength="30"
                        />
                        <InputError :message="form.errors.number" />
                    </div>
                    <ul
                        v-if="history.length > 0"
                        class="space-y-1 text-xs text-muted-foreground"
                        data-test="student-history"
                    >
                        <li v-for="(correction, index) in history" :key="index">
                            {{ line(correction) }}
                        </li>
                    </ul>
                </div>
                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        @click="emit('close')"
                        >Cancelar</Button
                    >
                    <Button
                        type="submit"
                        class="min-h-11"
                        :disabled="form.processing"
                        >Guardar correção</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

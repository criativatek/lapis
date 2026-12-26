<script lang="ts">
export type UnitCorrection = {
    previous: {
        name?: string | null;
        code?: string | null;
        label?: string | null;
    } | null;
    by: string | null;
    at: string;
};
</script>

<script setup lang="ts">
/** Corrigir o nome, o código e a edição / turma de uma unidade curricular. */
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
    unit: { name: string; code: string; label: string };
    open: boolean;
    history: UnitCorrection[];
}>();

const emit = defineEmits<{
    (event: 'close'): void;
    (event: 'submit', request: () => void): void;
}>();

const form = useForm({
    name: '',
    code: '',
    label: '',
    // O que se via ao abrir: o servidor recusa a correção se entretanto mudou.
    seen_name: '',
    seen_code: '',
    seen_label: '',
});

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        form.clearErrors();
        form.name = props.unit.name;
        form.code = props.unit.code;
        form.label = props.unit.label;
        form.seen_name = props.unit.name;
        form.seen_code = props.unit.code;
        form.seen_label = props.unit.label;
    },
    { immediate: true },
);

function save(): void {
    emit('submit', () =>
        form.put(props.base, {
            preserveScroll: true,
            onSuccess: () => emit('close'),
        }),
    );
}

function line(correction: UnitCorrection): string {
    const before = correction.previous;

    if (!before) {
        return 'Valor anterior removido.';
    }

    const when = new Date(correction.at).toLocaleString('pt-PT', {
        dateStyle: 'short',
        timeStyle: 'short',
    });

    return `Antes: ${before.name} · ${before.code} · ${before.label} (até ${when}${correction.by ? `, ${correction.by}` : ''})`;
}
</script>

<template>
    <Dialog :open="open" @update:open="!$event && emit('close')">
        <DialogContent>
            <form data-test="unit-edit" @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>Corrigir unidade curricular</DialogTitle>
                    <DialogDescription
                        >O nome e o código valem em todas as edições desta
                        unidade. Estudantes e classificações não
                        mudam.</DialogDescription
                    >
                </DialogHeader>
                <div class="grid gap-4 py-4">
                    <div class="grid gap-2">
                        <Label for="edit-unit-name">Nome</Label>
                        <Input
                            id="edit-unit-name"
                            v-model="form.name"
                            maxlength="120"
                            required
                        />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="edit-unit-code">Código</Label>
                        <Input
                            id="edit-unit-code"
                            v-model="form.code"
                            maxlength="32"
                        />
                        <InputError :message="form.errors.code" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="edit-unit-label">Edição / turma</Label>
                        <Input
                            id="edit-unit-label"
                            v-model="form.label"
                            maxlength="64"
                            required
                        />
                        <InputError :message="form.errors.label" />
                    </div>
                    <ul
                        v-if="history.length > 0"
                        class="space-y-1 text-xs text-muted-foreground"
                        data-test="unit-history"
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

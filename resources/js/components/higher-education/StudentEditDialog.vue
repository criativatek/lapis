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
 * Corrigir o nome e o número de um estudante, ou anular uma inscrição errada. Mostra o que está agora, o que já foi mudado (com o
 * valor anterior) e onde a correção se aplica.
 */
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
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
    /** O que está lançado para este estudante nesta unidade («2 classificações, 1 exame»). */
    records?: string;
    otherUnits?: { ulid: string; name: string }[];
    /** A inscrição já está anulada: só se corrigem o nome e o número. */
    annulled?: boolean;
}>();

const emit = defineEmits<{
    (event: 'close'): void;
    /** A inscrição foi anulada: o botão que abriu o diálogo desapareceu. */
    (event: 'annulled', enrollment: string): void;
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
const annulForm = useForm({ target: '' });
const annulling = ref(false);

watch(
    () => props.student,
    (student) => {
        form.clearErrors();
        form.name = student?.name ?? '';
        form.number = student?.number ?? '';
        form.seen_name = student?.name ?? '';
        form.seen_number = student?.number ?? '';
        annulForm.clearErrors();
        annulForm.target = '';
        annulling.value = false;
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

function annul(): void {
    const enrollment = props.student?.enrollment;

    if (!enrollment) {
        return;
    }

    emit('submit', () =>
        annulForm.post(`${props.base}/estudantes/${enrollment}/anular`, {
            preserveScroll: true,
            onSuccess: () => {
                emit('close');
                emit('annulled', enrollment);
            },
        }),
    );
}

const targetName = computed(
    () =>
        props.otherUnits?.find((unit) => unit.ulid === annulForm.target)?.name,
);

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

            <div
                v-if="!annulled"
                class="border-t pt-3 text-sm"
                data-test="enrollment-annul"
            >
                <Button
                    v-if="!annulling"
                    type="button"
                    variant="ghost"
                    class="min-h-11 px-0 text-destructive"
                    data-test="annul-start"
                    @click="annulling = true"
                    >A inscrição está errada…</Button
                >
                <form v-else class="space-y-3" @submit.prevent="annul">
                    <p>
                        Anular a inscrição de
                        <strong>{{ student?.name }}</strong> nesta unidade?
                        Deixa de aparecer na pauta e de contar.
                        <template v-if="records"
                            >O que está lançado ({{ records }}) fica
                            guardado.</template
                        >
                        Pode repor a inscrição quando quiser.
                    </p>
                    <div
                        v-if="(otherUnits ?? []).length > 0"
                        class="grid gap-2"
                    >
                        <Label for="annul-target"
                            >Inscrever noutra unidade (opcional)</Label
                        >
                        <select
                            id="annul-target"
                            v-model="annulForm.target"
                            class="min-h-11 w-full rounded-md border border-input bg-background px-3 text-sm"
                        >
                            <option value="">Não, só anular</option>
                            <option
                                v-for="unit in otherUnits"
                                :key="unit.ulid"
                                :value="unit.ulid"
                            >
                                {{ unit.name }}
                            </option>
                        </select>
                    </div>
                    <p v-if="targetName" role="status">
                        As notas, o acréscimo e os exames desta unidade não
                        passam para «{{ targetName }}»: lá o estudante começa
                        sem classificações.
                    </p>
                    <InputError
                        :message="
                            (annulForm.errors as Record<string, string>).target
                        "
                    />
                    <div class="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            variant="destructive"
                            class="h-auto min-h-11 max-w-full shrink whitespace-normal"
                            :disabled="annulForm.processing"
                            >{{
                                targetName
                                    ? `Anular aqui e inscrever em ${targetName}`
                                    : 'Anular inscrição'
                            }}</Button
                        >
                        <Button
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            @click="annulling = false"
                            >Manter</Button
                        >
                    </div>
                </form>
            </div>
        </DialogContent>
    </Dialog>
</template>

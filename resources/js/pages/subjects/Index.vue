<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { BookPlus, Pencil, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import AcademicStructureTabs from '@/components/AcademicStructureTabs.vue';
import ContextualHelp from '@/components/ContextualHelp.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TableShell from '@/components/TableShell.vue';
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

type Subject = {
    ulid: string;
    name: string;
    code: string;
    /** Usada por turmas, perfis, domínios, sequências ou biblioteca. Apresentação — o servidor volta a verificar. */
    in_use: boolean;
};

withDefaults(
    defineProps<{
        subjects: Subject[];
        canManage: boolean;
        /** Pode criar turmas (política): a ligação «Criar a primeira turma» só se oferece a quem pode. */
        canCreateClass?: boolean;
        /** O professor já tem pelo menos uma turma: a ligação deixa de ser precisa. */
        hasClasses?: boolean;
        helpArticles?: { id: string; title: string; summary: string }[];
    }>(),
    { canCreateClass: false, hasClasses: false, helpArticles: () => [] },
);

const open = ref(false);
const editing = ref<Subject | null>(null);

const form = useForm({ name: '', code: '' });

function openCreate(): void {
    editing.value = null;
    form.reset();
    form.clearErrors();
    open.value = true;
}

function openEdit(subject: Subject): void {
    editing.value = subject;
    form.defaults({ name: subject.name, code: subject.code });
    form.reset();
    form.clearErrors();
    open.value = true;
}

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    };

    if (editing.value) {
        form.put(`/subjects/${editing.value.ulid}`, options);
    } else {
        form.post('/subjects', options);
    }
}

function destroy(subject: Subject): void {
    if (confirm(`Eliminar a disciplina ${subject.name}?`)) {
        useForm({}).delete(`/subjects/${subject.ulid}`, { preserveScroll: true });
    }
}
</script>

<template>
    <Head title="Disciplinas" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <AcademicStructureTabs />

        <div class="flex items-center justify-between">
            <Heading
                title="Disciplinas"
                :description="canManage ? 'As disciplinas da organização.' : 'As disciplinas da organização. Geridas pelo responsável.'"
            />
            <Button v-if="canManage" @click="openCreate">
                <BookPlus class="size-4" /> Nova disciplina
            </Button>
        </div>

        <EmptyState
            v-if="subjects.length === 0"
            title="Ainda não há disciplinas."
            :description="canManage ? 'Uma turma pertence sempre a uma disciplina. Basta o nome — o código é opcional.' : 'As disciplinas são criadas pelo responsável da organização.'"
        >
            <template v-if="canManage" #action>
                <Button data-test="add-first-subject" @click="openCreate"><BookPlus class="size-4" /> Adicionar a primeira disciplina</Button>
            </template>
        </EmptyState>

        <TableShell v-else>
            <template #head>
                <tr>
                    <th class="px-4 py-2.5 font-medium">Disciplina</th>
                    <th class="px-4 py-2.5 font-medium">Código</th>
                    <th v-if="canManage" class="px-4 py-2.5 text-right font-medium">Ações</th>
                </tr>
            </template>
            <template #body>
                <tr v-for="subject in subjects" :key="subject.ulid">
                        <td class="px-4 py-3 font-medium">{{ subject.name }}</td>
                        <td class="px-4 py-3 text-muted-foreground">{{ subject.code }}</td>
                        <td v-if="canManage" class="px-4 py-3">
                            <div class="flex items-center justify-end gap-1">
                                <Button variant="ghost" size="icon" aria-label="Editar" @click="openEdit(subject)">
                                    <Pencil class="size-4" />
                                </Button>
                                <!-- Desativado e não escondido: o título diz porquê. -->
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    :disabled="subject.in_use"
                                    :aria-label="subject.in_use ? `${subject.name} não pode ser eliminada: está a ser utilizada` : `Eliminar ${subject.name}`"
                                    :title="subject.in_use ? 'Não é possível eliminar: está a ser utilizada por turmas ou outros registos' : 'Eliminar'"
                                    @click="destroy(subject)"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </div>
                        </td>
                    </tr>
            </template>
        </TableShell>

        <!-- O passo seguinte, só enquanto ainda não há turmas: apaga-se sozinho. -->
        <p v-if="subjects.length > 0 && !hasClasses && canCreateClass" class="text-sm" data-test="next-step-class">
            <Link href="/classes/create" class="inline-flex min-h-11 items-center font-medium text-primary hover:underline sm:min-h-9">Criar a primeira turma →</Link>
        </p>

        <p v-if="canManage && subjects.some((subject) => subject.in_use)" class="text-xs text-muted-foreground">
            Uma disciplina que já está a ser utilizada por turmas, perfis de avaliação ou outros registos não pode ser eliminada.
        </p>

        <ContextualHelp :articles="helpArticles" />

        <Dialog v-model:open="open">
            <DialogContent>
                <form @submit.prevent="submit">
                    <DialogHeader>
                        <DialogTitle>{{ editing ? 'Editar disciplina' : 'Nova disciplina' }}</DialogTitle>
                        <DialogDescription>O nome chega. O código é opcional: se o deixar vazio, é gerado a partir do nome.</DialogDescription>
                    </DialogHeader>

                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="name">Nome</Label>
                            <Input id="name" v-model="form.name" placeholder="Ex.: Português" />
                            <InputError :message="form.errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="code">Código (opcional)</Label>
                            <Input id="code" v-model="form.code" placeholder="Ex.: PT7" />
                            <InputError :message="form.errors.code" />
                        </div>
                    </div>

                    <DialogFooter>
                        <Button type="submit" :disabled="form.processing">Guardar</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>

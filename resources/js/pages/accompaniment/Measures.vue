<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ClipboardList, Plus } from '@lucide/vue';
import { ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import MeasureList from '@/components/accompaniment/MeasureList.vue';
import type { MeasureRow } from '@/components/accompaniment/MeasureList.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

/**
 * «Medidas e adaptações»: as medidas ativas dos alunos que acompanha, por aluno — e, desde o
 * contributo 2, DE ONDE SE COMEÇA UMA: «Registar medida» escolhe o aluno (se só houver um,
 * vai direto) e abre o formulário de sempre, o da ficha do aluno, que volta a este separador
 * depois de gravar. Nada se escreve aqui, e o botão não autoriza nada: quem pode registar
 * decide-o o servidor quando o formulário abre.
 */
export type MeasureStudent = { ulid: string; identification: string; href: string };

export type Props = {
    groups: { student_ulid: string; identification: string; measures: MeasureRow[] }[];
    withoutMeasures: number;
    /** Os alunos que acompanha hoje: a quem pode registar uma medida. */
    students?: MeasureStudent[];
    area: { organization: boolean };
};

const props = withDefaults(defineProps<Props>(), { students: () => [] });

const choosing = ref(false);
</script>

<template>
    <Head title="Medidas e adaptações" />

    <div class="w-full space-y-2 p-4">
        <PageHeader
            title="Medidas e adaptações"
            description="As medidas ativas e as adaptações à avaliação dos alunos que acompanha."
        >
            <template v-if="props.students.length > 0" #actions>
                <Button v-if="props.students.length === 1" as-child class="min-h-11" data-testid="register-measure">
                    <Link :href="props.students[0].href"><Plus class="size-4" aria-hidden="true" /> Registar medida</Link>
                </Button>
                <Button v-else type="button" class="min-h-11" data-testid="register-measure" @click="choosing = true">
                    <Plus class="size-4" aria-hidden="true" /> Registar medida
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="measures" :area="area" />

        <EmptyState
            v-if="groups.length === 0 && props.students.length === 0"
            title="Não há medidas, estratégias ou adaptações ativas para mostrar."
            description="Ainda não acompanha nenhum aluno. As medidas e adaptações registam-se para os alunos que acompanha: comece por «Alunos acompanhados»."
            :icon="ClipboardList"
            data-testid="measures-empty-no-students"
        >
            <template #action>
                <Button as-child variant="outline" class="min-h-11">
                    <Link href="/acompanhamento/alunos" data-testid="measures-go-to-students">Alunos acompanhados</Link>
                </Button>
            </template>
        </EmptyState>

        <EmptyState
            v-else-if="groups.length === 0"
            title="Não há medidas, estratégias ou adaptações ativas para mostrar."
            description="Aparecem aqui as medidas e adaptações ativas dos alunos que acompanha: as registadas pelos professores das turmas e as que regista no acompanhamento."
            :icon="ClipboardList"
            data-testid="measures-empty"
        >
            <template #action>
                <Button v-if="props.students.length === 1" as-child class="min-h-11" data-testid="register-measure-empty">
                    <Link :href="props.students[0].href"><Plus class="size-4" aria-hidden="true" /> Registar medida</Link>
                </Button>
                <Button v-else type="button" class="min-h-11" data-testid="register-measure-empty" @click="choosing = true">
                    <Plus class="size-4" aria-hidden="true" /> Registar medida
                </Button>
            </template>
        </EmptyState>

        <div v-else class="space-y-6 pt-2" data-testid="measure-groups">
            <section v-for="group in groups" :key="group.student_ulid" class="space-y-2">
                <h3 class="text-sm font-semibold">
                    <Link :href="`/acompanhamento/alunos/${group.student_ulid}`" class="inline-flex min-h-11 items-center underline-offset-4 hover:underline">
                        {{ group.identification }}
                    </Link>
                </h3>
                <MeasureList :measures="group.measures" />
            </section>

            <p v-if="withoutMeasures > 0" class="text-xs text-muted-foreground">
                {{ withoutMeasures }} {{ withoutMeasures === 1 ? 'aluno acompanhado não tem' : 'alunos acompanhados não têm' }} medidas ou adaptações ativas registadas.
            </p>
        </div>

        <Dialog v-model:open="choosing">
            <DialogContent class="max-h-[90vh] max-w-md overflow-y-auto" data-testid="register-measure-dialog">
                <DialogHeader>
                    <DialogTitle>Registar medida</DialogTitle>
                    <DialogDescription>Escolha o aluno. Abre-se o formulário das medidas da ficha dele e, depois de gravar, volta a este separador.</DialogDescription>
                </DialogHeader>
                <ul class="divide-y rounded-lg border border-border">
                    <li v-for="student in props.students" :key="student.ulid">
                        <Link
                            :href="student.href"
                            class="flex min-h-11 items-center px-3 py-2 text-sm font-medium wrap-anywhere hover:bg-muted/60"
                            data-testid="register-measure-student"
                        >
                            {{ student.identification }}
                        </Link>
                    </li>
                </ul>
            </DialogContent>
        </Dialog>
    </div>
</template>

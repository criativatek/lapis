<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ClipboardList } from '@lucide/vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import MeasureList from '@/components/accompaniment/MeasureList.vue';
import type { MeasureRow } from '@/components/accompaniment/MeasureList.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

export type Props = {
    groups: { student_ulid: string; identification: string; measures: MeasureRow[] }[];
    withoutMeasures: number;
    area: { organization: boolean };
};

defineProps<Props>();
</script>

<template>
    <Head title="Medidas e adaptações" />

    <div class="w-full space-y-2 p-4">
        <PageHeader
            title="Medidas e adaptações"
            description="As medidas ativas e as adaptações à avaliação dos alunos que acompanha."
        />

        <AccompanimentTabs current="measures" :area="area" />

        <EmptyState
            v-if="groups.length === 0"
            title="Não há medidas, estratégias ou adaptações ativas para mostrar."
            description="Aparecem aqui as medidas e adaptações ativas dos alunos que acompanha: as registadas pelos professores das turmas e as que regista no acompanhamento."
            :icon="ClipboardList"
        />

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
    </div>
</template>

<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Users } from '@lucide/vue';
import { computed, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';

/**
 * «Novo pedido» sem aluno escolhido (E14): os alunos a que quem pede JÁ chega — os que
 * acompanha hoje e os das turmas que leciona sem ser observador. Nenhum aluno novo, nenhuma
 * pesquisa na organização. A procura é local e sem acentos.
 */
export type Props = {
    groups: { label: string; students: { ulid: string; identification: string; href: string }[] }[];
    /** `accompaniment`: a organização tem a área «Educação Especial e Inclusão» — só então se mostram os seus separadores. */
    area: { organization: boolean; accompaniment?: boolean };
};

const props = defineProps<Props>();

const query = ref('');

function fold(value: string): string {
    return value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
}

const shown = computed(() => {
    const needle = fold(query.value.trim());

    return props.groups
        .map((group) => ({ ...group, students: needle === '' ? group.students : group.students.filter((student) => fold(student.identification).includes(needle)) }))
        .filter((group) => group.students.length > 0);
});
</script>

<template>
    <Head title="Colaboração" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader title="Novo pedido" description="Escolha o aluno sobre quem quer pedir colaboração." />

        <AccompanimentTabs v-if="area.accompaniment" current="requests" :area="area" />

        <EmptyState
            v-if="groups.length === 0"
            :icon="Users"
            title="Sem alunos"
            description="Só pode pedir colaboração sobre alunos que acompanha ou de turmas que leciona (sem ser como observador)."
        />

        <template v-else>
            <label for="request-pick-query" class="sr-only">Procurar aluno</label>
            <input
                id="request-pick-query"
                v-model="query"
                type="search"
                placeholder="Procurar aluno"
                class="h-11 w-full rounded-md border border-border bg-transparent px-3 text-sm"
                data-testid="request-pick-query"
            />

            <section v-for="group in shown" :key="group.label" class="space-y-1 pt-3">
                <h3 class="text-sm font-medium text-muted-foreground">{{ group.label }}</h3>
                <ul class="divide-y divide-border rounded-lg border border-border">
                    <li v-for="student in group.students" :key="`${group.label}-${student.ulid}`">
                        <Link :href="student.href" class="flex min-h-11 items-center px-3 text-sm hover:bg-muted/40" data-testid="request-pick-student">{{ student.identification }}</Link>
                    </li>
                </ul>
            </section>

            <p v-if="shown.length === 0" class="text-sm text-muted-foreground">Nenhum aluno corresponde à procura.</p>
        </template>
    </div>
</template>

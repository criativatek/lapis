<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Target } from '@lucide/vue';
import { ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import GoalsToReviewNotice from '@/components/accompaniment/GoalsToReviewNotice.vue';
import type { GoalsToReviewRow } from '@/components/accompaniment/GoalsToReviewNotice.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { shortDate } from '@/lib/studentGoals';
import type { Option } from '@/lib/studentGoals';

/**
 * «Acompanhamento → Objetivos e progresso» (E13, EE10; «Objetivos» até à 0.307.0): os objetivos em curso dos alunos que o
 * utilizador acompanha hoje — os seus e os de quem acompanha com ele (um só registo). Um
 * filtro por aluno e por estado. Sem pontuações, sem médias, sem ordenar por desempenho:
 * a ordem é «em curso primeiro, pelo prazo».
 *
 * O título da página é genérico: nem nomes de alunos nem textos de objetivos.
 */
export type GoalRow = {
    ulid: string;
    student_ulid: string;
    identification: string;
    description: string | null;
    area_label: string | null;
    due_on: string | null;
    overdue: boolean;
    status: string;
    status_label: string;
    indicator_label: string;
    shared: boolean;
    observations_count: number;
    last_observed_on: string | null;
    author: string;
    href: string;
};

export type Props = {
    goals: GoalRow[];
    truncated: boolean;
    /** Objetivos «Por rever» de acompanhamentos terminados (§10.19), por aluno. */
    toReview?: GoalsToReviewRow[];
    students: { ulid: string; identification: string }[];
    filters: { student: string | null; status: string | null };
    statuses: Option[];
    area: { organization: boolean };
};

const props = defineProps<Props>();

const student = ref<string>(props.filters.student ?? '');
const status = ref<string>(props.filters.status ?? '');

function apply(): void {
    router.get(
        '/acompanhamento/objetivos',
        { ...(student.value !== '' ? { aluno: student.value } : {}), ...(status.value !== '' ? { estado: status.value } : {}) },
        { preserveScroll: true, preserveState: true, replace: true },
    );
}
</script>

<template>
    <Head title="Educação Especial e Inclusão" />

    <div class="mx-auto w-full max-w-3xl space-y-2 p-4">
        <PageHeader title="Objetivos e progresso" description="Os objetivos individuais dos alunos que acompanha e o progresso registado em cada um." />

        <AccompanimentTabs current="goals" :area="area" />

        <GoalsToReviewNotice :rows="toReview ?? []" />

        <div v-if="students.length > 0" class="grid gap-3 sm:grid-cols-2" data-testid="goal-filters">
            <div class="grid gap-1">
                <label for="filter-student" class="text-xs font-medium text-muted-foreground">Aluno</label>
                <NativeSelect id="filter-student" v-model="student" class="h-11" @change="apply">
                    <option value="">Todos</option>
                    <option v-for="row in students" :key="row.ulid" :value="row.ulid">{{ row.identification }}</option>
                </NativeSelect>
            </div>
            <div class="grid gap-1">
                <label for="filter-status" class="text-xs font-medium text-muted-foreground">Estado</label>
                <NativeSelect id="filter-status" v-model="status" class="h-11" @change="apply">
                    <option value="">Todos</option>
                    <option v-for="option in statuses" :key="option.value" :value="option.value">{{ option.label }}</option>
                </NativeSelect>
            </div>
        </div>

        <EmptyState
            v-if="goals.length === 0"
            :icon="Target"
            title="Sem objetivos"
            :description="students.length === 0 ? 'Quando acompanhar um aluno, pode definir-lhe objetivos na ficha dele.' : 'Defina um objetivo na ficha de um aluno que acompanha.'"
        />

        <ul v-else class="space-y-3 pt-2" data-testid="goal-list">
            <li v-for="goal in goals" :key="goal.ulid" class="rounded-lg border border-border p-3">
                <Link :href="goal.href" class="block min-h-11 space-y-1">
                    <p class="text-xs text-muted-foreground">{{ goal.identification }}</p>
                    <p class="font-medium">{{ goal.description ?? 'Objetivo' }}</p>
                    <span class="flex flex-wrap items-center gap-2 text-xs">
                        <Badge variant="secondary">{{ goal.status_label }}</Badge>
                        <span v-if="goal.area_label" class="text-muted-foreground">{{ goal.area_label }}</span>
                        <span v-if="goal.due_on" :class="goal.overdue ? 'font-medium text-amber-700 dark:text-amber-400' : 'text-muted-foreground'">
                            Prazo {{ shortDate(goal.due_on) }}<template v-if="goal.overdue"> (passou)</template>
                        </span>
                        <!-- A data da última observação, nunca uma contagem: o volume não mede nada. -->
                        <span class="text-muted-foreground">
                            {{ goal.last_observed_on ? `Última observação a ${shortDate(goal.last_observed_on)}` : 'Sem observações' }}
                        </span>
                        <span class="text-muted-foreground">· {{ goal.author }}</span>
                    </span>
                </Link>
            </li>
        </ul>

        <p v-if="truncated" class="text-xs text-muted-foreground">Mostram-se os 200 mais recentes. Use os filtros para encontrar os outros.</p>
    </div>
</template>

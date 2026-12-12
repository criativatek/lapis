<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import TableShell from '@/components/TableShell.vue';
import { Button } from '@/components/ui/button';
import { historyLine } from '@/lib/classSubstitutions';
import type { HistoryPeriod } from '@/lib/classSubstitutions';

/** Quem lecionou a turma por último; sem nome quando a pessoa já não é identificável. */
type PreviousTeacher = {
    name: string | null;
    until: string | null;
};

type ClassNeedingReassignment = {
    ulid: string;
    label: string;
    subject: string | null;
    academic_year: string;
    previous_teachers?: PreviousTeacher[];
    /** Todos os períodos de responsabilidade pela turma, do mais antigo ao mais recente. */
    history?: HistoryPeriod[];
};

type Member = {
    id: number;
    name: string;
    email: string;
};

const props = defineProps<{ classes: ClassNeedingReassignment[]; members: Member[] }>();

const selected = ref<Record<string, number | null>>({});

/** «2027-01-12» → «12/01/2027». */
function shortDate(value: string): string {
    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}

function previousTeacherLabel(teacher: PreviousTeacher): string {
    const who = teacher.name ?? 'um professor que já não está na organização';

    return teacher.until ? `Lecionada por ${who} até ${shortDate(teacher.until)}` : `Lecionada por ${who}`;
}

function assign(schoolClass: ClassNeedingReassignment): void {
    const memberId = selected.value[schoolClass.ulid];

    if (!memberId) {
        return;
    }

    useForm({ member: memberId }).post(`/classes/reassignment/${schoolClass.ulid}/assign`, { preserveScroll: true });
}
</script>

<template>
    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading
            title="Turmas a reatribuir"
            description="Turmas sem professor ativo, depois de alguém sair ou ser removido da organização."
        />

        <p v-if="props.classes.length === 0" class="text-sm text-muted-foreground">Sem turmas por reatribuir.</p>

        <TableShell v-else head-class="text-xs">
            <template #head>
                    <tr>
                        <th class="px-3 py-2 font-medium">Turma</th>
                        <th class="px-3 py-2 font-medium">Disciplina</th>
                        <th class="px-3 py-2 font-medium">Ano letivo</th>
                        <th class="px-3 py-2 font-medium">Novo professor</th>
                        <th class="px-3 py-2 text-right font-medium">Ação</th>
                    </tr>
            </template>
            <template #body>
                    <tr v-for="schoolClass in props.classes" :key="schoolClass.ulid">
                        <td class="px-3 py-2">
                            <span class="font-medium">{{ schoolClass.label }}</span>
                            <span
                                v-for="(teacher, index) in schoolClass.previous_teachers ?? []"
                                :key="index"
                                class="block text-xs text-muted-foreground"
                                data-testid="previous-teacher"
                            >
                                {{ previousTeacherLabel(teacher) }}
                            </span>
                            <details v-if="(schoolClass.history ?? []).length > 0" class="mt-1 text-xs text-muted-foreground" data-testid="class-history">
                                <summary class="inline-flex min-h-11 cursor-pointer items-center">Histórico da turma ({{ schoolClass.history?.length }})</summary>
                                <ol class="space-y-1 pb-2">
                                    <li v-for="(period, index) in schoolClass.history" :key="index">{{ historyLine(period) }}</li>
                                </ol>
                            </details>
                        </td>
                        <td class="px-3 py-2 text-muted-foreground">{{ schoolClass.subject ?? '—' }}</td>
                        <td class="px-3 py-2 text-muted-foreground">{{ schoolClass.academic_year }}</td>
                        <td class="px-3 py-2">
                            <select
                                v-model="selected[schoolClass.ulid]"
                                class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"
                            >
                                <option :value="null">Escolher membro…</option>
                                <option v-for="member in props.members" :key="member.id" :value="member.id">
                                    {{ member.name }}
                                </option>
                            </select>
                        </td>
                        <td class="px-3 py-2 text-right">
                            <Button
                                size="sm"
                                :disabled="!selected[schoolClass.ulid]"
                                @click="assign(schoolClass)"
                            >
                                Atribuir
                            </Button>
                        </td>
                    </tr>
            </template>
        </TableShell>
    </div>
</template>

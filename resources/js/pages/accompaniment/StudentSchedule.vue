<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, TriangleAlert } from '@lucide/vue';
import { computed } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { conflictSentence, dayMonth, dayMonthYear } from '@/lib/studentProfile';
import type { StudentWeek } from '@/lib/studentProfile';

/**
 * O HORÁRIO DO ALUNO numa semana (E13, contributo 1, decisão 5): as aulas das turmas atuais
 * do aluno (das que quem lê não leciona, só os tempos), todos os apoios e as atividades
 * externas do perfil pedagógico (§10.20), dia a dia, com as sobreposições à vista. Só
 * leitura; uma sobreposição é um aviso e nunca bloqueia nem decide nada.
 *
 * No telemóvel é uma lista por dia; em ecrã largo, os dias lado a lado. O que o servidor
 * não abre diz-se em texto, sem inventar.
 */
export type Props = {
    student: { ulid: string; identification: string };
    responsibilityLabel: string;
    schedule: StudentWeek;
    area: { organization: boolean };
};

const props = defineProps<Props>();

const base = computed(() => `/acompanhamento/alunos/${props.student.ulid}/horario`);
const warnings = computed(() => props.schedule.conflicts.filter((conflict) => !conflict.expected));
const expected = computed(() => props.schedule.conflicts.filter((conflict) => conflict.expected));
const withExternal = computed(() => warnings.value.some((conflict) => conflict.first.type === 'external' || conflict.second.type === 'external'));
</script>

<template>
    <!-- O título é genérico de propósito: o nome do aluno nunca vai para o título da página. -->
    <Head title="Horário do aluno" />

    <div class="mx-auto w-full max-w-6xl space-y-2 p-4">
        <PageHeader :title="`Horário de ${student.identification}`" :description="responsibilityLabel">
            <template #actions>
                <Button as-child variant="outline" size="sm" class="min-h-11">
                    <Link :href="`/acompanhamento/alunos/${student.ulid}`">Voltar à ficha</Link>
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="students" :area="area" />

        <nav aria-label="Semana" class="flex flex-wrap items-center gap-2" data-testid="week-nav">
            <Button as-child variant="outline" size="sm" class="min-h-11 min-w-11">
                <Link :href="`${base}?semana=${schedule.week.previous}`" aria-label="Semana anterior" data-testid="week-previous">
                    <ChevronLeft class="size-4" aria-hidden="true" />
                </Link>
            </Button>
            <p class="text-sm font-medium" data-testid="week-label">
                Semana de {{ dayMonthYear(schedule.week.starts_on) }} a {{ dayMonthYear(schedule.week.ends_on) }}
                <span v-if="schedule.week.is_current" class="font-normal text-muted-foreground">· esta semana</span>
            </p>
            <Button as-child variant="outline" size="sm" class="min-h-11 min-w-11">
                <Link :href="`${base}?semana=${schedule.week.next}`" aria-label="Semana seguinte" data-testid="week-next">
                    <ChevronRight class="size-4" aria-hidden="true" />
                </Link>
            </Button>
            <Button v-if="!schedule.week.is_current" as-child variant="ghost" size="sm" class="min-h-11">
                <Link :href="base" data-testid="week-current">Esta semana</Link>
            </Button>
        </nav>

        <!-- O aviso: visível, sem bloquear nem decidir. -->
        <section
            v-if="warnings.length > 0"
            class="space-y-1 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
            role="status"
            data-testid="schedule-conflicts"
        >
            <p class="flex items-center gap-1.5 font-semibold">
                <TriangleAlert class="size-4 shrink-0" aria-hidden="true" />
                {{ warnings.length === 1 ? 'Há 1 sobreposição a rever nesta semana' : `Há ${warnings.length} sobreposições a rever nesta semana` }}
            </p>
            <ul class="list-disc space-y-0.5 pl-5">
                <li v-for="(conflict, index) in warnings" :key="index">{{ conflictSentence(conflict) }}</li>
            </ul>
            <p class="text-xs">
                É só um aviso: nada foi alterado. Se for preciso, quem marcou o apoio ajusta-o no seu horário{{
                    withExternal ? '; uma atividade externa ajusta-se no perfil pedagógico do aluno' : ''
                }}.
            </p>
        </section>

        <section v-if="expected.length > 0" class="space-y-1 rounded-xl border border-border p-3 text-sm" data-testid="schedule-expected">
            <p class="font-medium">Coincidências esperadas</p>
            <ul class="list-disc space-y-0.5 pl-5 text-muted-foreground">
                <li v-for="(conflict, index) in expected" :key="index">{{ conflictSentence(conflict) }}</li>
            </ul>
            <p class="text-xs text-muted-foreground">Uma intervenção em contexto de sala decorre durante a aula, por natureza.</p>
        </section>

        <!-- Dias: lista no telemóvel; lado a lado em ecrã largo. -->
        <ol class="grid gap-3 lg:grid-cols-5" data-testid="schedule-days">
            <li
                v-for="day in schedule.days"
                :key="day.date"
                class="space-y-2 rounded-xl border p-3"
                :class="day.is_today ? 'border-primary' : 'border-border'"
                :aria-current="day.is_today ? 'date' : undefined"
                data-testid="schedule-day"
            >
                <h3 class="text-sm font-semibold">
                    {{ day.weekday_label }}, {{ dayMonth(day.date) }}
                    <span v-if="day.is_today" class="font-normal text-primary">· hoje</span>
                </h3>
                <p v-if="day.non_teaching" class="text-sm text-muted-foreground" data-testid="non-teaching-day">Dia não letivo.</p>
                <p v-else-if="day.items.length === 0" class="text-sm text-muted-foreground">Nada marcado.</p>
                <ul v-else class="space-y-2">
                    <li
                        v-for="item in day.items"
                        :key="item.key"
                        class="min-h-11 rounded-lg border-l-4 px-3 py-2 text-sm"
                        :class="[
                            item.type === 'lesson' ? 'border-l-slate-400 bg-muted/40' : item.type === 'external' ? 'border-l-emerald-500 bg-emerald-500/5' : 'border-l-primary bg-primary/5',
                            item.conflict ? 'ring-2 ring-amber-400' : '',
                        ]"
                        :data-type="item.type"
                        :data-conflict="item.conflict ? 'true' : undefined"
                        data-testid="schedule-item"
                    >
                        <p class="font-medium">
                            {{ item.starts_at }}–{{ item.ends_at }}
                            <span class="font-normal">· {{ item.type === 'lesson' ? `Aula de ${item.label}` : item.label }}</span>
                        </p>
                        <p class="text-xs text-muted-foreground">{{ item.detail }}</p>
                        <p v-if="item.conflict" class="flex items-center gap-1 text-xs font-medium text-amber-800 dark:text-amber-300">
                            <TriangleAlert class="size-3.5" aria-hidden="true" /> Sobrepõe-se a outra marcação
                        </p>
                        <p v-else-if="item.expected_overlap" class="text-xs text-muted-foreground">Coincide com a aula (esperado)</p>
                    </li>
                </ul>
            </li>
        </ol>

        <!-- O que falta: dito, não inventado. -->
        <section class="space-y-1 rounded-xl border border-border p-3 text-sm" data-testid="curricular-coverage">
            <h2 class="font-semibold">Sobre as aulas neste horário</h2>
            <p v-if="!schedule.curricular.has_classes" class="text-muted-foreground" data-testid="coverage-no-classes">
                O aluno não está inscrito em turmas desta organização nesta semana: só aparecem os apoios.
            </p>
            <p v-else-if="!schedule.curricular.available" class="text-muted-foreground" data-testid="coverage-unavailable">
                O horário das turmas não está disponível nesta organização: só aparecem os apoios.
            </p>
            <template v-else>
                <p v-if="schedule.curricular.shown.length > 0" class="text-muted-foreground" data-testid="coverage-shown">
                    Aulas das turmas que leciona: {{ schedule.curricular.shown.join('; ') }}.
                </p>
                <p v-if="schedule.curricular.times_only && schedule.curricular.times_only.length > 0" class="text-muted-foreground" data-testid="coverage-times-only">
                    Tempos das outras turmas do aluno, porque o acompanha: {{ schedule.curricular.times_only.join('; ') }}. Só o dia, a hora, a disciplina e a turma —
                    nada mais dessas turmas.
                </p>
                <div v-if="schedule.curricular.hidden.length > 0" class="space-y-1" data-testid="coverage-hidden">
                    <p>
                        O horário destas turmas não aparece: o aluno já não está nelas hoje, e só o leem os professores que as lecionam. As sobreposições com as
                        aulas delas não podem ser verificadas aqui:
                    </p>
                    <ul class="list-disc pl-5 text-muted-foreground">
                        <li v-for="(row, index) in schedule.curricular.hidden" :key="index">{{ row.label }} · {{ row.subject }} · {{ row.academic_year }}</li>
                    </ul>
                </div>
            </template>
            <p class="text-xs text-muted-foreground">
                As aulas vêm dos tempos do horário de cada turma; uma aula mudada só num dia não aparece aqui. Os apoios mostram a modalidade e o profissional, nunca o
                local. As atividades externas vêm do perfil pedagógico do aluno, quando têm dia e horas.
            </p>
        </section>
    </div>
</template>

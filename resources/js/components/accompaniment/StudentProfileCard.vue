<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { TriangleAlert } from '@lucide/vue';
import { computed } from 'vue';
import type { MeasureRow } from '@/components/accompaniment/MeasureList.vue';
import PedagogicalProfileSummary from '@/components/accompaniment/PedagogicalProfileSummary.vue';
import { Button } from '@/components/ui/button';
import { goalTitle, observationSummary } from '@/lib/studentGoals';
import type { StudentGoal } from '@/lib/studentGoals';
import { dayMonthYear, plural } from '@/lib/studentProfile';
import type { PedagogicalProfile, StudentProfile } from '@/lib/studentProfile';

/**
 * A FICHA INDIVIDUAL do aluno acompanhado (E13, contributo 1, decisão 5): a vista
 * transversal, só de leitura, no topo da página do aluno. Não lê nada de novo — resume os
 * blocos que a página já recebe pelas regras de sempre (StudentReadingTable) e o que o
 * servidor acrescenta para ela (`profile`: ano, potencialidades e interesses das turmas que
 * quem lê leciona, contagens do diário e o resumo do horário). Cada bloco leva ao sítio onde
 * o assunto se trata. Sem pontuações nem comparações: contagens são contagens.
 *
 * O PERFIL PEDAGÓGICO (§10.20) é a única parte que se edita a partir daqui: interesses,
 * potencialidades e atividades extraescolares do aluno, da organização. A caracterização de
 * cada turma continua ao lado, identificada pela turma.
 */
type ClassLike = { label: string; subject: string; grade_level?: string | null; current?: boolean };
type SupportLike = { weekday_label: string; start_time: string; end_time: string; modality_label: string | null; professional: string };
type InterventionLike = { occurs_on: string; observation: string | null; professional: string };
type AdaptationLike = { designation: string; scope: string };

const props = defineProps<{
    studentUlid: string;
    identification: string;
    pseudonym: string;
    classes: ClassLike[];
    measures: MeasureRow[];
    assessmentAdaptations: AdaptationLike[];
    goals: StudentGoal[];
    supports: SupportLike[];
    interventions: InterventionLike[];
    profile: StudentProfile;
    /** O perfil pedagógico (§10.20); ausente para quem não o lê. */
    pedagogicalProfile?: PedagogicalProfile | null;
}>();

const GOALS_SHOWN = 3;
const OBSERVATIONS_SHOWN = 2;

const currentClasses = computed(() => {
    const seen = new Set<string>();

    return props.classes
        .filter((row) => row.current !== false)
        .map((row) => `${row.label} · ${row.subject}`)
        .filter((label) => (seen.has(label) ? false : (seen.add(label), true)));
});

const inClass = computed(() => props.measures.map((measure) => measure.class_guidance ?? null).filter((text): text is string => text !== null && text.trim() !== ''));

const activeGoals = computed(() => props.goals.filter((goal) => goal.active && goal.status === 'in_progress'));

const recentObservations = computed(() => props.interventions.filter((row) => row.observation !== null && row.observation.trim() !== '').slice(0, OBSERVATIONS_SHOWN));

const diary = computed(() => props.profile.diary);

/** Uma secção recolhida (<details>) abre antes de o navegador lá chegar pela âncora. */
function reveal(id: string): void {
    const element = document.getElementById(id);

    if (element instanceof HTMLDetailsElement) {
        element.open = true;
    }
}
const schedule = computed(() => props.profile.schedule);
</script>

<template>
    <section class="space-y-4 rounded-xl border border-border p-4" aria-labelledby="student-profile-heading" data-testid="student-profile">
        <div class="space-y-0.5">
            <h2 id="student-profile-heading" class="text-base font-semibold">Ficha individual</h2>
            <p class="text-xs text-muted-foreground">Resumo só de leitura, com o que pode consultar sobre este aluno. Cada bloco abre o sítio onde o assunto se trata.</p>
        </div>

        <dl class="grid gap-4 text-sm sm:grid-cols-2">
            <div class="space-y-1" data-testid="profile-identification">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Identificação</dt>
                <dd>
                    <p class="font-medium">{{ identification }}</p>
                    <p v-if="identification !== pseudonym" class="text-xs text-muted-foreground">Pseudónimo {{ pseudonym }}</p>
                </dd>
            </div>

            <div class="space-y-1" data-testid="profile-classes">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Ano e turmas</dt>
                <dd>
                    <p v-if="profile.grade_levels_label" class="font-medium">{{ profile.grade_levels_label }}</p>
                    <p v-if="currentClasses.length === 0" class="text-muted-foreground">Sem inscrição em turmas desta organização.</p>
                    <p v-else>{{ currentClasses.join('; ') }}</p>
                </dd>
            </div>

            <div v-if="pedagogicalProfile" class="space-y-1 sm:col-span-2" data-testid="profile-pedagogical">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Perfil pedagógico</dt>
                <dd>
                    <PedagogicalProfileSummary :profile="pedagogicalProfile" />
                </dd>
            </div>

            <div class="space-y-1 sm:col-span-2" data-testid="profile-characterisation">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Potencialidades e interesses na caracterização das turmas</dt>
                <dd>
                    <p v-if="!profile.characterisation.teaches" class="text-muted-foreground">
                        Vêm da caracterização pedagógica, que é escrita e lida pelos professores das turmas do aluno.
                    </p>
                    <p v-else-if="profile.characterisation.rows.length === 0" class="text-muted-foreground">
                        A caracterização das suas turmas ainda não tem potencialidades nem interesses registados.
                    </p>
                    <ul v-else class="space-y-2">
                        <li v-for="(row, index) in profile.characterisation.rows" :key="index" class="space-y-0.5">
                            <p class="text-xs text-muted-foreground">{{ row.class_label }} · {{ row.subject }}</p>
                            <p v-if="row.strengths" class="whitespace-pre-line"><span class="font-medium">Potencialidades: </span>{{ row.strengths }}</p>
                            <p v-if="row.interests" class="whitespace-pre-line"><span class="font-medium">Interesses: </span>{{ row.interests }}</p>
                        </li>
                    </ul>
                </dd>
            </div>

            <div class="space-y-1" data-testid="profile-measures">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Medidas e adaptações</dt>
                <dd class="space-y-1">
                    <p v-if="measures.length === 0 && assessmentAdaptations.length === 0" class="text-muted-foreground">Sem medidas nem adaptações ativas.</p>
                    <template v-else>
                        <p>
                            {{ plural(measures.length, 'medida, estratégia ou adaptação ativa', 'medidas, estratégias ou adaptações ativas') }}<template
                                v-if="assessmentAdaptations.length > 0"
                                >; {{ plural(assessmentAdaptations.length, 'adaptação à avaliação', 'adaptações à avaliação') }}</template
                            >
                        </p>
                        <p v-for="(text, index) in inClass" :key="`in-class-${index}`" class="text-xs">
                            <span class="font-medium text-muted-foreground">Em aula: </span>{{ text }}
                        </p>
                        <p v-if="assessmentAdaptations.length > 0" class="text-xs">
                            <span class="font-medium text-muted-foreground">Na avaliação: </span>{{ assessmentAdaptations.map((row) => row.designation).join('; ') }}
                        </p>
                    </template>
                    <a href="#seccao-medidas" @click="reveal('seccao-medidas')" class="inline-flex min-h-11 items-center text-xs underline underline-offset-4">Ver medidas e adaptações</a>
                </dd>
            </div>

            <div class="space-y-1" data-testid="profile-goals">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Objetivos em curso</dt>
                <dd class="space-y-1">
                    <p v-if="activeGoals.length === 0" class="text-muted-foreground">Sem objetivos em curso.</p>
                    <ul v-else class="space-y-1">
                        <li v-for="goal in activeGoals.slice(0, GOALS_SHOWN)" :key="goal.ulid">
                            <Link :href="`/acompanhamento/objetivos/${goal.ulid}`" class="inline-flex min-h-11 items-center underline-offset-4 hover:underline">
                                {{ goalTitle(goal) }}
                            </Link>
                            <span v-if="goal.observations.length > 0" class="block text-xs text-muted-foreground">
                                Última observação {{ dayMonthYear(goal.observations[0].observed_on) }}<template v-if="observationSummary(goal.observations[0])">
                                    · {{ observationSummary(goal.observations[0]) }}</template
                                >
                            </span>
                            <span v-else class="block text-xs text-muted-foreground">Ainda sem observações.</span>
                        </li>
                    </ul>
                    <p v-if="activeGoals.length > GOALS_SHOWN" class="text-xs text-muted-foreground">e mais {{ activeGoals.length - GOALS_SHOWN }}</p>
                    <a href="#seccao-objetivos" @click="reveal('seccao-objetivos')" class="inline-flex min-h-11 items-center text-xs underline underline-offset-4">Ver objetivos</a>
                </dd>
            </div>

            <div class="space-y-1" data-testid="profile-supports">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Apoios</dt>
                <dd>
                    <p v-if="supports.length === 0" class="text-muted-foreground">Não participa em nenhum apoio do horário.</p>
                    <ul v-else class="space-y-0.5">
                        <li v-for="(row, index) in supports" :key="index">
                            <span class="font-medium">{{ row.weekday_label }}, {{ row.start_time }}–{{ row.end_time }}</span>
                            <span class="text-muted-foreground"><template v-if="row.modality_label"> · {{ row.modality_label }}</template> · {{ row.professional }}</span>
                        </li>
                    </ul>
                </dd>
            </div>

            <div class="space-y-1" data-testid="profile-schedule">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Horário desta semana</dt>
                <dd class="space-y-1">
                    <p>
                        {{ plural(schedule.lessons, 'aula', 'aulas') }} e {{ plural(schedule.supports, 'apoio', 'apoios')
                        }}<template v-if="schedule.external">; {{ plural(schedule.external, 'atividade externa', 'atividades externas') }}</template>
                    </p>
                    <p v-if="schedule.conflicts > 0" class="flex items-start gap-1.5 font-medium text-amber-800 dark:text-amber-300" data-testid="profile-schedule-conflicts">
                        <TriangleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        {{ schedule.conflicts === 1 ? '1 sobreposição a rever' : `${schedule.conflicts} sobreposições a rever` }}
                    </p>
                    <p v-if="schedule.hidden_classes > 0" class="text-xs text-muted-foreground">
                        Sem o horário de {{ plural(schedule.hidden_classes, 'turma que já não é atual', 'turmas que já não são atuais') }} para o aluno.
                    </p>
                    <Button as-child variant="outline" class="min-h-11">
                        <Link
                            :href="`/acompanhamento/alunos/${studentUlid}/horario`"
                            data-testid="open-schedule"
                        >
                            Abrir o horário do aluno
                        </Link>
                    </Button>
                </dd>
            </div>

            <div class="space-y-1 sm:col-span-2" data-testid="profile-diary">
                <dt class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Diário — últimos {{ diary.days }} dias</dt>
                <dd class="space-y-1">
                    <p v-if="diary.registered === 0" class="text-muted-foreground">Sem sessões registadas com o aluno nestes dias.</p>
                    <template v-else>
                        <p>
                            {{ plural(diary.registered, 'sessão registada', 'sessões registadas') }}: {{ plural(diary.done, 'realizada', 'realizadas') }},
                            {{ plural(diary.partial, 'parcialmente realizada', 'parcialmente realizadas') }} e {{ plural(diary.not_held, 'não realizada', 'não realizadas') }}.
                        </p>
                        <p class="text-xs text-muted-foreground">
                            Nas realizadas: presente em {{ diary.present }}, presença parcial em {{ diary.partial_presence }}, ausente em {{ diary.absent }}.
                            <template v-if="diary.last_on">Último registo a {{ dayMonthYear(diary.last_on) }}.</template>
                        </p>
                    </template>
                    <ul v-if="recentObservations.length > 0" class="space-y-1">
                        <li v-for="(row, index) in recentObservations" :key="index" class="rounded-md bg-muted/40 p-2 text-xs">
                            <span class="text-muted-foreground">{{ dayMonthYear(row.occurs_on) }} · {{ row.professional }} — </span>
                            <span class="whitespace-pre-line">{{ row.observation }}</span>
                        </li>
                    </ul>
                    <a href="#seccao-intervencoes" @click="reveal('seccao-intervencoes')" class="inline-flex min-h-11 items-center text-xs underline underline-offset-4">Ver intervenções realizadas</a>
                </dd>
            </div>
        </dl>
    </section>
</template>

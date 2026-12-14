<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref, useId } from 'vue';
import AdaptationExceptionsPanel from '@/components/interventions/AdaptationExceptionsPanel.vue';
import AdaptationGroups from '@/components/interventions/AdaptationGroups.vue';
import { adaptationsHeadline } from '@/lib/assessmentAdaptations';
import type { AssessmentAdaptations } from '@/lib/assessmentAdaptations';
import { PHASES } from '@/lib/collaborationRequests';

/**
 * «N alunos desta turma têm adaptações à avaliação em vigor a 14/01/2027».
 *
 * Um aviso discreto, recolhido por omissão, que se abre para a lista AGRUPADA POR ADAPTAÇÃO,
 * que é como se prepara um elemento. Só mostra DESIGNAÇÕES do catálogo e, numa adaptação
 * curricular, «Como se avalia» quando foi escrito: nunca o motivo, o objetivo, a descrição nem as
 * notas de revisão — esses ficam em Estratégias e Medidas. É uma leitura derivada das medidas
 * abertas e não se edita aqui.
 *
 * ARTICULAÇÃO (E14): quando o servidor o decide, um aluno traz `collaboration` — a ligação
 * «Pedir colaboração» (para quem pode pedir com esta turma como contexto) e o estado dos pedidos
 * que QUEM VÊ já fez a partir deste elemento (só a fase, o estado e a ligação; nunca texto). É
 * uma sugestão: a adaptação aplica-se haja ou não pedido, e a frase di-lo.
 */
const props = defineProps<{
    adaptations: AssessmentAdaptations;
}>();

const open = ref(false);
const listId = useId();

const headline = computed(() => adaptationsHeadline(props.adaptations));
const collaborating = computed(() => props.adaptations.students.filter((student) => student.collaboration !== undefined));

function heading(student: AssessmentAdaptations['students'][number]): string {
    return student.number === null ? student.name : `N.º ${student.number} · ${student.name}`;
}
</script>

<template>
    <section class="rounded-md border border-border bg-muted/30 text-sm print:hidden" data-testid="assessment-adaptations">
        <button
            type="button"
            class="flex min-h-11 w-full items-center justify-between gap-3 px-3 py-2 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :aria-expanded="open"
            :aria-controls="listId"
            @click="open = !open"
        >
            <span>{{ headline }}</span>
            <span class="text-xs text-muted-foreground" aria-hidden="true">{{ open ? 'Ocultar' : 'Ver' }}</span>
        </button>

        <div v-if="open" :id="listId" class="space-y-3 border-t border-border px-3 py-3">
            <AdaptationGroups v-if="adaptations.by_adaptation.length > 0" :groups="adaptations.by_adaptation" />

            <Link
                v-if="adaptations.sheet_href"
                :href="adaptations.sheet_href"
                class="inline-flex min-h-11 items-center text-sm text-primary underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                data-testid="preparation-sheet-link"
                >Folha de preparação</Link
            >

            <AdaptationExceptionsPanel v-if="adaptations.exceptions" :exceptions="adaptations.exceptions" />

            <div v-if="collaborating.length > 0" class="space-y-2 border-t border-border pt-3">
                <p class="text-xs font-medium text-muted-foreground">Colaboração na aplicação</p>
                <ul class="space-y-1">
                    <li v-for="(student, index) in collaborating" :key="index" class="flex flex-wrap items-center gap-x-4" data-testid="adaptation-collaboration">
                        <span class="break-words">{{ heading(student) }}</span>
                        <Link
                            v-for="(request, position) in student.collaboration!.requests"
                            :key="position"
                            :href="request.href"
                            class="inline-flex min-h-11 items-center gap-2 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            data-testid="adaptation-request"
                        >
                            <span class="rounded-full border px-2 py-0.5 text-xs font-medium" :class="PHASES[request.phase].tone">{{ PHASES[request.phase].label }}</span>
                            <span class="text-xs text-muted-foreground">{{ request.status_label }}<template v-if="request.counterpart"> · {{ request.counterpart }}</template></span>
                            <span class="text-primary underline underline-offset-4">Ver pedido</span>
                        </Link>
                        <Link
                            v-if="student.collaboration!.request_href"
                            :href="student.collaboration!.request_href"
                            class="inline-flex min-h-11 items-center text-sm text-primary underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            :aria-label="`Pedir colaboração para ${student.name}`"
                            data-testid="adaptation-request-new"
                            >Pedir colaboração</Link
                        >
                    </li>
                </ul>
                <p class="text-xs text-muted-foreground" data-testid="adaptation-independence">
                    As adaptações aplicam-se independentemente da resposta a um pedido de colaboração: o pedido serve só para articular a sua aplicação com outro profissional.
                </p>
            </div>

            <p class="text-xs text-muted-foreground">
                Derivado das medidas planeadas ou em curso em Estratégias e Medidas, à data do elemento. Não entra em nenhum cálculo.
            </p>
        </div>
    </section>
</template>

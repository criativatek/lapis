<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { PHASES } from '@/lib/collaborationRequests';
import type { RequestPhase } from '@/lib/collaborationRequests';

/**
 * «N alunos desta turma têm adaptações à avaliação».
 *
 * Um aviso discreto, recolhido por omissão, que se abre para a lista
 * (aluno → designações). Só mostra DESIGNAÇÕES do catálogo: nunca o motivo, o
 * objetivo, a descrição nem as notas de revisão — esses ficam em Estratégias e
 * Medidas. É uma leitura derivada das medidas abertas e não se edita aqui.
 *
 * ARTICULAÇÃO (E14): quando o servidor o decide (área «Educação Especial e Inclusão»
 * concedida), um aluno traz `collaboration` — a ligação «Pedir colaboração» (para quem pode
 * pedir com esta turma como contexto) e o estado dos pedidos que QUEM VÊ já fez a partir
 * deste elemento (só a fase, o estado e a ligação; nunca texto). É uma sugestão: a adaptação
 * aplica-se haja ou não pedido, e a frase di-lo. Sem `collaboration` o aviso é o de sempre.
 */
export type AdaptationCollaboration = {
    request_href: string | null;
    /** `counterpart`: só nos pedidos diretos a um colega noutra conta (0.260.0) — o nome do colega. */
    requests: { href: string; status_label: string; phase: RequestPhase; counterpart?: string }[];
};

export type AssessmentAdaptations = {
    count: number;
    students: { number: number | null; name: string; adaptations: string[]; collaboration?: AdaptationCollaboration }[];
    class_wide: string[];
};

const props = defineProps<{
    adaptations: AssessmentAdaptations;
}>();

const open = ref(false);

const headline = computed(() => {
    const { count, class_wide: classWide } = props.adaptations;

    if (count === 0) {
        return 'Esta turma tem adaptações à avaliação para toda a turma';
    }

    const students = count === 1 ? '1 aluno desta turma tem adaptações à avaliação' : `${count} alunos desta turma têm adaptações à avaliação`;

    return classWide.length > 0 ? `${students}, e há adaptações para toda a turma` : students;
});

const hasCollaboration = computed(() => props.adaptations.students.some((student) => student.collaboration !== undefined));

function heading(student: AssessmentAdaptations['students'][number]): string {
    return student.number === null ? student.name : `N.º ${student.number} · ${student.name}`;
}
</script>

<template>
    <section class="rounded-md border border-border bg-muted/30 text-sm print:hidden" data-testid="assessment-adaptations">
        <button
            type="button"
            class="flex min-h-11 w-full items-center justify-between gap-3 px-3 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :aria-expanded="open"
            aria-controls="assessment-adaptations-list"
            @click="open = !open"
        >
            <span>{{ headline }}</span>
            <span class="text-xs text-muted-foreground" aria-hidden="true">{{ open ? 'Ocultar' : 'Ver' }}</span>
        </button>

        <div v-if="open" id="assessment-adaptations-list" class="space-y-3 border-t border-border px-3 py-3">
            <p v-if="adaptations.class_wide.length > 0" class="text-sm">
                <span class="font-medium">Para toda a turma:</span>
                {{ adaptations.class_wide.join('; ') }}
            </p>
            <ul v-if="adaptations.students.length > 0" class="space-y-2">
                <li v-for="(student, index) in adaptations.students" :key="index">
                    <p class="font-medium break-words">{{ heading(student) }}</p>
                    <p class="text-muted-foreground">{{ student.adaptations.join('; ') }}</p>
                    <div v-if="student.collaboration" class="flex flex-wrap items-center gap-x-4" data-testid="adaptation-collaboration">
                        <Link
                            v-for="(request, position) in student.collaboration.requests"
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
                            v-if="student.collaboration.request_href"
                            :href="student.collaboration.request_href"
                            class="inline-flex min-h-11 items-center text-sm text-primary underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            data-testid="adaptation-request-new"
                            >Pedir colaboração</Link
                        >
                    </div>
                </li>
            </ul>
            <p v-if="hasCollaboration" class="text-xs text-muted-foreground" data-testid="adaptation-independence">
                As adaptações aplicam-se independentemente da resposta a um pedido de colaboração: o pedido serve só para articular a sua aplicação com outro profissional.
            </p>
            <p class="text-xs text-muted-foreground">
                Derivado das medidas planeadas ou em curso em Estratégias e Medidas. Só as designações.
            </p>
        </div>
    </section>
</template>

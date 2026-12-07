<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import FormerStudentsPanel from '@/components/classes/FormerStudentsPanel.vue';
import type { ExceptionHistoryEntry, FormerStudent } from '@/components/classes/FormerStudentsPanel.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';

/**
 * «Autorizações excecionais» de uma turma, para o responsável da instituição
 * (E09): a porta por onde autoriza ou retira avaliações após a saída, reativa
 * uma inscrição e indica a data de saída numa turma que pode não lecionar.
 *
 * DECIDIR ≠ CONSULTAR. Esta página mostra só o que é preciso para decidir:
 * a turma, os alunos que saíram (nome, número, estado, data de saída,
 * autorização atual) e o histórico das exceções. Nunca notas, classificações,
 * registos nem notas do professor (EnrollmentExceptionController::index).
 */
defineProps<{
    schoolClass: { ulid: string; label: string; subject: string | null; academic_year: string };
    formerStudents: FormerStudent[];
    history: ExceptionHistoryEntry[];
}>();
</script>

<template>
    <Head :title="`Autorizações excecionais — ${schoolClass.label}`" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <div>
            <Heading
                :title="`Autorizações excecionais — ${schoolClass.label}`"
                :description="[schoolClass.subject, schoolClass.academic_year].filter(Boolean).join(' · ')"
            />
            <Link href="/retificacoes" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline">
                ← Retificações
            </Link>
        </div>

        <p class="text-sm text-muted-foreground">
            Aqui decide sobre os alunos que já não integram a turma: autorizar ou retirar avaliações após a saída,
            reativar a inscrição e indicar a data de saída. As autorizações exigem uma justificação; tudo fica registado.
        </p>

        <EmptyState v-if="formerStudents.length === 0 && history.length === 0" title="Nenhum aluno saiu desta turma." />

        <FormerStudentsPanel
            v-else
            :class-ulid="schoolClass.ulid"
            :students="formerStudents"
            :can-grant="true"
            :history="history"
        />
    </div>
</template>

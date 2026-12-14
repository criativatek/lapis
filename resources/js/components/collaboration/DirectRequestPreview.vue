<script setup lang="ts">
import { shortDate } from '@/lib/collaborationRequests';

/**
 * «O QUE A OUTRA PESSOA VAI LER» — a pré-visualização de um pedido direto a um colega noutra
 * conta, antes de enviar (docs/colaboracao-entre-contas-pessoais.md, secção 4). A mesma no
 * formulário a partir de uma relação (DirectRequestForm) e no formulário a partir de um aluno
 * (RequestForm, destinatário «Colega no Lapispro», 0.260.0).
 *
 * É SÓ ISTO: o tipo, a identificação mínima do aluno (ou nenhuma), os textos, o prazo e o
 * momento. Nenhuma ficha, turma, avaliação, medida ou elemento de avaliação viaja.
 */
defineProps<{
    colleague: string | null;
    kindLabel: string;
    studentLabel: string | null;
    purpose: string;
    observations: string;
    strategiesTried: string;
    dueOn: string;
    momentLabel?: string | null;
}>();
</script>

<template>
    <section class="space-y-2 rounded-lg border border-dashed border-border p-3" data-testid="direct-preview">
        <h2 class="text-sm font-medium">O que {{ colleague ?? 'a outra pessoa' }} vai ler</h2>
        <dl class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[10rem_1fr]">
            <dt class="text-muted-foreground">Tipo</dt>
            <dd>{{ kindLabel }}</dd>
            <dt class="text-muted-foreground">Aluno</dt>
            <dd data-testid="preview-student">{{ studentLabel && studentLabel.trim() !== '' ? studentLabel.trim() : 'Sem aluno associado' }}</dd>
            <dt class="text-muted-foreground">Finalidade</dt>
            <dd class="whitespace-pre-line" data-testid="preview-purpose">{{ purpose.trim() || '—' }}</dd>
            <template v-if="observations.trim() !== ''">
                <dt class="text-muted-foreground">Observações</dt>
                <dd class="whitespace-pre-line">{{ observations.trim() }}</dd>
            </template>
            <template v-if="strategiesTried.trim() !== ''">
                <dt class="text-muted-foreground">Estratégias já tentadas</dt>
                <dd class="whitespace-pre-line">{{ strategiesTried.trim() }}</dd>
            </template>
            <template v-if="dueOn !== ''">
                <dt class="text-muted-foreground">Prazo</dt>
                <dd>{{ shortDate(dueOn) }}</dd>
            </template>
            <template v-if="momentLabel">
                <dt class="text-muted-foreground">Momento</dt>
                <dd data-testid="preview-moment">{{ momentLabel }}</dd>
            </template>
        </dl>
        <p class="text-xs text-muted-foreground">
            É só isto. Nenhuma ficha, turma, avaliação ou registo seu chega à outra conta. O aviso por email que a pessoa recebe não leva nada deste texto.
        </p>
    </section>
</template>

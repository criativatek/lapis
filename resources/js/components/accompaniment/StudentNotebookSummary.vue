<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { NotebookPen } from '@lucide/vue';
import { notebookDate, scopeBadgeClass } from '@/lib/studentNotebook';
import type { NotebookSummary } from '@/lib/studentNotebook';

/**
 * A CADERNETA PEDAGÓGICA do aluno, em resumo (§10.21): os registos mais recentes que quem lê
 * pode ler, cada um com o autor, a data, o contexto e com quem foi partilhado, e as portas
 * para registar e para a caderneta inteira. O servidor só o envia a quem abre a caderneta.
 *
 * Usa-se na ficha do aluno acompanhado e na «Evolução do aluno» da turma.
 */
withDefaults(
    defineProps<{
        notebook: NotebookSummary;
        /** `section`: um bloco com moldura (Evolução); `inline`: dentro de uma secção da ficha. */
        variant?: 'section' | 'inline';
    }>(),
    { variant: 'inline' },
);
</script>

<template>
    <component
        :is="variant === 'section' ? 'section' : 'div'"
        :class="variant === 'section' ? 'space-y-3 rounded-xl border border-border p-4' : 'space-y-3'"
        :aria-labelledby="variant === 'section' ? 'student-notebook-heading' : undefined"
        data-testid="student-notebook-summary"
    >
        <div class="space-y-0.5">
            <h2 v-if="variant === 'section'" id="student-notebook-heading" class="text-base font-semibold">Caderneta pedagógica</h2>
            <p class="text-xs text-muted-foreground">
                Anotações rápidas sobre o aluno. Cada registo diz com quem foi partilhado; nada é partilhado sem o autor o escolher.
            </p>
        </div>

        <p v-if="notebook.latest.length === 0" class="text-sm text-muted-foreground" data-testid="student-notebook-empty">Ainda não há registos que possas ler.</p>

        <ul v-else class="divide-y divide-border">
            <li v-for="entry in notebook.latest" :key="entry.ulid" class="space-y-1 py-2 text-sm" data-testid="student-notebook-latest">
                <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span class="font-medium">{{ entry.kind_label }}</span>
                    <span class="text-muted-foreground">· {{ notebookDate(entry.occurred_on) }} · {{ entry.author }}</span>
                    <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs" :class="scopeBadgeClass(entry.scope)">{{ entry.scope_label }}</span>
                </p>
                <p class="line-clamp-3 whitespace-pre-line [overflow-wrap:anywhere]">{{ entry.body }}</p>
            </li>
        </ul>

        <div class="flex flex-wrap gap-2">
            <Link
                v-if="notebook.can_write"
                :href="`${notebook.href}#novo-registo`"
                class="inline-flex min-h-11 items-center gap-1.5 rounded-md border border-primary px-3 text-sm font-medium text-primary hover:bg-primary/5"
                data-testid="student-notebook-new"
            >
                <NotebookPen class="size-4" aria-hidden="true" />
                Novo registo
            </Link>
            <Link :href="notebook.href" class="inline-flex min-h-11 items-center px-1 text-sm underline underline-offset-4" data-testid="student-notebook-open">
                Abrir a caderneta ({{ notebook.count }})
            </Link>
        </div>
    </component>
</template>

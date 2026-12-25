<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import EmptyState from '@/components/EmptyState.vue';

/**
 * «Registar» — a escolha do atalho do telemóvel (/registar). Só aparece quando
 * a turma não é inequívoca (ou quando se pediu para mudar). Cada linha é UM
 * alvo de toque grande, a largura toda, para se usar com uma mão. Nada de
 * alunos nesta página: só turmas, disciplinas e horas.
 */
type QuickLesson = {
    ulid: string;
    label: string;
    subject: string;
    starts_at: string;
    ends_at: string | null;
    current: boolean;
    href: string;
};

type QuickClass = {
    ulid: string;
    label: string;
    subject: string;
    href: string;
};

defineProps<{
    lessonsAvailable: boolean;
    lessons: QuickLesson[];
    classes: QuickClass[];
}>();

const itemClass =
    'flex min-h-12 w-full items-center gap-3 rounded-xl border border-border bg-card px-4 py-3 text-left hover:bg-accent focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';
</script>

<template>
    <Head title="Registar" />

    <div class="mx-auto w-full max-w-xl space-y-6 p-4">
        <h1 class="text-xl font-semibold">Registar</h1>

        <EmptyState v-if="classes.length === 0" title="Ainda não tem turmas onde possa registar." data-test="quick-empty">
            <template #action>
                <Link href="/classes" class="inline-flex min-h-12 items-center rounded-xl px-4 font-medium text-primary hover:underline" data-test="quick-classes-link">Ver turmas</Link>
            </template>
        </EmptyState>

        <template v-else>
            <section v-if="lessonsAvailable && lessons.length > 0" aria-labelledby="quick-lessons-heading" class="space-y-2">
                <h2 id="quick-lessons-heading" class="text-sm font-medium text-muted-foreground">Aulas de agora e de hoje</h2>
                <ul class="space-y-2">
                    <li v-for="lesson in lessons" :key="lesson.ulid">
                        <Link :href="lesson.href" :class="[itemClass, lesson.current ? 'border-primary' : '']" data-test="quick-lesson">
                            <span class="w-24 shrink-0 text-sm tabular-nums text-muted-foreground">
                                {{ lesson.starts_at }}<template v-if="lesson.ends_at">–{{ lesson.ends_at }}</template>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium">{{ lesson.label }}</span>
                                <span class="block truncate text-sm text-muted-foreground">{{ lesson.subject }}</span>
                            </span>
                            <span v-if="lesson.current" class="shrink-0 rounded-full bg-primary px-2 py-0.5 text-xs font-medium text-primary-foreground" data-test="quick-now">Agora</span>
                            <ChevronRight class="size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
                        </Link>
                    </li>
                </ul>
            </section>

            <section aria-labelledby="quick-classes-heading" class="space-y-2">
                <h2 id="quick-classes-heading" class="text-sm font-medium text-muted-foreground">Turmas</h2>
                <ul class="space-y-2">
                    <li v-for="schoolClass in classes" :key="schoolClass.ulid">
                        <Link :href="schoolClass.href" :class="itemClass" data-test="quick-class">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium">{{ schoolClass.label }}</span>
                                <span class="block truncate text-sm text-muted-foreground">{{ schoolClass.subject }}</span>
                            </span>
                            <ChevronRight class="size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
                        </Link>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>

<script lang="ts">
export type RightNowLesson = {
    key: string;
    start_time: string;
    end_time: string | null;
    group_label: string | null;
    number: string | null;
    outcome_label: string | null;
    state: 'done' | 'pending' | 'current' | 'upcoming' | 'unopened';
    opened: boolean;
    href: string;
};

export type RightNow = {
    lessons: RightNowLesson[];
    summaries: { count: number; href: string } | null;
    corrections: {
        ulid: string;
        title: string;
        pending_students: number;
        href: string;
    }[];
    more_corrections: number;
    classifications: {
        proposed: number;
        confirmed: number;
        href: string;
    } | null;
};
</script>

<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * «Agora nesta turma»: o que há para fazer nesta turma hoje. Uma linha por
 * facto, uma só ação principal (a primeira), nenhum nome de aluno.
 */
const props = defineProps<{ rightNow: RightNow }>();

type Row = {
    key: string;
    title: string;
    detail: string;
    action: string;
    href: string;
    /** Há trabalho aqui: pode ser a ação principal. */
    pending: boolean;
};

const lessonDetail: Record<RightNowLesson['state'], string> = {
    done: 'Sumário registado',
    pending: 'Sumário por registar',
    current: 'A decorrer',
    upcoming: 'Ainda não começou',
    unopened: 'Terminada, ainda por abrir',
};

const plural = (count: number, one: string, many: string): string =>
    `${count} ${count === 1 ? one : many}`;

const rows = computed<Row[]>(() => {
    const { lessons, summaries, corrections, classifications } = props.rightNow;

    const list: Row[] = lessons.map((lesson) => ({
        key: lesson.key,
        title: `Aula de hoje às ${lesson.start_time}${lesson.group_label ? ` · ${lesson.group_label}` : ''}${lesson.number ? ` · lição n.º ${lesson.number}` : ''}`,
        detail:
            lesson.outcome_label && lesson.state === 'done'
                ? lesson.outcome_label
                : lessonDetail[lesson.state],
        action: lesson.opened ? 'Abrir a aula' : 'Ver a semana',
        href: lesson.href,
        pending: lesson.state !== 'done',
    }));

    for (const correction of corrections) {
        list.push({
            key: correction.ulid,
            title: correction.title,
            detail: `Em correção · ${plural(correction.pending_students, 'aluno por corrigir', 'alunos por corrigir')}`,
            action: 'Corrigir',
            href: correction.href,
            pending: true,
        });
    }

    if (summaries) {
        list.push({
            key: 'summaries',
            title: plural(
                summaries.count,
                'aula anterior sem sumário',
                'aulas anteriores sem sumário',
            ),
            detail: 'A ligação abre a semana mais antiga',
            action: 'Registar sumários',
            href: summaries.href,
            pending: true,
        });
    }

    if (classifications) {
        const parts = [
            classifications.proposed > 0
                ? `${classifications.proposed} por confirmar`
                : null,
            classifications.confirmed > 0
                ? `${classifications.confirmed} por publicar`
                : null,
        ].filter(Boolean);

        list.push({
            key: 'classifications',
            title: 'Classificações',
            detail: parts.join(' · '),
            action: 'Ver classificações',
            href: classifications.href,
            pending: true,
        });
    }

    return list;
});

const primaryKey = computed(() => rows.value.find((row) => row.pending)?.key);
</script>

<template>
    <section
        aria-labelledby="class-right-now-title"
        class="rounded-lg border border-border bg-card p-4"
        data-test="class-right-now"
    >
        <h2 id="class-right-now-title" class="text-sm font-semibold">
            Agora nesta turma
        </h2>

        <p
            v-if="rows.length === 0"
            class="mt-1 text-sm text-muted-foreground"
            data-test="right-now-empty"
        >
            Sem aulas hoje nem trabalho por concluir registado no Lapispro.
        </p>

        <ul v-else class="mt-1 divide-y divide-border">
            <li
                v-for="row in rows"
                :key="row.key"
                class="flex flex-wrap items-center justify-between gap-2 py-2"
            >
                <div class="min-w-0">
                    <p class="text-sm font-medium break-words">
                        {{ row.title }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ row.detail }}
                    </p>
                </div>
                <Button
                    as-child
                    :variant="row.key === primaryKey ? 'default' : 'outline'"
                    size="sm"
                    class="min-h-11 md:min-h-9"
                >
                    <Link :href="row.href">{{ row.action }}</Link>
                </Button>
            </li>
        </ul>

        <p
            v-if="rightNow.more_corrections > 0"
            class="pt-1 text-xs text-muted-foreground"
        >
            E mais
            {{
                plural(
                    rightNow.more_corrections,
                    'elemento em correção',
                    'elementos em correção',
                )
            }}.
        </p>
    </section>
</template>

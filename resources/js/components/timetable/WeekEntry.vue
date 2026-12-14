<script setup lang="ts">
import { BookOpen, CalendarDays, HandHeart, TreePine, TriangleAlert } from '@lucide/vue';
import { computed } from 'vue';

/**
 * Um bloco da grelha que não é do `TimetableBlock`: as marcações do horário do aluno e, em
 * «Horários e apoios», o que o professor tem além dos apoios. O TIPO DIZ-SE TRÊS VEZES — ícone,
 * traço da margem e palavra —, nunca só pela cor.
 */
export type EntryKind = 'lesson' | 'support' | 'activity' | 'external';

const props = defineProps<{
    kind: EntryKind;
    startsAt: string;
    endsAt: string;
    title: string;
    detail?: string | null;
    /** Sobrepõe-se a outra marcação, e é para rever. */
    conflict?: boolean;
    /** Coincide por natureza (intervenção em contexto de sala). */
    expected?: boolean;
}>();

defineEmits<{ select: [] }>();

const STYLE: Record<EntryKind, { icon: typeof BookOpen; word: string; classes: string }> = {
    lesson: { icon: BookOpen, word: 'Aula', classes: 'border-l-slate-400 bg-muted/40' },
    support: { icon: HandHeart, word: 'Apoio', classes: 'border-l-primary bg-primary/5' },
    activity: { icon: CalendarDays, word: 'Outra atividade', classes: 'border-dashed border-l-muted-foreground/60 bg-muted/20' },
    external: { icon: TreePine, word: 'Atividade externa', classes: 'border-dotted border-l-emerald-500 bg-emerald-500/5' },
};

const style = computed(() => STYLE[props.kind]);
/** «Apoio individual» já diz que é um apoio. */
const showsWord = computed(() => !props.title.toLowerCase().startsWith(style.value.word.toLowerCase()));
</script>

<template>
    <button
        type="button"
        class="flex h-full w-full flex-col items-start overflow-hidden border-l-4 px-1.5 py-1 text-left text-xs outline-none hover:brightness-95 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
        :class="[style.classes, conflict ? 'ring-2 ring-amber-400 ring-inset' : '']"
        :title="`${startsAt}–${endsAt} · ${title}${detail ? ` · ${detail}` : ''}`"
        :data-kind="kind"
        :data-conflict="conflict ? 'true' : undefined"
        data-testid="week-entry"
        @click="$emit('select')"
    >
        <span class="flex w-full items-center gap-1 font-medium whitespace-nowrap tabular-nums">
            <component :is="style.icon" class="size-3.5 shrink-0" aria-hidden="true" />
            {{ startsAt }}–{{ endsAt }}
            <TriangleAlert v-if="conflict" class="ml-auto size-3.5 shrink-0 text-amber-700 dark:text-amber-300" aria-hidden="true" />
        </span>
        <span class="w-full text-sm leading-4.5 font-medium wrap-anywhere"><span v-if="showsWord" class="sr-only">{{ style.word }}: </span>{{ title }}</span>
        <span v-if="detail" class="w-full text-muted-foreground wrap-anywhere">{{ detail }}</span>
        <span v-if="conflict" class="sr-only">Sobrepõe-se a outra marcação.</span>
        <span v-else-if="expected" class="text-muted-foreground">Coincide com a aula (esperado)</span>
    </button>
</template>

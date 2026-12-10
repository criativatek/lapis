<script setup lang="ts">
import { Pencil } from '@lucide/vue';
import { computed } from 'vue';
import ActivitySessionStatePill from '@/components/activity-sessions/ActivitySessionStatePill.vue';
import { Button } from '@/components/ui/button';
import { activitySessionDateLabel } from '@/lib/activitySessions';
import type { SupportSessionItem } from '@/lib/activitySessions';
import { capitalizeFirst } from '@/lib/text';

/**
 * O CARTÃO DE UMA SESSÃO DE APOIO no diário (E13, incremento D): a hora, o apoio,
 * a modalidade, o estado e os alunos — e, enquanto a sessão está por registar, o
 * botão que a regista num toque («Realizada — todos presentes»). «Detalhes» abre
 * o formulário completo. Alvos de 44 px; nada de rolagem horizontal.
 */
const props = defineProps<{
    session: SupportSessionItem;
    /** Mostrar a data (listas que não são só de hoje). */
    showDate?: boolean;
    /** O registo rápido não se oferece em acesso técnico. */
    readOnly?: boolean;
}>();

defineEmits<{ open: []; quick: [] }>();

const canQuick = computed(
    () =>
        !props.readOnly &&
        props.session.status === 'planned' &&
        props.session.registrable,
);
const names = computed(() =>
    props.session.participants.map((participant) => participant.identification).join(', '),
);
const absent = computed(
    () => props.session.participants.filter((participant) => participant.presence === 'absent').length,
);
</script>

<template>
    <article
        class="space-y-3 rounded-xl border border-border bg-background p-3"
        data-testid="support-session-card"
        :data-key="session.key"
    >
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0 space-y-0.5">
                <p class="text-sm font-semibold wrap-anywhere">{{ session.title }}</p>
                <p class="text-xs text-muted-foreground">
                    <template v-if="showDate">{{ capitalizeFirst(activitySessionDateLabel(session.occurs_on)) }} · </template>
                    {{ session.start_time }}–{{ session.end_time }}
                    <template v-if="session.modality_label"> · {{ session.modality_label }}</template>
                    <template v-if="session.location"> · {{ session.location }}</template>
                </p>
            </div>
            <ActivitySessionStatePill
                :presentation="session.presentation"
                :label="session.presentation_label"
                size="sm"
            />
        </div>

        <p v-if="names" class="text-sm wrap-anywhere" data-testid="support-card-students">
            {{ names }}
        </p>
        <p v-if="session.tags && session.tags.length > 0" class="text-xs text-muted-foreground wrap-anywhere" data-testid="support-card-tags">
            {{ session.tags.map((tag) => tag.label).join(' · ') }}
        </p>
        <p v-if="absent > 0" class="text-xs text-muted-foreground" data-testid="support-card-absences">
            {{ absent === 1 ? '1 ausência' : `${absent} ausências` }}
        </p>
        <p v-if="session.not_held_reason_label" class="text-xs text-muted-foreground">
            Não realizada: {{ session.not_held_reason_label }}
        </p>
        <p v-if="session.rescheduled_to" class="text-xs text-muted-foreground">
            Reagendada para {{ activitySessionDateLabel(session.rescheduled_to.date) }}.
        </p>

        <div class="flex flex-wrap gap-2">
            <Button
                v-if="canQuick"
                type="button"
                class="min-h-11 flex-1 sm:flex-none"
                data-testid="support-quick-done"
                @click="$emit('quick')"
            >
                {{ session.participants.length > 0 ? 'Realizada — todos presentes' : 'Realizada' }}
            </Button>
            <Button
                type="button"
                variant="outline"
                class="min-h-11"
                data-testid="support-open"
                @click="$emit('open')"
            >
                <Pencil class="size-4" aria-hidden="true" />
                Detalhes
            </Button>
        </div>
    </article>
</template>

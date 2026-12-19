<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { BookOpen, CalendarClock } from '@lucide/vue';
import { computed } from 'vue';
import ActivitySessionStatePill from '@/components/activity-sessions/ActivitySessionStatePill.vue';
import SupportSessionForm from '@/components/activity-sessions/SupportSessionForm.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { activitySessionDateLabel } from '@/lib/activitySessions';
import type { SupportOption, SupportSessionItem } from '@/lib/activitySessions';
import type { DiaryTagLibrary } from '@/lib/diaryTags';
import { capitalizeFirst } from '@/lib/text';

/**
 * O diálogo de uma sessão de apoio: a casca do formulário do diário. No telemóvel
 * ocupa o ecrã (altura máxima, rolagem só na vertical); a lógica vive em
 * SupportSessionForm. O mesmo no Diário, na Visão geral, no Horário e em Aulas e
 * Sumários (decisão de 2026-12-09): o professor nunca muda de área para registar
 * a mesma sessão.
 */
const props = defineProps<{
    open: boolean;
    session: SupportSessionItem | null;
    reasons: SupportOption[];
    /** No Horário: o bloco ainda existe e pode ser editado a partir daqui. */
    canEditSchedule?: boolean;
    /** As etiquetas do diário de quem regista (decisão 4). */
    library?: DiaryTagLibrary | null;
    /** Uma ligação discreta ao Diário dessa semana (só navegação; nunca no próprio Diário). */
    diaryLink?: boolean;
}>();

const emit = defineEmits<{ 'update:open': [value: boolean]; 'edit-schedule': [] }>();

const description = computed(() => {
    const session = props.session;

    if (session === null) {
        return '';
    }

    return [
        capitalizeFirst(activitySessionDateLabel(session.occurs_on)),
        `${session.start_time}–${session.end_time}`,
        session.modality_label,
        session.location,
    ]
        .filter((part) => part !== null && part !== '')
        .join(' · ');
});
</script>

<template>
    <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
        <DialogContent
            class="max-h-[92vh] w-[calc(100vw-1rem)] max-w-xl overflow-x-hidden overflow-y-auto p-4 sm:p-6"
            data-testid="support-session-dialog"
        >
            <DialogHeader v-if="session">
                <DialogTitle class="wrap-anywhere">{{ session.title }}</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
                <div class="flex flex-wrap items-center gap-2">
                    <ActivitySessionStatePill
                        :presentation="session.presentation"
                        :label="session.presentation_label"
                    />
                    <span
                        v-if="session.not_held_reason_label"
                        class="text-sm text-muted-foreground"
                        data-testid="support-reason-label"
                        >{{ session.not_held_reason_label }}</span
                    >
                </div>
            </DialogHeader>

            <SupportSessionForm
                v-if="session"
                :session="session"
                :reasons="reasons"
                :library="library ?? null"
                @saved="emit('update:open', false)"
            />

            <Link
                v-if="session && diaryLink"
                :href="`/acompanhamento/diario?week=${session.occurs_on}`"
                class="inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-muted-foreground underline-offset-4 hover:underline"
                data-testid="support-session-diary-link"
            >
                <BookOpen class="size-4" aria-hidden="true" />
                Ver no Diário
            </Link>

            <button
                v-if="session && canEditSchedule"
                type="button"
                class="inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-muted-foreground underline-offset-4 hover:underline"
                data-testid="support-session-edit-schedule"
                @click="emit('edit-schedule')"
            >
                <CalendarClock class="size-4" aria-hidden="true" />
                Editar horário
            </button>
        </DialogContent>
    </Dialog>
</template>

<script setup lang="ts">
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
import { capitalizeFirst } from '@/lib/text';

/**
 * O diálogo de uma sessão de apoio: a casca do formulário do diário. No telemóvel
 * ocupa o ecrã (altura máxima, rolagem só na vertical); a lógica vive em
 * SupportSessionForm.
 */
const props = defineProps<{
    open: boolean;
    session: SupportSessionItem | null;
    reasons: SupportOption[];
}>();

const emit = defineEmits<{ 'update:open': [value: boolean] }>();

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
                @saved="emit('update:open', false)"
            />
        </DialogContent>
    </Dialog>
</template>

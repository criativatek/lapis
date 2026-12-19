<script setup lang="ts">
import { computed } from 'vue';
import ActivitySessionDialog from '@/components/activity-sessions/ActivitySessionDialog.vue';
import SupportSessionDialog from '@/components/activity-sessions/SupportSessionDialog.vue';
import { isSupportSession } from '@/lib/activitySessions';
import type { ActivitySessionItem, SupportOption, SupportSessionItem } from '@/lib/activitySessions';
import type { DiaryTagLibrary } from '@/lib/diaryTags';

/**
 * QUE REGISTO SE ABRE para a sessão de uma «outra atividade» no Horário e em
 * Aulas e Sumários (decisão de 2026-12-09):
 *
 *  - um APOIO COM PARTICIPANTES (a linha veio do servidor já com o que o Diário
 *    precisa, `is_support`) abre o MESMO registo do Diário — SupportSessionDialog,
 *    o mesmo pedido, a mesma ação, nenhuma segunda implementação;
 *  - qualquer outra atividade abre o diálogo de sempre, exatamente como era.
 *
 * O servidor só envia a linha de apoio com o módulo do Acompanhamento; sem ele a
 * sessão chega como as outras e abre o diálogo de sempre.
 */
const props = withDefaults(
    defineProps<{
        open: boolean;
        session: ActivitySessionItem | SupportSessionItem | null;
        /** Os motivos de «não se realizou» — só vêm quando a semana tem um apoio. */
        reasons?: SupportOption[];
        canEditSchedule?: boolean;
        /** As etiquetas do diário de quem regista — só vêm com um apoio na semana. */
        library?: DiaryTagLibrary | null;
        /** Uma ligação discreta «Ver no Diário» no registo de apoio (só navegação). */
        diaryLink?: boolean;
    }>(),
    { reasons: () => [], canEditSchedule: false, library: null, diaryLink: false },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    'edit-schedule': [];
}>();

const support = computed<SupportSessionItem | null>(() =>
    props.session !== null && isSupportSession(props.session) ? props.session : null,
);
</script>

<template>
    <SupportSessionDialog
        v-if="support"
        :open="open"
        :session="support"
        :reasons="reasons"
        :library="library"
        :can-edit-schedule="canEditSchedule"
        :diary-link="diaryLink"
        @update:open="(value) => emit('update:open', value)"
        @edit-schedule="emit('edit-schedule')"
    />
    <ActivitySessionDialog
        v-else
        :open="open"
        :session="session"
        :can-edit-schedule="canEditSchedule"
        @update:open="(value) => emit('update:open', value)"
        @edit-schedule="emit('edit-schedule')"
    />
</template>

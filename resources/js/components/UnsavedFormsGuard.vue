<script setup lang="ts">
/**
 * A GUARDA DOS FORMULÁRIOS, montada uma vez no esqueleto da aplicação.
 *
 * Não é um segundo mecanismo: é a guarda de sempre (`useUnsavedChangesGuard`) e o
 * diálogo de sempre (`UnsavedChangesDialog`), a responder pelos formulários que
 * se registam em `useUnsavedForms` — hoje, os de «Educação Especial e Inclusão».
 * Sem formulários registados, não ouve nem pergunta nada.
 */
import UnsavedChangesDialog from '@/components/UnsavedChangesDialog.vue';
import { useUnsavedFormsHost } from '@/composables/useUnsavedForms';

const { guard, open, context, canSave } = useUnsavedFormsHost();
</script>

<template>
    <UnsavedChangesDialog
        :open="open"
        :context="context"
        lead="Em"
        :can-save="canSave"
        :saving="guard.saving.value"
        @stay="guard.stay"
        @leave="guard.leaveWithoutSaving"
        @save="guard.saveAndContinue"
    />
</template>

<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { useClassAccess } from '@/composables/useClassAccess';

/**
 * Faixa, no topo das páginas de uma turma, quando a pessoa só a pode consultar:
 * como observador, ou porque a turma está arquivada. Só diz o que o servidor
 * disse (`classAccess`); a reativação é um ato expresso de quem tem competência
 * para ela, por isso o botão só aparece a quem pode restaurar.
 */
const { access, observer, archived, canRestore } = useClassAccess();

const visible = computed(() => access.value !== null && (observer.value || archived.value));

function restore(): void {
    if (access.value === null) {
        return;
    }

    router.delete(`/classes/${access.value.ulid}/archive`, { preserveScroll: true });
}
</script>

<template>
    <div
        v-if="visible"
        role="status"
        data-test="class-access-notice"
        class="flex flex-col gap-2 border-b border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 sm:flex-row sm:items-center sm:justify-between dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200 print:hidden"
    >
        <div class="flex flex-col gap-1">
            <p v-if="archived" data-test="class-access-archived">Turma arquivada — disponível só para consulta.</p>
            <p v-if="observer" data-test="class-access-observer">
                Está a consultar esta turma como observador. Não pode alterar os dados da turma.
            </p>
        </div>
        <Button
            v-if="archived && canRestore"
            type="button"
            variant="outline"
            size="sm"
            class="min-h-11 md:min-h-9"
            data-test="class-access-restore"
            @click="restore"
        >
            Reativar turma
        </Button>
    </div>
</template>

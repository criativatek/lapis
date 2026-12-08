import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ClassAccess } from '@/types';

/**
 * O que se pode fazer na turma em vista, como o servidor o disse
 * (`classAccess`). Fora de uma turma — ou numa página que não o traz — nada
 * está restringido: o servidor continua a ser quem recusa.
 */
export function useClassAccess() {
    const page = usePage();
    const access = computed<ClassAccess | null>(() => (page.props.classAccess as ClassAccess | null | undefined) ?? null);

    return {
        access,
        observer: computed(() => access.value?.observer ?? false),
        archived: computed(() => access.value?.archived ?? false),
        canUpdate: computed(() => access.value?.canUpdate ?? true),
        canManageRoster: computed(() => access.value?.canManageRoster ?? true),
        canAssess: computed(() => access.value?.canAssess ?? true),
        canWriteRecords: computed(() => access.value?.canWriteRecords ?? true),
        canRestore: computed(() => access.value?.canRestore ?? false),
    };
}

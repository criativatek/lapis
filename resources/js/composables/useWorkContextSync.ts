import { usePage } from '@inertiajs/vue3';
import { onMounted, watch } from 'vue';
import { syncWorkContext } from '@/lib/workContext';

/**
 * Liga `syncWorkContext` à página atual: depois de montar (nunca no SSR) e a cada página nova.
 */
export function useWorkContextSync(): void {
    const page = usePage();

    onMounted(() => {
        syncWorkContext(page.props.higherEducation, page.url);
        watch(
            () => [page.url, page.props.higherEducation?.active, page.props.higherEducation?.common] as const,
            () => syncWorkContext(page.props.higherEducation, page.url),
        );
    });
}

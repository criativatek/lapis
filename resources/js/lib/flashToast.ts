import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import { deferWhileProjecting } from '@/lib/projection';
import type { FlashToast } from '@/types/ui';

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data) {
            return;
        }

        const show = () =>
            toast[data.type](data.message, data.action ? { action: { label: data.action.label, onClick: () => router.visit(data.action!.href) } } : undefined);

        // Com o ecrã a ser projetado, o aviso é só do professor: espera até ele sair.
        if (!deferWhileProjecting(show)) {
            show();
        }
    });
}

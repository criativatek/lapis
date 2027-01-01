import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import { deferWhileProjecting } from '@/lib/projection';
import type { FlashToast, FlashToastAction } from '@/types/ui';

function follow(action: FlashToastAction): void {
    if (action.newTab) {
        window.open(action.href, '_blank', 'noopener');

        return;
    }

    if (action.method === 'post') {
        router.post(action.href, (action.data ?? {}) as never, {
            preserveScroll: true,
        });

        return;
    }

    router.visit(action.href);
}

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data) {
            return;
        }

        const show = () => {
            if (
                !data.action &&
                !data.secondaryAction &&
                !data.persistent &&
                !data.id
            ) {
                toast[data.type](data.message, undefined);

                return;
            }

            const options: Parameters<typeof toast.success>[1] = {};

            if (data.id) {
                options.id = data.id;
            }

            if (data.action) {
                const action = data.action;
                options.action = {
                    label: action.label,
                    onClick: () => follow(action),
                };
            }

            if (data.secondaryAction) {
                const secondary = data.secondaryAction;
                options.cancel = {
                    label: secondary.label,
                    onClick: () => follow(secondary),
                };
            }

            // Com um «Desfazer», o aviso fica o tempo suficiente para se usar.
            if (data.action?.method === 'post') {
                options.duration = 8000;
            } else if (data.action || data.secondaryAction) {
                // Um aviso que propõe o passo seguinte («Seguinte: disciplinas →») é
                // para ler e decidir: com os 4 s por omissão desaparecia antes disso.
                options.duration = 12000;
                options.closeButton = true;
            }

            if (data.persistent) {
                options.duration = Infinity;
                options.closeButton = true;
            }

            toast[data.type](data.message, options);
        };

        // Com o ecrã a ser projetado, o aviso é só do professor: espera até ele sair.
        if (!deferWhileProjecting(show)) {
            show();
        }
    });
}

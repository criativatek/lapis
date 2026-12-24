import { usePage } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { storageOwner, unsavedProfileWork } from '@/lib/profileRequirement';

/**
 * Antes de mudar de organização sem recarregar (o menu da conta, «Fazer o
 * pedido em «Escola»» da colaboração): se houver trabalho do F1 por guardar
 * neste separador — a tarefa em espera do perfil ou um rascunho do elemento de
 * avaliação —, pergunta-se primeiro. Ao mudar, o dono do que está guardado
 * muda e esse texto deixa de estar disponível aqui: nunca passa para a outra
 * organização (lib/profileRequirement.ts).
 *
 * Sem trabalho pendente, muda-se como sempre, sem perguntar nada.
 *
 * O diálogo vive em OrganizationSwitchGuard.vue, montado uma vez na pilha de
 * faixas (AppBanners): o menu da conta fecha-se (e desmonta-se) ao clicar, e
 * um diálogo lá dentro desaparecia com ele.
 */
export const organizationSwitchPrompt = reactive<{
    open: boolean;
    classLabel: string | null;
    proceed: (() => void) | null;
    hosts: number;
}>({ open: false, classLabel: null, proceed: null, hosts: 0 });

export function unsavedWorkMessage(classLabel: string | null): string {
    const where = classLabel
        ? `no elemento de avaliação de ${classLabel}`
        : 'num elemento de avaliação';

    return `Tem trabalho por guardar ${where}. Ao mudar de organização, esse texto deixa de estar disponível aqui.`;
}

/** Muda já (sem trabalho pendente) ou pergunta primeiro; `proceed` faz a troca. */
export function guardOrganizationSwitch(proceed: () => void): void {
    // O dono de agora (utilizador e organização): o mesmo que gravou o trabalho.
    const owner = storageOwner(
        (usePage().props as { auth?: Parameters<typeof storageOwner>[0] }).auth,
    );
    const work = unsavedProfileWork(owner);

    if (work === null) {
        proceed();

        return;
    }

    // Sem o diálogo montado (um layout sem a pilha de faixas), não se muda às
    // cegas: pergunta-se com o diálogo do browser.
    if (organizationSwitchPrompt.hosts === 0) {
        if (window.confirm(unsavedWorkMessage(work.class_label))) {
            proceed();
        }

        return;
    }

    organizationSwitchPrompt.classLabel = work.class_label;
    organizationSwitchPrompt.proceed = proceed;
    organizationSwitchPrompt.open = true;
}

export function confirmOrganizationSwitch(): void {
    const proceed = organizationSwitchPrompt.proceed;
    stayInOrganization();
    proceed?.();
}

export function stayInOrganization(): void {
    organizationSwitchPrompt.open = false;
    organizationSwitchPrompt.proceed = null;
    organizationSwitchPrompt.classLabel = null;
}

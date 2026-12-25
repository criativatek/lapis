import { readonly, ref } from 'vue';
import { onPopstateFirst } from '@/lib/popstateGate';

/**
 * Saída segura da Sala de Aula (D-7): enquanto o projetor pode estar ligado, só
 * se projeta o que o professor escolheu. Sair para as páginas do professor (a
 * aula, o Painel) — por «Voltar à aula», «Sair da Sala de Aula», qualquer outra
 * ligação ou o Retroceder do navegador — passa primeiro por um ecrã neutro, sem
 * dados do professor, que pede para confirmar que o projetor já não mostra este
 * ecrã. Só com «Continuar» segue.
 *
 *  - As visitas Inertia para fora da Sala param no evento `before` e ficam à
 *    espera de «Continuar».
 *  - O Retroceder: ao montar, empurra-se uma entrada-guarda igual à atual. O
 *    `popstate` é apanhado pela porta do «Voltar» (`lib/popstateGate.ts`, antes
 *    do Inertia, que nem chega a desenhar a página anterior); volta a pôr-se a
 *    guarda e mostra-se o ecrã neutro. «Continuar» recua as duas entradas (a
 *    guarda e a Sala).
 */

export type ExitTarget = { kind: 'visit'; href: string } | { kind: 'back' };

type InertiaRouter = {
    on: (
        event: 'before',
        callback: (event: CustomEvent) => boolean | void,
    ) => () => void;
    visit: (href: string, options?: { onFinish?: () => void }) => void;
};

const pending = ref<ExitTarget | null>(null);
let leaving = false;
/** O caminho da Sala (`/sala-de-aula`): sair é ir para outro. */
let classroomPath: string | null = null;

const GUARD_KEY = 'classroomExitGuard';

export function useExitPending() {
    return readonly(pending);
}

/** Há um ecrã neutro de saída à vista: os atalhos do palco e do hub não atuam. */
export function isExitPending(): boolean {
    return pending.value !== null;
}

export function requestExit(target: ExitTarget): void {
    if (!leaving) {
        pending.value = target;
    }
}

function pushGuard(): void {
    const state = (window.history.state ?? {}) as Record<string, unknown>;

    window.history.pushState(
        { ...state, [GUARD_KEY]: true },
        '',
        window.location.href,
    );
}

/** Ainda na Sala (o recuo parou numa entrada dela): as guardas voltam a valer. */
function rearmIfStillHere(): void {
    if (!leaving || window.location.pathname !== classroomPath) {
        return;
    }

    leaving = false;

    const state = window.history.state as Record<string, unknown> | null;

    if (!state?.[GUARD_KEY]) {
        pushGuard();
    }
}

function onPopstate(): boolean {
    if (leaving) {
        // «Continuar» recuou, mas parou noutra entrada da própria Sala (depois de
        // recarregar): não se saiu, por isso a saída segura volta a valer.
        rearmIfStillHere();

        return false;
    }

    // Antes do Inertia: a página anterior (do professor) nunca chega a desenhar-se.
    pushGuard();
    pending.value = { kind: 'back' };

    return true;
}

/**
 * Liga as guardas (o layout da Sala chama-o ao montar). Devolve a função que as
 * desliga ao desmontar.
 */
export function installSafeExit(router: InertiaRouter): () => void {
    leaving = false;
    pending.value = null;

    const here = window.location.pathname;

    classroomPath = here;
    const state = window.history.state as Record<string, unknown> | null;

    if (!state?.[GUARD_KEY]) {
        pushGuard();
    }

    const stopPopstate = onPopstateFirst(onPopstate);

    const stopBefore = router.on('before', (event: CustomEvent) => {
        const visit = (
            event.detail as { visit?: { url?: URL; method?: string } }
        )?.visit;
        const url = visit?.url;

        if (
            leaving ||
            !url ||
            (visit?.method ?? 'get').toLowerCase() !== 'get' ||
            url.pathname === here
        ) {
            return;
        }

        event.preventDefault();
        requestExit({ kind: 'visit', href: url.href });

        return false;
    });

    return () => {
        stopPopstate();
        stopBefore();
        pending.value = null;
    };
}

/** «Continuar»: o projetor já não mostra a Sala; segue para onde ia. */
export function proceedExit(router: InertiaRouter): void {
    const target = pending.value;

    if (!target) {
        return;
    }

    leaving = true;
    pending.value = null;

    if (target.kind === 'visit') {
        // Se a visita não sair da Sala (falhou, foi cancelada), as guardas voltam.
        router.visit(target.href, { onFinish: () => rearmIfStillHere() });

        return;
    }

    // A guarda e a entrada da Sala. Sem nada antes delas no separador (aberto
    // diretamente na Sala), segue para o Painel. Não há temporizador: depois de
    // recarregar, o recuo para outro documento pode demorar (servidor lento) e um
    // temporizador mandava para o Painel a meio.
    if (window.history.length > 2) {
        window.history.go(-2);
    } else {
        router.visit('/dashboard');
    }
}

/** «Ficar na Sala de Aula». */
export function stayInClassroom(): void {
    pending.value = null;
}

/** Só para testes. */
export function resetSafeExitForTests(): void {
    pending.value = null;
    leaving = false;
}

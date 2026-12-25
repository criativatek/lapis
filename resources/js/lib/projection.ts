import type { Ref } from 'vue';
import { onBeforeUnmount, onMounted, readonly, ref } from 'vue';
import { toast } from 'vue-sonner';

/**
 * O modo de projeção: enquanto está ligado, o ecrã pode estar a ser visto pela
 * turma, e o que é só do professor (toasts, o diálogo de erro HTTP) fica à espera
 * — mostra-se quando ele sai.
 *
 * O contrato (D14) é LER o estado com `useProjectionMode()`; ligá-lo e desligá-lo
 * não é dos consumidores. Por agora SÓ a Sala de Aula o liga, pelo seu palco
 * (`ClassroomStage`, `useProjectionScope`). Estendê-lo aos ecrãs de trabalho (grelhas, registos…,
 * a proteção A do D14) depende da aprovação do responsável — até lá, mais ninguém
 * chama `useProjectionScope`.
 *
 * A fila adiada é interna: quem adia usa `deferWhileProjecting`. Ao sair, o
 * projetor muitas vezes continua ligado — por isso sair NÃO mostra o que esperou:
 * fica um só aviso neutro («Há N avisos da Sala de Aula. Ver»), e só o clique em
 * «Ver» (um gesto explícito) os mostra. Um erro nunca se perde por a fila encher:
 * descartam-se primeiro os toasts.
 */

const active = ref(false);
type Deferred = { kind: 'toast' | 'error'; show: () => void };

const deferred: Deferred[] = [];
let dropped = 0;
const notice = ref<string | null>(null);

/** Quantos avisos guardar no máximo: uma aula longa não acumula uma pilha deles. */
const MAX_DEFERRED = 10;

export function useProjectionMode(): { active: Readonly<Ref<boolean>> } {
    return { active: readonly(active) };
}

/**
 * Se o modo está ligado, guarda `show` para depois e devolve `true`; senão não
 * faz nada e devolve `false` (quem chamou mostra já).
 */
export function deferWhileProjecting(
    show: () => void,
    kind: Deferred['kind'] = 'toast',
): boolean {
    if (!active.value) {
        return false;
    }

    deferred.push({ kind, show });

    if (deferred.length > MAX_DEFERRED) {
        const firstToast = deferred.findIndex((item) => item.kind === 'toast');

        deferred.splice(firstToast === -1 ? 0 : firstToast, 1);
        dropped++;
    }

    return true;
}

/**
 * Uma linha neutra, sem detalhes, que o ecrã de projeção pode mostrar (ex.: a
 * ligação falhou). Nunca leva o texto do erro: pode estar a ser projetada.
 */
export function reportProjectionNotice(message: string): void {
    if (active.value) {
        notice.value = message;
    }
}

export function useProjectionNotice(): {
    notice: Readonly<Ref<string | null>>;
    dismiss: () => void;
} {
    return { notice: readonly(notice), dismiss: () => (notice.value = null) };
}

function enter(): void {
    active.value = true;
}

function leave(): void {
    active.value = false;
    notice.value = null;

    const pending = deferred.splice(0);
    const extra = dropped;

    dropped = 0;

    if (pending.length === 0) {
        return;
    }

    // Depois de a página seguinte montar o seu layout (e o seu Toaster): um só
    // aviso, sem conteúdo; o que esperou só aparece com «Ver».
    setTimeout(() => {
        const count = pending.length + extra;
        const more = extra > 0 ? ` (${extra} já não se podem ver)` : '';

        toast.info(
            `${count === 1 ? 'Há 1 aviso' : `Há ${count} avisos`} da Sala de Aula${more}.`,
            {
                duration: Infinity,
                action: {
                    label: 'Ver',
                    onClick: () => pending.forEach((item) => item.show()),
                },
            },
        );
    }, 0);
}

/**
 * Liga o modo enquanto o componente que o chama estiver montado. Só para o
 * palco da Sala de Aula (ver o topo do ficheiro).
 */
export function useProjectionScope(): void {
    onMounted(enter);
    onBeforeUnmount(leave);
}

/** Só para os testes. */
export function resetProjectionForTests(): void {
    active.value = false;
    notice.value = null;
    deferred.splice(0);
    dropped = 0;
}

/** Só para os testes: o mesmo que montar e desmontar o layout. */
export const projectionForTests = { enter, leave };

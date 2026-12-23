import type { Ref } from 'vue';
import { onBeforeUnmount, onMounted, readonly, ref } from 'vue';

/**
 * O modo de projeção: enquanto está ligado, o ecrã pode estar a ser visto pela
 * turma, e o que é só do professor (toasts, o diálogo de erro HTTP) fica à espera
 * — mostra-se quando ele sai.
 *
 * O contrato (D14) é LER o estado com `useProjectionMode()`; ligá-lo e desligá-lo
 * não é dos consumidores. Por agora SÓ a Sala de Aula o liga, pelo seu layout
 * (`useProjectionScope`). Estendê-lo aos ecrãs de trabalho (grelhas, registos…,
 * a proteção A do D14) depende da aprovação do responsável — até lá, mais ninguém
 * chama `useProjectionScope`.
 *
 * A fila adiada é interna: quem adia usa `deferWhileProjecting`, e só este módulo
 * a esvazia, ao sair.
 */

const active = ref(false);
const deferred: Array<() => void> = [];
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
export function deferWhileProjecting(show: () => void): boolean {
    if (!active.value) {
        return false;
    }

    deferred.push(show);

    if (deferred.length > MAX_DEFERRED) {
        deferred.shift();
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

    // Depois de a página seguinte montar o seu layout (e o seu Toaster).
    setTimeout(() => pending.forEach((show) => show()), 0);
}

/**
 * Liga o modo enquanto o componente que o chama estiver montado. Só para o
 * layout da Sala de Aula (ver o topo do ficheiro).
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
}

/** Só para os testes: o mesmo que montar e desmontar o layout. */
export const projectionForTests = { enter, leave };

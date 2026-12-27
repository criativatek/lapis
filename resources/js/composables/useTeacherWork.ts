import { computed, ref } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import { dropWrites, queueWrite } from '@/composables/teacherWrites';
import type { Track } from '@/composables/teacherWrites';
import { useUnsavedSource } from '@/composables/useUnsavedForms';

export type WorkStatus = 'clean' | 'saving' | 'saved' | 'unsaved';

/**
 * TRABALHO DO PROFESSOR QUE NÃO PODE DESAPARECER EM SILÊNCIO, para o que não é um `useForm`
 * (um texto em edição, gravado com `router.put`). Um `useForm` regista-se com `useUnsavedForm`.
 *
 * Assenta no que já existe — a guarda única (`useUnsavedForms`): sair por uma ligação, pelo
 * «voltar» do browser ou por «Terminar sessão» pergunta; fechar o separador tem a proteção
 * nativa; sair durante uma gravação espera por ela.
 *
 * `write` grava pela fila da página (`teacherWrites`) e só dá por guardado o que o servidor
 * aceitou. O que se escrever entretanto não é apagado: compete a `isDirty` comparar o texto
 * atual com o que está gravado.
 */
export function useTeacherWork(options: {
    label: string | (() => string);
    isDirty: () => boolean;
    discard: () => void;
    /** «Guardar e continuar» do diálogo: grava e diz se ficou tudo gravado. */
    save?: () => Promise<boolean>;
}): {
    status: ComputedRef<WorkStatus>;
    savedAt: Ref<Date | null>;
    write: (send: (track: Track) => void, key?: string) => Promise<boolean>;
    request: (action: () => void) => void;
} {
    const inFlight = ref(0);
    const owner = {};
    const savedAt = ref<Date | null>(null);

    const { request } = useUnsavedSource({
        label: options.label,
        isDirty: options.isDirty,
        pageWritesPass: true,
        // As escritas passam pela fila, que se dá a conhecer à guarda enquanto lança o pedido.
        isSubmitting: () => false,
        discard: () => {
            dropWrites(owner);
            options.discard();
        },
        save: options.save,
    });

    function write(send: (track: Track) => void, key?: string): Promise<boolean> {
        inFlight.value++;

        return queueWrite(send, { owner, key }).then((saved) => {
            inFlight.value--;

            if (saved) {
                savedAt.value = new Date();
            }

            return saved;
        });
    }

    const status = computed<WorkStatus>(() => {
        if (inFlight.value > 0) {
            return 'saving';
        }

        if (options.isDirty()) {
            return 'unsaved';
        }

        return savedAt.value === null ? 'clean' : 'saved';
    });

    return { status, savedAt, write, request };
}

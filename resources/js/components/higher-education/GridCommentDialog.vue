<script lang="ts">
export type GridComment = { comment: string | null; version: number };
/**
 * Uma recusa do servidor. `identification_removed`: a identificação do estudante foi retirada e
 * nenhum comentário sobre ele pode ser gravado. Sem `reason`, é outra janela que mudou o texto
 * (também quando o limpou) e o docente decide qual fica.
 */
export type GridCommentConflict = GridComment & {
    reason?: 'identification_removed';
};
</script>

<script setup lang="ts">
/**
 * O comentário sobre um estudante. O que se escreve e não se guarda fica à espera enquanto a página
 * estiver aberta, e sair dela pergunta primeiro. Um comentário mais recente nunca é substituído sem
 * o docente decidir.
 */
import { computed, reactive, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { useUnsavedSource } from '@/composables/useUnsavedForms';

const props = defineProps<{
    url: string;
    enrollment: string | null;
    name: string;
    comments: Record<string, GridComment>;
    canEdit: boolean;
    /** O nome de cada estudante, para dizer de quem é o comentário que ficou por guardar. */
    names?: Record<string, string>;
}>();

const emit = defineEmits<{
    close: [];
    saved: [enrollment: string, comment: GridComment];
}>();

/** Só o que difere do guardado. */
const drafts = reactive<Record<string, string>>({});
const saving = ref(false);
/** Por estudante: o erro de um não aparece no diálogo de outro. */
const failures = reactive<Record<string, string>>({});
const conflicts = reactive<Record<string, GridCommentConflict>>({});
const failure = computed(() =>
    props.enrollment === null ? null : (failures[props.enrollment] ?? null),
);
/** A recusa veio do portão do superior (2FA ou condições): a ligação que o servidor indica. */
const refusalLinks = reactive<Record<string, { label: string; href: string }>>(
    {},
);
const refusalLink = computed(() =>
    props.enrollment === null ? null : (refusalLinks[props.enrollment] ?? null),
);
const conflict = computed(() =>
    props.enrollment === null ? null : (conflicts[props.enrollment] ?? null),
);
const identificationRemoved = computed(
    () => conflict.value?.reason === 'identification_removed',
);

const stored = (enrollment: string) =>
    props.comments[enrollment]?.comment ?? '';

const text = computed({
    get: () =>
        props.enrollment === null
            ? ''
            : (drafts[props.enrollment] ?? stored(props.enrollment)),
    set: (value: string) => {
        const enrollment = props.enrollment;

        if (enrollment === null) {
            return;
        }

        if (value === stored(enrollment)) {
            delete drafts[enrollment];
        } else {
            drafts[enrollment] = value;
        }
    },
});

async function save(enrollment: string): Promise<boolean> {
    const sent = drafts[enrollment];

    if (sent === undefined) {
        return true;
    }

    // Há um texto mais recente por ver: nada se substitui sem o docente o dizer.
    if (conflicts[enrollment]) {
        return false;
    }

    saving.value = true;
    delete failures[enrollment];
    delete refusalLinks[enrollment];

    try {
        const response = await fetch(props.url, {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': decodeURIComponent(
                    document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
                ),
            },
            body: JSON.stringify({
                enrollment,
                comment: sent,
                version: props.comments[enrollment]?.version ?? 0,
            }),
        });
        const reply = (await response.json().catch(() => null)) as
            | (Omit<GridCommentConflict, 'reason'> & {
                  reason?: string;
                  message?: string;
                  action?: { label?: unknown; href?: unknown };
              })
            | null;

        // O portão do Ensino Superior: diz o motivo e leva onde se resolve, em vez de «tente de novo».
        if (
            response.status === 403 &&
            (reply?.reason === 'higher_education_conditions' ||
                reply?.reason === 'legal_acceptance')
        ) {
            failures[enrollment] =
                `${reply.message ?? 'Não foi possível guardar.'} O texto continua aqui.`;
            const action = reply.action;

            // A ligação é a do servidor; sem ela (suporte técnico sem 2FA, em que a Segurança é recusada),
            // nenhuma.
            if (
                typeof action?.label === 'string' &&
                typeof action?.href === 'string'
            ) {
                refusalLinks[enrollment] = {
                    label: action.label,
                    href: action.href,
                };
            }

            return false;
        }

        if (response.status === 409 && reply) {
            conflicts[enrollment] = {
                comment: reply.comment,
                version: reply.version,
                ...(reply.reason === 'identification_removed'
                    ? { reason: reply.reason }
                    : {}),
            };
            // O rascunho fica: com a identificação retirada, é a única cópia do que se escreveu.
            emit('saved', enrollment, {
                comment: reply.comment,
                version: reply.version,
            });

            return false;
        }

        if (!response.ok || !reply) {
            failures[enrollment] =
                response.status === 422 && reply?.message
                    ? reply.message
                    : 'Não foi possível guardar. O texto continua aqui: tente de novo.';

            return false;
        }

        emit('saved', enrollment, {
            comment: reply.comment,
            version: reply.version,
        });

        // Escrito enquanto o pedido ia a caminho: fica por guardar.
        if (drafts[enrollment] === sent) {
            delete drafts[enrollment];
        }

        return true;
    } catch {
        failures[enrollment] =
            'Sem ligação. O texto continua aqui: tente de novo.';

        return false;
    } finally {
        saving.value = false;
    }
}

async function saveAndClose(): Promise<void> {
    const target = props.enrollment;

    // Entretanto pode estar aberto o diálogo de outro estudante: esse não se fecha.
    if (
        target !== null &&
        (await save(target)) &&
        props.enrollment === target
    ) {
        close();
    }
}

function close(): void {
    emit('close');
}

/** Leva o texto que não pode ser gravado para a área de transferência, para o guardar noutro sítio. */
const textArea = ref<InstanceType<typeof Textarea> | null>(null);

async function copyText(): Promise<void> {
    try {
        await navigator.clipboard.writeText(text.value);
        toast.success('Texto copiado.');
    } catch {
        const element = textArea.value?.$el as HTMLTextAreaElement | undefined;
        element?.focus();
        element?.select();
        toast.error(
            'Não foi possível copiar automaticamente. O texto está selecionado: copie-o com Ctrl+C.',
        );
    }
}

function takeStored(): void {
    if (props.enrollment !== null) {
        delete drafts[props.enrollment];
        delete conflicts[props.enrollment];
    }
}

async function replaceStored(): Promise<void> {
    if (props.enrollment !== null) {
        delete conflicts[props.enrollment];
        await saveAndClose();
    }
}

useUnsavedSource({
    isDirty: () => Object.keys(drafts).length > 0,
    isSubmitting: () => saving.value,
    save: async () => {
        for (const enrollment of Object.keys(drafts)) {
            if (!(await save(enrollment))) {
                const whose = props.names?.[enrollment] ?? 'um estudante';
                const refused = conflicts[enrollment];
                toast.error(
                    refused?.reason === 'identification_removed'
                        ? `O comentário sobre ${whose} não pode ser guardado: a identificação foi retirada. O texto continua na página para o poder copiar.`
                        : refused
                          ? `O comentário de ${whose} foi alterado noutra janela. Abra-o e decida qual fica.`
                          : `O comentário de ${whose} não foi guardado. O texto continua na página.`,
                );

                return false;
            }
        }

        return true;
    },
    discard: () => {
        Object.keys(drafts).forEach((enrollment) => {
            delete drafts[enrollment];
            delete conflicts[enrollment];
        });
    },
    label: 'nos comentários da grelha',
});
</script>

<template>
    <Dialog
        :open="enrollment !== null"
        @update:open="(open: boolean) => !open && close()"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Comentário · {{ name }}</DialogTitle>
                <DialogDescription>
                    Visível para quem tem acesso a esta unidade curricular. Não
                    entra na classificação. Não escreva informação de saúde nem
                    outra de categoria especial.
                </DialogDescription>
            </DialogHeader>
            <Textarea
                ref="textArea"
                v-model="text"
                rows="5"
                maxlength="10000"
                aria-label="Comentário sobre o estudante"
                data-test="comment-text"
                :readonly="!canEdit || identificationRemoved"
            />
            <div
                v-if="conflict"
                class="space-y-2 rounded-lg border border-destructive p-3 text-sm"
                role="alert"
                data-test="comment-conflict"
            >
                <p v-if="identificationRemoved">
                    A identificação deste estudante foi retirada. Não é possível
                    guardar comentários sobre ele. O seu texto continua aqui
                    para o poder copiar.
                </p>
                <template v-else>
                    <p>
                        O comentário foi alterado noutra janela. O que está
                        guardado:
                    </p>
                    <p class="max-h-32 overflow-auto whitespace-pre-wrap">
                        {{ conflict.comment ?? '(sem comentário)' }}
                    </p>
                </template>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="identificationRemoved"
                        type="button"
                        size="sm"
                        data-test="comment-copy"
                        @click="copyText"
                        >Copiar texto</Button
                    >
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        data-test="comment-keep"
                        @click="takeStored"
                        >{{
                            identificationRemoved
                                ? 'Descartar o meu texto'
                                : 'Manter o guardado'
                        }}</Button
                    >
                    <Button
                        v-if="canEdit && !identificationRemoved"
                        type="button"
                        size="sm"
                        variant="outline"
                        data-test="comment-replace"
                        @click="replaceStored"
                        >Substituir pelo meu texto</Button
                    >
                </div>
            </div>
            <p v-if="failure" class="text-sm text-destructive" role="alert">
                {{ failure }}
                <a
                    v-if="refusalLink"
                    :href="refusalLink.href"
                    target="_blank"
                    rel="noopener"
                    class="font-medium underline"
                    data-test="comment-refusal-link"
                    >{{ refusalLink.label }}</a
                >
            </p>
            <DialogFooter>
                <Button type="button" variant="ghost" @click="close"
                    >Fechar</Button
                >
                <Button
                    v-if="canEdit"
                    type="button"
                    :disabled="saving || conflict !== null"
                    data-test="comment-save"
                    @click="saveAndClose"
                    >Guardar</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

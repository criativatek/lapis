<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * A CONFIRMAÇÃO DE UM GESTO SEM VOLTA ATRÁS na partilha de materiais entre contas («Retirar»,
 * «Recusar»). Não há «Anular»: retirar apaga o conteúdo de imediato (requisito legal), e retirar ou
 * recusar uma partilha que ainda não foi aceite conta na regra de repetição. Por isso a confirmação
 * diz a consequência antes do clique, com a data quando a há (docs/usabilidade.md §7).
 *
 * O padrão do projeto (EndAccompanimentDialog): «Cancelar» primeiro, o botão destrutivo claro; o
 * foco fica preso no diálogo e Esc fecha-o.
 */
defineProps<{
    open: boolean;
    title: string;
    /** O que acontece, dito em frases curtas. */
    consequences: string[];
    confirmLabel: string;
    processing?: boolean;
    testid: string;
}>();

// `closeAutoFocus`: quem usa o diálogo pode pôr o foco noutro sítio ao fechar (prevenindo o evento),
// quando o botão que o abriu deixou de existir (a linha retirada).
const emit = defineEmits<{
    cancel: [];
    confirm: [];
    closeAutoFocus: [event: Event];
}>();

function onToggle(value: boolean): void {
    if (!value) {
        emit('cancel');
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="onToggle">
        <DialogContent
            class="max-w-lg"
            :data-testid="testid"
            @close-auto-focus="emit('closeAutoFocus', $event)"
        >
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>
                    Não é possível anular depois de confirmar.
                </DialogDescription>
            </DialogHeader>

            <ul
                class="space-y-1.5 rounded-md bg-muted/40 p-3 text-sm"
                :data-testid="`${testid}-consequences`"
            >
                <li v-for="line in consequences" :key="line">{{ line }}</li>
            </ul>

            <DialogFooter class="gap-2">
                <Button
                    type="button"
                    variant="secondary"
                    class="min-h-11"
                    :data-testid="`${testid}-cancel`"
                    @click="emit('cancel')"
                    >Cancelar</Button
                >
                <Button
                    type="button"
                    variant="destructive"
                    class="min-h-11"
                    :disabled="processing"
                    :data-testid="`${testid}-confirm`"
                    @click="emit('confirm')"
                >
                    {{ confirmLabel }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

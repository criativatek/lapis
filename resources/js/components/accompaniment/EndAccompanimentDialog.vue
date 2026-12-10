<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

/**
 * A CONFIRMAÇÃO DE «TERMINAR» UM ACOMPANHAMENTO (E13, EE19; §10.19). Diz o que acontece e o que
 * NÃO acontece: o acesso por esta via cai, o histórico fica, e TERMINAR NÃO CONCLUI OS OBJETIVOS
 * DO ALUNO — os que estão em curso ficam «Por rever» para quem o acompanhar a seguir.
 *
 * `goalsInProgress` é o número, quando quem termina o pode ler (o próprio acompanhamento, numa
 * conta pessoal). O responsável de uma instituição gere a atribuição e não lê o que se registou
 * nela: recebe `null` e a frase sem número.
 */
const props = defineProps<{
    ulid: string | null;
    /** Quem perde o acesso: «Deixa» (o próprio) ou «O profissional deixa» (quem gere). */
    who: 'self' | 'professional';
    goalsInProgress: number | null;
}>();

const emit = defineEmits<{ close: [] }>();

const processing = ref(false);

const open = computed(() => props.ulid !== null);

const goalsSentence = computed((): string => {
    if (props.goalsInProgress === null) {
        return 'Terminar não conclui os objetivos do aluno: os que estão em curso ficam «Por rever» para quem o acompanhar a seguir.';
    }

    if (props.goalsInProgress === 0) {
        return 'Terminar não conclui objetivos. Este acompanhamento não tem objetivos em curso.';
    }

    return props.goalsInProgress === 1
        ? 'Terminar não conclui objetivos: 1 objetivo em curso fica «Por rever», com a autoria e as observações que tem.'
        : `Terminar não conclui objetivos: ${props.goalsInProgress} objetivos em curso ficam «Por rever», com a autoria e as observações que têm.`;
});

function confirm(): void {
    if (props.ulid === null) {
        return;
    }

    processing.value = true;
    router.post(
        `/acompanhamento/${props.ulid}/terminar`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                processing.value = false;
                emit('close');
            },
        },
    );
}

function onToggle(value: boolean): void {
    if (!value) {
        emit('close');
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="onToggle">
        <DialogContent class="max-w-lg" data-testid="end-accompaniment-dialog">
            <DialogHeader>
                <DialogTitle>Terminar este acompanhamento?</DialogTitle>
                <DialogDescription>
                    {{ who === 'self' ? 'Deixa' : 'O profissional deixa' }} de ter acesso ao aluno por esta via; o histórico fica guardado.
                </DialogDescription>
            </DialogHeader>

            <p class="rounded-md bg-muted/40 p-3 text-sm" data-testid="end-accompaniment-goals">{{ goalsSentence }}</p>

            <DialogFooter class="gap-2">
                <Button type="button" variant="secondary" class="min-h-11" data-testid="end-accompaniment-cancel" @click="emit('close')">Cancelar</Button>
                <Button type="button" variant="destructive" class="min-h-11" :disabled="processing" data-testid="end-accompaniment-confirm" @click="confirm">
                    Terminar
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

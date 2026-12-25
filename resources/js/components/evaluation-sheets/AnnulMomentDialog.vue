<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * ANULAR UM MOMENTO, COM MOTIVO.
 *
 * Nada se apaga: o momento, as versões anteriores e o conteúdo congelado
 * continuam consultáveis; só deixa de contar como consolidado. Não há
 * «desanular» — quem quiser voltar a consolidar guarda a pauta de novo. Serve o
 * cartão do histórico da Pauta e a página de uma avaliação intercalar.
 */
const props = defineProps<{
    /** Numa avaliação intercalar, voltar a consolidar é criar outra, e não guardar a pauta. */
    interim?: boolean;
    classUlid: string;
    /** O momento VÁLIDO que se anula. */
    momentUlid: string;
    /** O título e a versão, para a pessoa saber o que está a anular. */
    description: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const reason = ref('');
const submitting = ref(false);
const errors = ref<Record<string, string>>({});
const idPrefix = computed(() => `annul-moment-${props.momentUlid}`);
const canSubmit = computed(() => !submitting.value && reason.value.trim().length >= 10);

watch(open, (isOpen) => {
    if (isOpen) {
        reason.value = '';
        errors.value = {};
    }
});

function submit(): void {
    if (!canSubmit.value) {
        return;
    }

    router.post(
        `/classes/${props.classUlid}/momentos/${props.momentUlid}/anular`,
        { reason: reason.value.trim() },
        {
            preserveScroll: true,
            onStart: () => (submitting.value = true),
            onFinish: () => (submitting.value = false),
            onSuccess: () => {
                open.value = false;
            },
            onError: (received: Record<string, string>) => {
                errors.value = received;
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>Anular momento</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
            </DialogHeader>

            <form class="space-y-4" @submit.prevent="submit">
                <p class="text-sm text-muted-foreground">
                    Anular não apaga nada: o momento, as versões anteriores e as pautas guardadas continuam consultáveis,
                    marcados como anulados. Deixa de contar como momento consolidado e o momento volta a ficar por
                    consolidar. Não se desfaz — para voltar a consolidar,
                    {{ interim ? 'pode criar uma nova avaliação intercalar.' : 'consolide o momento de novo, na pauta («Consolidar este momento…»).' }}
                </p>

                <div class="space-y-1">
                    <label :for="`${idPrefix}-reason`" class="block text-sm font-medium">Motivo da anulação</label>
                    <textarea
                        :id="`${idPrefix}-reason`"
                        v-model="reason"
                        rows="4"
                        maxlength="1000"
                        required
                        class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                        data-testid="moment-annul-reason"
                        :aria-describedby="`${idPrefix}-hint`"
                    />
                    <p :id="`${idPrefix}-hint`" class="text-xs text-muted-foreground">Mínimo de 10 caracteres.</p>
                    <InputError :message="errors.reason" />
                </div>

                <DialogFooter>
                    <button
                        type="button"
                        class="min-h-11 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40 md:min-h-9"
                        @click="open = false"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        class="min-h-11 rounded-md bg-red-700 px-3 py-1.5 text-sm font-medium text-white hover:opacity-90 disabled:opacity-50 md:min-h-9"
                        :disabled="!canSubmit"
                        data-testid="moment-annul-submit"
                    >
                        {{ submitting ? 'A anular…' : 'Anular' }}
                    </button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

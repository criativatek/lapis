<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

/**
 * «Retirar o pedido» — o professor retira o próprio pedido de acesso experimental enquanto está
 * pendente, com uma confirmação simples no mesmo sítio (sem janela por cima). Comum ao ecrã do pedido
 * e a Configurações › Plano.
 *
 * O foco acompanha a confirmação: abre no botão que confirma e, ao manter o pedido, volta ao botão
 * de origem. Os botões têm 44 px de altura no telemóvel. Numa sessão de suporte técnico ninguém
 * retira o pedido em nome do professor (o servidor também o recusa).
 *
 * Só se mostra quando o servidor diz que esta pessoa pode retirar (`canWithdraw`).
 */
const props = defineProps<{
    /** O endereço do ecrã do pedido (`/areas-experimentais/<área>`). */
    requestUrl: string;
}>();

const page = usePage();
const supportSession = computed(() => Boolean(page.props.impersonating));
const confirming = ref(false);
const processing = ref(false);
const error = ref<string | undefined>();
const questionId = useId();
const trigger = ref<{ $el: HTMLElement } | null>(null);
const confirmButton = ref<{ $el: HTMLElement } | null>(null);

async function ask(): Promise<void> {
    error.value = undefined;
    confirming.value = true;
    await nextTick();
    confirmButton.value?.$el.focus();
}

async function keep(): Promise<void> {
    confirming.value = false;
    await nextTick();
    trigger.value?.$el.focus();
}

function withdraw(): void {
    router.delete(`${props.requestUrl}/pedido`, {
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
        onSuccess: () => (confirming.value = false),
        onError: (errors) => {
            error.value =
                errors.request ??
                'Não foi possível retirar o pedido. Tente de novo.';
        },
    });
}
</script>

<template>
    <div class="space-y-2" data-test="withdraw-experimental-request">
        <Button
            v-if="!confirming"
            ref="trigger"
            type="button"
            variant="outline"
            class="min-h-11"
            :disabled="supportSession"
            data-test="withdraw-request"
            @click="ask"
        >
            Retirar o pedido
        </Button>

        <div
            v-else
            role="group"
            :aria-labelledby="questionId"
            class="space-y-3 rounded-xl border border-border p-4"
            data-test="withdraw-request-confirmation"
        >
            <p :id="questionId" class="text-sm">
                Retirar o pedido? Deixa de aguardar resposta. Pode voltar a
                pedir enquanto os pedidos estiverem abertos.
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    ref="confirmButton"
                    type="button"
                    class="min-h-11"
                    :loading="processing"
                    data-test="confirm-withdraw-request"
                    @click="withdraw"
                >
                    Sim, retirar o pedido
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11"
                    :disabled="processing"
                    data-test="keep-request"
                    @click="keep"
                >
                    Manter o pedido
                </Button>
            </div>
        </div>

        <p
            v-if="supportSession"
            class="text-sm text-muted-foreground"
            role="note"
        >
            Numa sessão de suporte não é possível retirar o pedido em nome do
            professor.
        </p>
        <InputError :message="error" />
    </div>
</template>

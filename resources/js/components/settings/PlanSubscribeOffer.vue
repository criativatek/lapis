<script setup lang="ts">
import type { Offer } from '@/components/landing/offer';
import { Button } from '@/components/ui/button';

/**
 * A oferta de subscrição da página do Plano (preço, condição, pedido em curso
 * e o botão para o checkout). Num bloco próprio, ou — com o aviso de fim do
 * período experimental à vista — dentro desse aviso (`embedded`), para a
 * página ter um só bloco sobre o período e a oferta, sem repetir nada.
 */
export type SubscribeOffer = {
    price: string;
    standardPrice: string;
    isFounder: boolean;
    isRenewal: boolean;
    seatsRemaining: number;
    pendingUlid: string | null;
    pendingReference: string | null;
};

withDefaults(
    defineProps<{
        subscribe: SubscribeOffer;
        state: string;
        offer: Offer;
        embedded?: boolean;
        /** Sem a contagem de lugares (dentro do aviso: nada de urgência). */
        hideSeats?: boolean;
    }>(),
    { embedded: false, hideSeats: false },
);
</script>

<template>
    <div
        class="space-y-3"
        :class="embedded ? 'mt-4 border-t border-sky-200 pt-4 dark:border-sky-800' : 'rounded-lg border border-border p-4'"
        data-test="plan-subscribe"
    >
        <div class="space-y-1">
            <h3 class="text-sm font-medium">
                {{
                    subscribe.isRenewal || state === 'pro_active'
                        ? 'Renovar o plano Pro'
                        : 'Subscrever o plano Pro'
                }}
            </h3>
            <p class="text-sm text-muted-foreground">
                <strong>{{ subscribe.price }}</strong> por 12 meses, preço
                final, por transferência bancária.
                <template v-if="subscribe.isFounder">
                    Condição Membro Fundador nos primeiros 12 meses, em vez
                    de
                    <span class="line-through">{{
                        subscribe.standardPrice
                    }}</span>
                    <template v-if="!hideSeats">
                    — restam {{ subscribe.seatsRemaining }} lugares</template
                >.
                </template>
                <template v-else-if="subscribe.isRenewal">
                    Renovação Membro Fundador, em vez de
                    <span class="line-through">{{
                        subscribe.standardPrice
                    }}</span
                    >.
                </template>
            </p>
            <p class="text-sm text-muted-foreground">
                Depois de preenchidos os dados de faturação, recebe o IBAN e
                uma referência. O plano é ativado depois de confirmarmos a
                entrada do pagamento.
            </p>
            <p class="text-sm font-medium" data-test="ai-unavailable">
                {{ offer.aiNotice }}
            </p>
        </div>

        <p
            v-if="subscribe.pendingReference"
            class="text-sm text-muted-foreground"
        >
            Já tem um pedido em curso com a referência
            <strong>{{ subscribe.pendingReference }}</strong
            >.
        </p>

        <Button as-child>
            <a
                :href="
                    subscribe.pendingUlid
                        ? `/settings/plan/checkout/${subscribe.pendingUlid}`
                        : '/settings/plan/checkout'
                "
            >
                {{
                    subscribe.pendingReference
                        ? 'Ver os dados para pagamento'
                        : state === 'pro_active'
                          ? 'Pedir a renovação'
                          : 'Subscrever o Pro'
                }}
            </a>
        </Button>
    </div>
</template>

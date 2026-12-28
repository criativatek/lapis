<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * Um interruptor por funcionalidade de IA.
 *
 * Grava logo ao carregar, fora do formulário da configuração: desligar uma
 * funcionalidade tem de ser um clique. As bloqueadas no código aparecem com o
 * motivo e sem botão.
 */
export type AiFeature = {
    value: string;
    label: string;
    capability: string;
    on: boolean;
    locked: boolean;
    lock_reason: string | null;
};

const props = defineProps<{
    features: AiFeature[];
    /** A IA global está desativada: uma funcionalidade ligada não faz pedidos. */
    engineOff: boolean;
    /** Limites guardados por capacidade: um 0 mantém a funcionalidade fechada. */
    quotas: Record<
        string,
        { user_daily?: number | null; organization_monthly?: number | null }
    >;
}>();

const saving = ref<string | null>(null);

function closedByLimit(feature: AiFeature): boolean {
    const quota = props.quotas[feature.capability];

    return quota?.user_daily === 0 || quota?.organization_monthly === 0;
}

function state(feature: AiFeature): string {
    if (feature.locked) {
        return 'Bloqueada';
    }

    if (!feature.on) {
        return 'Desligada';
    }

    return props.engineOff ? 'Ligada (sem efeito: IA desativada)' : 'Ligada';
}

function toggle(feature: AiFeature): void {
    // Só ligar pede confirmação: desligar tem de ser um clique.
    if (
        !feature.on &&
        !window.confirm(
            `Ligar «${feature.label}»? Tem efeito imediato para todas as organizações cujo plano a inclui.`,
        )
    ) {
        return;
    }

    saving.value = feature.value;
    router.put(
        `/admin/ai/features/${feature.value}`,
        { enabled: !feature.on },
        { preserveScroll: true, onFinish: () => (saving.value = null) },
    );
}
</script>

<template>
    <section
        aria-labelledby="interruptores-ia"
        class="rounded-lg border border-border p-4"
    >
        <h2 id="interruptores-ia" class="text-sm font-semibold">
            Ligar funcionalidades
        </h2>
        <p class="mt-1 text-xs text-muted-foreground">
            Cada uma liga-se e desliga-se em separado, com efeito no pedido
            seguinte. Só há pedidos quando a IA também está ativada acima.
            Turmas de apoio e Ensino Superior nunca usam IA.
        </p>
        <ul class="mt-3 divide-y divide-border">
            <li
                v-for="feature in features"
                :key="feature.value"
                class="flex items-start justify-between gap-3 py-2"
            >
                <div>
                    <p class="text-sm">{{ feature.label }}</p>
                    <p
                        v-if="feature.locked"
                        class="text-xs text-muted-foreground"
                    >
                        {{ feature.lock_reason }}
                    </p>
                    <p
                        v-else-if="closedByLimit(feature)"
                        class="text-xs text-amber-700 dark:text-amber-400"
                    >
                        O limite desta área está a 0: continua fechada mesmo
                        ligada, até alterar o limite.
                    </p>
                </div>
                <div class="flex shrink-0 items-center gap-2">
                    <span class="text-xs font-medium">{{ state(feature) }}</span>
                    <Button
                        v-if="!feature.locked"
                        type="button"
                        size="sm"
                        variant="outline"
                        :disabled="saving !== null"
                        :aria-label="`${feature.on ? 'Desligar' : 'Ligar'}: ${feature.label}`"
                        @click="toggle(feature)"
                    >
                        {{ feature.on ? 'Desligar' : 'Ligar' }}
                    </Button>
                </div>
            </li>
        </ul>
    </section>
</template>

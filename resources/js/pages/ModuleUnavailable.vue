<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Lock } from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import RequestAccessButton from '@/components/experimental-areas/RequestAccessButton.vue';
import type { ExperimentalAreaState } from '@/components/experimental-areas/types';
import {
    experimentalAreaJoinLabel,
    experimentalAreaStatusMessage,
} from '@/components/experimental-areas/types';
import { Button } from '@/components/ui/button';

/**
 * O que um professor vê ao abrir uma funcionalidade que o plano da organização
 * não inclui. Continua a ser um 403 no servidor (RequireModule); aqui só deixa
 * de parecer uma avaria. «Ver planos» só para quem pode mudar o plano — um
 * membro de uma organização institucional não pode.
 *
 * Numa área experimental com os pedidos abertos, o servidor manda também
 * `experimentalArea`: o botão «Pedir acesso experimental» (quando se pode
 * pedir) e o estado do pedido. Sem essa prop o ecrã é exatamente o de antes.
 */
const props = defineProps<{
    canManagePlan: boolean;
    /** Área que nenhum plano inclui: não se convida a mudar de plano. */
    experimental?: boolean;
    experimentalArea?: ExperimentalAreaState;
}>();

const requestLabel = computed(() =>
    props.experimentalArea
        ? experimentalAreaJoinLabel(props.experimentalArea)
        : undefined,
);

// Depois do fim, a área já não está «em fase experimental»: diz-se que a experimentação terminou.
const title = computed(() => {
    if (props.experimentalArea?.requestWindow === 'ended') {
        return 'A experimentação desta área terminou.';
    }

    return props.experimental
        ? 'Esta área está em fase experimental.'
        : 'Esta funcionalidade não está incluída no plano atual.';
});

const description = computed(() => {
    const area = props.experimentalArea;

    if (area) {
        const fresh =
            area.canRequest &&
            !area.needsNewAcceptance &&
            area.request?.status !== 'declined' &&
            area.request?.status !== 'cancelled' &&
            area.request?.status !== 'withdrawn' &&
            area.request?.status !== 'pending';
        const until = area.untilLabel ? ` até ${area.untilLabel}` : '';

        if (fresh) {
            return area.activation === 'self_service'
                ? `Pode ativar o acesso experimental gratuito${until}. Leia as condições e ative num só passo: a área fica disponível de imediato.`
                : `Pode pedir o acesso experimental gratuito${until}. Leia as condições e envie o pedido num só passo.`;
        }

        return experimentalAreaStatusMessage(area) ?? '';
    }

    if (props.experimental) {
        return 'Não vem incluída automaticamente em nenhum plano: o acesso é ativado caso a caso. Se precisar dela, fale connosco.';
    }

    return props.canManagePlan
        ? 'Pode ver o que cada plano inclui e mudar de plano quando quiser.'
        : 'Se precisar dela, fale com o responsável da sua organização.';
});
</script>

<template>
    <Head title="Funcionalidade não incluída" />

    <div class="mx-auto w-full max-w-2xl p-4">
        <EmptyState :icon="Lock" :title="title" :description="description">
            <template #action>
                <div class="flex flex-wrap justify-center gap-2">
                    <Button as-child variant="outline">
                        <Link href="/dashboard">Voltar ao painel</Link>
                    </Button>
                    <template v-if="experimentalArea">
                        <RequestAccessButton
                            v-if="experimentalArea.canRequest"
                            :area="experimentalArea.key"
                            :label="requestLabel"
                        />
                        <!-- Uma restrição da administração: a quem recorrer. -->
                        <Button
                            v-else-if="experimentalArea.restricted"
                            as-child
                        >
                            <Link
                                href="/support/novo"
                                data-test="experimental-restricted-contact"
                                >Contactar o suporte</Link
                            >
                        </Button>
                        <Button v-else-if="experimentalArea.request" as-child>
                            <Link
                                :href="experimentalArea.requestUrl"
                                data-test="experimental-request-status"
                                >Ver o pedido</Link
                            >
                        </Button>
                        <Button v-else as-child>
                            <Link href="/support/novo">Falar connosco</Link>
                        </Button>
                        <!-- Recusado: o passo seguinte também pode ser perguntar porquê. -->
                        <Button
                            v-if="
                                experimentalArea.canRequest &&
                                experimentalArea.request?.status === 'declined'
                            "
                            as-child
                            variant="ghost"
                        >
                            <Link
                                href="/support/novo"
                                data-test="experimental-declined-contact"
                                >Falar connosco</Link
                            >
                        </Button>
                    </template>
                    <Button v-else-if="experimental" as-child>
                        <Link href="/support/novo">Falar connosco</Link>
                    </Button>
                    <Button v-else-if="canManagePlan" as-child>
                        <Link href="/settings/plan">Ver planos</Link>
                    </Button>
                </div>
            </template>
        </EmptyState>
    </div>
</template>

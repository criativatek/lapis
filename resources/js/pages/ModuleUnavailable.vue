<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Lock } from '@lucide/vue';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';

/**
 * O que um professor vê ao abrir uma funcionalidade que o plano da organização
 * não inclui. Continua a ser um 403 no servidor (RequireModule); aqui só deixa
 * de parecer uma avaria. «Ver planos» só para quem pode mudar o plano — um
 * membro de uma organização institucional não pode.
 */
defineProps<{
    canManagePlan: boolean;
    /** Área que nenhum plano inclui: não se convida a mudar de plano. */
    experimental?: boolean;
}>();
</script>

<template>
    <Head title="Funcionalidade não incluída" />

    <div class="mx-auto w-full max-w-2xl p-4">
        <EmptyState
            :icon="Lock"
            :title="
                experimental
                    ? 'Esta área está em fase experimental.'
                    : 'Esta funcionalidade não está incluída no plano atual.'
            "
            :description="
                experimental
                    ? 'Não vem incluída automaticamente em nenhum plano: o acesso é ativado caso a caso. Se precisar dela, fale connosco.'
                    : canManagePlan
                      ? 'Pode ver o que cada plano inclui e mudar de plano quando quiser.'
                      : 'Se precisar dela, fale com o responsável da sua organização.'
            "
        >
            <template #action>
                <div class="flex flex-wrap justify-center gap-2">
                    <Button as-child variant="outline">
                        <Link href="/dashboard">Voltar ao painel</Link>
                    </Button>
                    <Button v-if="experimental" as-child>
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

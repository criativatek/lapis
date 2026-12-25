<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { PHASES } from '@/lib/collaborationRequests';
import type { LinkedDirectRequest } from '@/lib/collaborationRequests';

/**
 * OS PEDIDOS A COLEGAS FEITOS A PARTIR DESTE CONTEXTO (0.260.0): o aluno, na ficha e na
 * «Evolução do aluno», ou uma medida. Só para quem os fez — o servidor só os envia a quem pediu,
 * pela ligação local da sua conta —, e só o tipo, o estado, a fase e o colega. Nunca texto.
 */
withDefaults(
    defineProps<{
        requests: LinkedDirectRequest[];
        title?: string;
    }>(),
    { title: 'Pedidos a colegas' },
);
</script>

<template>
    <section v-if="requests.length > 0" class="space-y-1 print:hidden" data-testid="linked-direct-requests">
        <h2 class="text-sm font-medium">{{ title }}</h2>
        <ul class="space-y-1">
            <li v-for="(request, index) in requests" :key="index">
                <Link
                    :href="request.href"
                    class="inline-flex min-h-11 flex-wrap items-center gap-2 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    data-testid="linked-direct-request"
                >
                    <span class="rounded-full border px-2 py-0.5 text-xs font-medium" :class="PHASES[request.phase].tone">{{ PHASES[request.phase].label }}</span>
                    <span>{{ request.kind_label }}</span>
                    <span class="text-xs text-muted-foreground">{{ request.status_label }} · {{ request.counterpart }}<template v-if="request.student"> · sobre {{ request.student }}</template></span>
                    <span class="text-primary underline underline-offset-4">Ver pedido</span>
                </Link>
            </li>
        </ul>
        <p class="text-xs text-muted-foreground">Esta ligação só fica visível para si; quem recebe lê apenas o que está escrito no pedido.</p>
    </section>
</template>

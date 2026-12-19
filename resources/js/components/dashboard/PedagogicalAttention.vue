<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import SectionHeading from '@/components/dashboard/SectionHeading.vue';
import type { AttentionData, AttentionItem } from '@/lib/dashboard';

/**
 * «Atenção pedagógica»: até três linhas — pedidos de colaboração à espera de resposta, compromissos
 * com prazo (e pedidos enviados com o prazo ultrapassado) e medidas de alunos acompanhados a rever —,
 * cada uma só quando é maior que zero. Contagens e ligações, nunca o tipo do pedido, um aluno ou um
 * texto. Sem nada, uma frase que o diz. O que já está na fila «Por fazer» não se repete aqui.
 */
const props = defineProps<{ attention: AttentionData }>();

function sentence(item: AttentionItem): string {
    const one = item.count === 1;

    switch (item.key) {
        case 'requests_awaiting':
            return one ? '1 pedido de colaboração à espera da sua resposta' : `${item.count} pedidos de colaboração à espera da sua resposta`;
        case 'commitments':
            return one ? '1 compromisso com prazo' : `${item.count} compromissos com prazo`;
        case 'overdue_sent':
            return one ? '1 pedido enviado com prazo ultrapassado' : `${item.count} pedidos enviados com prazo ultrapassado`;
        case 'measures_to_review':
            return one ? '1 medida de alunos acompanhados a rever' : `${item.count} medidas de alunos acompanhados a rever`;
    }
}

const items = computed(() => props.attention.items.filter((item) => item.count > 0));
</script>

<template>
    <section class="flex flex-col gap-2.5" aria-labelledby="dash-attention" data-testid="pedagogical-attention">
        <SectionHeading id="dash-attention" title="Atenção pedagógica" />

        <ul v-if="items.length > 0" class="flex flex-col divide-y divide-border rounded-xl border border-border bg-card">
            <li v-for="item in items" :key="item.key">
                <Link :href="item.href" class="flex min-h-11 items-center justify-between gap-3 px-4 py-2 text-sm hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none" :data-testid="`attention-${item.key}`">
                    <span>{{ sentence(item) }}</span>
                    <span class="font-semibold whitespace-nowrap text-primary">Ver</span>
                </Link>
            </li>
        </ul>
        <p v-else class="rounded-xl border border-border bg-card px-4 py-3 text-sm text-muted-foreground" data-testid="attention-empty">Sem pedidos nem prazos por tratar.</p>
    </section>
</template>

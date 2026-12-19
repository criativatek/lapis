<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * A sub-navegação da área «Acompanhamento» (E13, D10). SÓ mostra os separadores
 * que existem: «Visão geral» (a porta da área), «Alunos acompanhados», «Horários
 * e apoios», «Diário», «Medidas e adaptações», «Objetivos e progresso» e «Biblioteca», e «Acompanhamentos da
 * organização» para quem gere as atribuições de uma instituição.
 *
 * NÃO HÁ UM SEPARADOR «AGENDA E PENDÊNCIAS»: a agenda do dia, o que está por
 * registar, as próximas sessões e os prazos já são as secções da «Visão geral»,
 * e uma segunda página mais vazia só duplicaria o que ali está. Nada de
 * marcadores «em breve».
 *
 * Os alvos têm no mínimo 44 px de altura (telemóvel) e a faixa desliza na
 * horizontal em vez de quebrar.
 *
 * «Pedidos» (E14): os pedidos de colaboração recebidos e enviados. A contagem dos que
 * esperam uma ação de quem lê está na entrada «Acompanhamento» da navegação (só o
 * número, nunca conteúdo) e no topo da própria página.
 */
type Tab = 'overview' | 'students' | 'supports' | 'diary' | 'measures' | 'goals' | 'requests' | 'library' | 'organization';

const props = defineProps<{
    current: Tab;
    area: { organization: boolean };
}>();

const tabs = computed(() => {
    const list: { key: Tab; label: string; href: string }[] = [
        { key: 'overview', label: 'Visão geral', href: '/acompanhamento' },
        { key: 'students', label: 'Alunos acompanhados', href: '/acompanhamento/alunos' },
        { key: 'supports', label: 'Horários e apoios', href: '/acompanhamento/horarios' },
        { key: 'diary', label: 'Diário', href: '/acompanhamento/diario' },
        { key: 'measures', label: 'Medidas e adaptações', href: '/acompanhamento/medidas' },
        // Objetivos individuais (EE10): os dos alunos que acompanho hoje.
        { key: 'goals', label: 'Objetivos e progresso', href: '/acompanhamento/objetivos' },
        // Pedidos de colaboração (E14): recebidos e enviados.
        { key: 'requests', label: 'Pedidos', href: '/colaboracao/pedidos' },
        // A biblioteca pessoal (EE17): recursos e estratégias, e as etiquetas do diário.
        { key: 'library', label: 'Biblioteca', href: '/acompanhamento/biblioteca' },
    ];

    if (props.area.organization) {
        list.push({ key: 'organization', label: 'Acompanhamentos da organização', href: '/acompanhamento/organizacao' });
    }

    return list;
});
</script>

<template>
    <!-- Em ecrãs estreitos os separadores passam à linha seguinte: todos à vista,
         nunca escondidos numa faixa que desliza sem indicação. -->
    <nav aria-label="Educação Especial e Inclusão" class="-mx-4 mb-6 border-b border-border px-4">
        <ul class="flex flex-wrap gap-x-1" data-testid="accompaniment-tabs">
            <li v-for="tab in tabs" :key="tab.key">
                <Link
                    :href="tab.href"
                    :aria-current="tab.key === current ? 'page' : undefined"
                    class="inline-flex min-h-11 items-center border-b-2 px-3 text-sm font-medium"
                    :class="
                        tab.key === current
                            ? 'border-primary text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    "
                >
                    {{ tab.label }}
                </Link>
            </li>
        </ul>
    </nav>
</template>

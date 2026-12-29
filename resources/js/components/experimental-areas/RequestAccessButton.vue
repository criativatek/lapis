<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { experimentalAreaRequestUrl } from './areas';

/**
 * «Pedir acesso experimental» — o botão comum a todos os sítios que convidam a pedir o acesso a
 * uma área experimental (página pública das condições, ecrã de área indisponível, página comercial).
 *
 * Leva ao ecrã do pedido (`experimental-areas.request.show`), onde o professor lê o resumo das condições,
 * marca a aceitação (nunca pré-selecionada) e envia o pedido (`POST experimental-areas.request`):
 * a aceitação versionada exige que o texto aceite esteja à vista, por isso não se envia daqui às
 * cegas. Sem sessão, o mesmo endereço passa primeiro pela entrada na conta.
 *
 * Só se mostra quando o servidor diz que os pedidos estão abertos; o botão não decide nada.
 */
const props = withDefaults(
    defineProps<{
        /** A chave do módulo da área (por exemplo, `accompaniment`). */
        area: string;
        label?: string;
    }>(),
    { label: 'Pedir acesso experimental' },
);

const href = computed(() => experimentalAreaRequestUrl(props.area));
</script>

<template>
    <Button v-if="href" as-child class="min-h-11">
        <Link :href="href" data-test="request-experimental-access">{{
            label
        }}</Link>
    </Button>
</template>

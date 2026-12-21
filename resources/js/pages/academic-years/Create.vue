<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import type { YearData } from './Form.vue';
import Form from './Form.vue';

type Option = { value: string; label: string };

/**
 * CRIAR UM ANO LETIVO É O ANO E OS SEUS PERÍODOS, e mais nada.
 *
 * Os feriados e as interrupções não estão aqui de propósito: uma exceção letiva
 * pertence a um ano, e o ano tem de existir — gravado — antes de haver a que a
 * agarrar. Aparecem em «Editar ano letivo», assim que este passo terminar.
 */
const props = defineProps<{
    statuses: Option[];
    periodKinds: Option[];
    /** Valores iniciais (ano escolar habitual, e «Ativo» no primeiro ano): sugestões, nunca obrigações. */
    suggestion?: Omit<YearData, 'country_code' | 'region_code'>;
}>();

const initial = computed<YearData | undefined>(() => (props.suggestion ? { country_code: 'PT', region_code: null, ...props.suggestion } : undefined));
</script>

<template>
    <Head title="Novo ano letivo" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading
            title="Novo ano letivo"
            description="Confirme as datas sugeridas com o calendário da sua escola: o ano e os períodos de avaliação mudam-se aqui. Os feriados e as interrupções acrescentam-se a seguir, na página do ano."
        />
        <Form
            :statuses="statuses"
            :period-kinds="periodKinds"
            :initial="initial"
            submit-url="/academic-years"
            method="post"
        />
    </div>
</template>

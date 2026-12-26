<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

// As condições a aceitar. TEXTO PROPOSTO, «a aprovar»: a versão que se regista na auditoria é
// ExperimentalPeriod::CONDITIONS_VERSION — mudar o texto obriga a mudar a versão.
defineOptions({
    layout: {
        title: 'Ensino superior — fase experimental',
        description: 'Leia as condições antes de ativar.',
    },
});

defineProps<{ until: string | null }>();

const form = useForm({ accept: false });

function submit(): void {
    form.post('/ensino-superior/ativar');
}
</script>

<template>
    <Head title="Ativar o ensino superior" />

    <form class="space-y-4" @submit.prevent="submit">
        <ul
            class="list-disc space-y-2 pl-5 text-sm"
            data-test="experimental-conditions"
        >
            <li>
                <strong>É experimental.</strong> Pode mudar, ter falhas ou
                deixar de estar disponível. Confirme sempre os resultados antes
                de os usar; a pauta oficial é a da sua instituição.
            </li>
            <li>
                <strong>É gratuito durante a experimentação</strong
                ><template v-if="until"> (prevista até {{ until }})</template>.
                Não há cobrança automática no fim.
            </li>
            <li>
                <strong>Avisamos com antecedência</strong> antes de qualquer
                mudança das condições. Nada passa a ser pago sem a sua
                aceitação.
            </li>
            <li>
                <strong>Use apenas dados fictícios.</strong> Os textos legais
                sobre o ensino superior ainda não estão aprovados: não introduza
                nomes, números ou classificações de estudantes reais.
            </li>
            <li>
                <strong>O que introduzir pode não poder ser retirado.</strong>
                Nesta fase, a aplicação não permite eliminar estudantes nem
                unidades curriculares.
            </li>
            <li>
                <strong
                    >Se as condições mudarem ou a experimentação
                    terminar</strong
                >, os seus dados não são apagados automaticamente por esse
                motivo, e pode sempre exportá-los em Configurações › Perfil,
                «Exportar os meus dados».
            </li>
        </ul>

        <label class="flex min-h-11 items-start gap-3 text-sm">
            <input
                v-model="form.accept"
                type="checkbox"
                class="mt-1 size-4 shrink-0 accent-primary"
                data-test="accept-conditions"
            />
            <span
                >Li e aceito. Vou usar apenas dados fictícios até ser informado
                de que os textos aplicáveis estão em vigor.</span
            >
        </label>
        <InputError :message="form.errors.accept" />

        <Button
            type="submit"
            class="min-h-11 w-full"
            :disabled="!form.accept || form.processing"
            data-test="activate-higher"
            >Ativar o ensino superior</Button
        >
        <Button variant="ghost" class="min-h-11 w-full" as-child>
            <Link href="/dashboard" data-test="activate-later">Agora não</Link>
        </Button>
    </form>
</template>

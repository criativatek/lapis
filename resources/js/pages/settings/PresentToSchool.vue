<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import PresentToSchool from '@/components/present-to-school/PresentToSchool.vue';

/**
 * Configurações › Apresentar à minha escola — o mesmo recurso da página
 * pública, com o nome da conta já na assinatura (editável, só no navegador).
 * Não é uma tarefa nem um passo da configuração: está aqui para quem o
 * procurar, em todos os planos.
 */
defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Apresentar o Lapispro à minha escola',
                href: '/settings/apresentar-a-minha-escola',
            },
        ],
    },
});

defineProps<{
    siteUrl: string;
    pdfUrl: string;
    pdfSize: string | null;
}>();

const page = usePage();
const teacherName = computed(() => page.props.auth.user?.name ?? null);
</script>

<template>
    <Head title="Apresentar o Lapispro à minha escola" />

    <h1 class="sr-only">Apresentar o Lapispro à minha escola</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Apresentar o Lapispro à minha escola"
            description="Uma sugestão de mensagem para a Direção da sua escola e uma apresentação institucional em PDF, de utilização facultativa."
        />

        <PresentToSchool
            variant="app"
            :heading-level="3"
            :site-url="siteUrl"
            :pdf-url="pdfUrl"
            :pdf-size="pdfSize"
            :teacher-name="teacherName"
        />
    </div>
</template>

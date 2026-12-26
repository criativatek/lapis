<script setup lang="ts">
import LapisHelp from '@/components/lapis/LapisHelp.vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import AppLayout from '@/layouts/app/AppSidebarLayout.vue';
import type { BreadcrumbItem } from '@/types';

const { breadcrumbs = [] } = defineProps<{
    breadcrumbs?: BreadcrumbItem[];
}>();
</script>

<template>
    <!-- As faixas do topo vivem DENTRO do AppSidebarLayout (AppBanners) — a
         sidebar é fixa e uma faixa montada aqui fora ficava-lhe por baixo
         (SUP-8Y3Q5Y). -->
    <AppLayout :breadcrumbs="breadcrumbs">
        <slot />
    </AppLayout>
    <!-- «Reportar problema» (IssueReporter) e, com a chave experimental, o «Lápis». -->
    <LapisHelp />
    <!-- «Tens alterações por guardar»: uma guarda para os formulários que se registam
         (useUnsavedForms). Sem nenhum registado, não ouve nem mostra nada. -->
    <UnsavedFormsGuard />
</template>

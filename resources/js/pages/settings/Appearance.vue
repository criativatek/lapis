<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import Heading from '@/components/Heading.vue';
import LapisPresenceChoice from '@/components/lapis/LapisPresenceChoice.vue';
import { edit } from '@/routes/appearance';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Definições de aparência',
                href: edit(),
            },
        ],
    },
});

const page = usePage();
</script>

<template>
    <Head title="Definições de aparência" />

    <h1 class="sr-only">Definições de aparência</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Aparência"
            description="Alterar as definições de aparência da sua conta"
        />
        <AppearanceTabs />
        <!-- Só com o «Lápis» ligado no servidor. -->
        <LapisPresenceChoice v-if="page.props.lapisCharacter" class="max-w-md" />
    </div>
</template>

<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import MarketingShell from '@/components/marketing/MarketingShell.vue';
import PresentToSchool from '@/components/present-to-school/PresentToSchool.vue';

/**
 * /recursos/apresentar-a-minha-escola — pública, sem registo e igual para
 * todos. O nome da assinatura fica sempre «[Nome do docente]» aqui; nas
 * Configurações é pré-preenchido com o nome da conta (no navegador).
 */
defineProps<{
    seoTitle: string;
    contactEmail: string | null;
    siteUrl: string;
    pdfUrl: string;
    pdfSize: string | null;
}>();
</script>

<template>
    <Head :title="seoTitle" />

    <MarketingShell :contact-email="contactEmail">
        <section class="px-4 py-14 sm:px-6 sm:py-20">
            <div class="mx-auto w-full max-w-5xl">
                <nav
                    aria-label="Caminho de navegação"
                    class="flex min-w-0 items-center gap-2 text-sm text-muted-foreground"
                >
                    <Link
                        href="/recursos"
                        class="shrink-0 rounded underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        Recursos
                    </Link>
                    <span aria-hidden="true">›</span>
                    <span class="min-w-0 truncate"
                        >Apresentar o LÁPISPRO à minha escola</span
                    >
                </nav>

                <h1
                    class="mt-6 text-4xl leading-tight font-semibold tracking-tight text-balance sm:text-5xl"
                >
                    Apresentar o LÁPISPRO à minha escola
                </h1>
                <p
                    class="mt-5 max-w-[68ch] text-lg leading-relaxed text-muted-foreground"
                >
                    Se pretender dar a conhecer o LÁPISPRO à Direção da sua
                    escola, disponibilizamos uma sugestão de mensagem que poderá
                    adaptar livremente, acompanhada de informação sobre as
                    funcionalidades, a segurança e a proteção de dados da
                    plataforma.
                </p>

                <div class="mt-10">
                    <PresentToSchool
                        variant="public"
                        :site-url="siteUrl"
                        :pdf-url="pdfUrl"
                        :pdf-size="pdfSize"
                    />
                </div>
            </div>
        </section>
    </MarketingShell>
</template>

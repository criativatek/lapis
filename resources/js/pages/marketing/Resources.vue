<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { GUIDES } from '@/components/marketing/guides';
import MarketingShell from '@/components/marketing/MarketingShell.vue';

defineProps<{
    seoTitle: string;
    contactEmail: string | null;
}>();
</script>

<template>
    <Head :title="seoTitle" />

    <MarketingShell :contact-email="contactEmail">
        <section class="px-4 py-16 sm:px-6 sm:py-24">
            <div class="mx-auto w-full max-w-4xl">
                <nav
                    aria-label="Breadcrumb"
                    class="text-sm text-muted-foreground"
                >
                    Recursos
                </nav>
                <h1
                    class="mt-5 text-4xl font-semibold tracking-tight text-balance sm:text-5xl"
                >
                    Recursos para professores
                </h1>
                <p
                    class="mt-5 max-w-[70ch] text-lg leading-relaxed text-muted-foreground"
                >
                    Guias práticos sobre avaliação e organização do trabalho
                    docente, com exemplos completos. São úteis com ou sem o
                    Lapispro.
                </p>

                <div class="mt-12 grid gap-5">
                    <article
                        v-for="guide in GUIDES"
                        :key="guide.slug"
                        class="rounded-2xl border border-slate-200 bg-white p-6 card-soft sm:p-8"
                    >
                        <p class="text-xs font-medium text-muted-foreground">
                            Revisto a 16 de dezembro de 2026
                        </p>
                        <h2
                            class="mt-3 text-xl font-semibold tracking-tight sm:text-2xl"
                        >
                            {{ guide.h1 }}
                        </h2>
                        <p
                            class="mt-3 max-w-[70ch] leading-relaxed text-muted-foreground"
                        >
                            {{ guide.summary }}
                        </p>
                        <Link
                            :href="`/recursos/${guide.slug}`"
                            class="group mt-5 inline-flex items-center gap-2 text-sm font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            Ler o guia
                            <ArrowRight
                                aria-hidden="true"
                                class="size-4 transition-transform group-hover:translate-x-0.5"
                            />
                        </Link>
                    </article>
                </div>

                <!-- Não é um guia: o recurso facultativo para apresentar a plataforma à Direção. A
                     introdução acima fala dos guias; este tem o seu próprio subtítulo. -->
                <h2
                    class="mt-14 text-2xl font-semibold tracking-tight"
                    id="recursos-para-a-escola"
                >
                    Para apresentar o Lapispro à sua escola
                </h2>
                <article
                    class="mt-5 rounded-2xl border border-slate-200 bg-white p-6 card-soft sm:p-8"
                    data-testid="resources-present-to-school"
                >
                    <p class="text-xs font-medium text-muted-foreground">
                        Mensagem e apresentação em PDF
                    </p>
                    <h3
                        class="mt-3 text-xl font-semibold tracking-tight sm:text-2xl"
                    >
                        Apresentar o Lapispro à minha escola
                    </h3>
                    <p
                        class="mt-3 max-w-[70ch] leading-relaxed text-muted-foreground"
                    >
                        Uma sugestão de mensagem para a Direção, que pode
                        adaptar livremente, e uma apresentação institucional de
                        uma página sobre as funcionalidades, a segurança e a
                        proteção de dados. De utilização facultativa.
                    </p>
                    <Link
                        href="/recursos/apresentar-a-minha-escola"
                        class="group mt-5 inline-flex items-center gap-2 text-sm font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        Ver o recurso
                        <ArrowRight
                            aria-hidden="true"
                            class="size-4 transition-transform group-hover:translate-x-0.5"
                        />
                    </Link>
                </article>
            </div>
        </section>
    </MarketingShell>
</template>

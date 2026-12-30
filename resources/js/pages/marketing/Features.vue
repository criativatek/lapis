<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight, Sparkles } from '@lucide/vue';
import type { PublicExperimentalAreas } from '@/components/landing/experimentalAreas';
import LandingExperimentalAreas from '@/components/landing/LandingExperimentalAreas.vue';
import LandingFinalCta from '@/components/landing/LandingFinalCta.vue';
import type { Offer } from '@/components/landing/offer';
import { CAPTURES } from '@/components/marketing/captures';
import ColorBand from '@/components/marketing/ColorBand.vue';
import MarketingShell from '@/components/marketing/MarketingShell.vue';
import PageHero from '@/components/marketing/PageHero.vue';

defineProps<{
    seoTitle: string;
    contactEmail: string | null;
    offer: Offer;
    /** Só com a Educação Especial e Inclusão aberta; desligada, não vem. */
    experimentalAreas?: PublicExperimentalAreas;
}>();

const areas = [
    {
        title: 'Avaliação de alunos',
        body: 'Critérios, domínios, ponderações e a escala da sua escola, com um cálculo que explica cada número. Avaliação em falta nunca conta como zero.',
        href: '/funcionalidades/avaliacao',
    },
    {
        title: 'Turmas e alunos',
        body: 'Importe a lista da turma e as fotografias que a escola já lhe deu, e prepare o ano seguinte sem recomeçar do zero.',
        href: '/funcionalidades/turmas',
    },
    {
        title: 'Acompanhamento pedagógico',
        body: 'A evolução de cada aluno por domínio e por período, estratégias e medidas, e registos que não entram no cálculo.',
        href: '/funcionalidades/acompanhamento',
    },
    {
        title: 'Aulas, sumários e horário',
        body: 'O horário da semana, os sumários, as sequências que reutiliza e a agenda do ano, ao lado das turmas e das classificações.',
        href: '/funcionalidades/aulas-e-sumarios',
    },
    {
        title: 'Relatórios e pautas',
        body: 'Relatórios que partem do que já registou, pautas por período e o pacote para a reunião de avaliação.',
        href: '/funcionalidades/relatorios',
    },
    {
        title: 'Educação Especial e Inclusão',
        body: 'Em fase experimental: acompanhamento de alunos com ou sem turma, medidas e adaptações, objetivos, apoios no horário e trabalho em equipa.',
        href: '/funcionalidades/educacao-especial-e-inclusao',
    },
    {
        title: 'Colaboração',
        body: 'Pedidos de colaboração entre colegas com prazos e respostas registadas, e partilha da configuração de avaliação.',
        href: '/funcionalidades/colaboracao',
    },
    {
        title: 'Importar e exportar',
        body: 'Correções do Intuitivo, grelhas do INOVAR, listas de turma em Excel e uma cópia completa dos seus dados.',
        href: '/funcionalidades/importar-e-exportar',
    },
] as const;
</script>

<template>
    <Head :title="seoTitle" />

    <MarketingShell v-slot="{ authenticated }" :contact-email="contactEmail">
        <PageHero
            eyebrow="Avaliar. Compreender. Agir."
            title="Tudo o que o Lapispro faz, pela ordem do ano letivo"
            lead="Do perfil de avaliação no início do ano ao relatório no fim do período, passando pelas aulas, pelo acompanhamento de cada aluno e pela colaboração com colegas. Cada área tem uma página com o que faz e para que serve."
            :image="CAPTURES.aulas"
            image-kind="screenshot"
            :authenticated="authenticated"
        />

        <ColorBand
            eyebrow="Um ano letivo completo"
            title="O trabalho do professor, ligado de ponta a ponta."
        >
            <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
                <Link
                    v-for="area in areas"
                    :key="area.href"
                    :href="area.href"
                    class="group flex flex-col rounded-3xl bg-white p-6 card-soft transition-transform motion-safe:hover:-translate-y-1"
                >
                    <h2 class="text-lg font-semibold tracking-tight">
                        {{ area.title }}
                    </h2>
                    <p
                        class="mt-3 flex-1 text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ area.body }}
                    </p>
                    <span
                        class="mt-5 inline-flex items-center gap-2 text-sm font-medium text-blue-700"
                    >
                        Saber mais
                        <ArrowRight class="size-4" aria-hidden="true" />
                    </span>
                </Link>
            </div>
        </ColorBand>

        <LandingExperimentalAreas
            v-if="experimentalAreas"
            :areas="experimentalAreas"
        />

        <section class="px-4 py-14 sm:px-6 sm:py-20">
            <div
                class="mx-auto flex max-w-4xl gap-5 rounded-3xl bg-blue-50 p-7 sm:p-9"
            >
                <Sparkles
                    class="mt-1 size-6 shrink-0 text-blue-700"
                    aria-hidden="true"
                />
                <div>
                    <h2 class="text-xl font-semibold tracking-tight">
                        Apoio com inteligência artificial
                    </h2>
                    <p class="mt-2 leading-relaxed text-slate-700">
                        Inteligência artificial que apoia — propostas de
                        estratégias e revisão da redação de relatórios — a
                        partir do que o Lapispro já calculou. O professor decide
                        sempre.
                    </p>
                    <p class="mt-2 font-medium text-slate-900">
                        {{ offer.aiNotice }}
                    </p>
                    <Link
                        href="/#ia"
                        class="mt-4 inline-flex text-sm font-medium text-blue-700 underline underline-offset-4"
                        >Conhecer o apoio da IA</Link
                    >
                </div>
            </div>
        </section>

        <LandingFinalCta :authenticated="authenticated" />
    </MarketingShell>
</template>

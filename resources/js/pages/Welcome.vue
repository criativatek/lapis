<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ArrowRight,
    CalendarDays,
    Database,
    EyeOff,
    HeartHandshake,
    KeyRound,
    Scale,
    UsersRound,
} from '@lucide/vue';
import type { PublicExperimentalAreas } from '@/components/landing/experimentalAreas';
import LandingAi from '@/components/landing/LandingAi.vue';
import LandingExperimentalAreas from '@/components/landing/LandingExperimentalAreas.vue';
import LandingFinalCta from '@/components/landing/LandingFinalCta.vue';
import type { Offer } from '@/components/landing/offer';
import { CAPTURES } from '@/components/marketing/captures';
import ColorBand from '@/components/marketing/ColorBand.vue';
import MarketingShell from '@/components/marketing/MarketingShell.vue';
import PageHero from '@/components/marketing/PageHero.vue';
import { Button } from '@/components/ui/button';

/**
 * The home page of the marketing site.
 *
 * NO PLANS HERE. Since 0.94.0 they live on /planos (marketing/Plans.vue), so
 * this page stopped rendering them; the merge of the product lineage briefly
 * left a plans/founder prop pair behind that nothing sent and nothing read.
 *
 * Since 0.94.0 it is a front door, not the whole house: each area of the
 * product has its own page (see App\Support\Seo\PublicPages), and this one
 * says what the product is, shows it once, and points at the rest. That is
 * also why it no longer carries the plans: /planos does, with the same
 * component, and a visitor who wants prices is one click away.
 *
 * THE FIRST SCREEN IS A DOOR (0.302.0). One H1 in two sizes, no lead, the
 * way in to the application first and the capture beside it. The four fact
 * cards that sat under it went: what they said lives where it is explained
 * (the calculation rules on /funcionalidades, pseudonyms and two-step sign-in
 * on /seguranca, the free plan on /planos). The opening does not mention the
 * AI; the section about it further down does.
 *
 * The SEO tags are NOT here: they live in resources/views/app.blade.php, which
 * is rendered even when the SSR process (resources/js/ssr.ts) is down. This
 * <Head> only sets the tab title.
 */

defineProps<{
    contactEmail: string | null;
    offer: Offer;
    /**
     * Só com a Educação Especial e Inclusão aberta (`PublicExperimentalAreas`).
     * Desligada, o servidor não manda a prop e a página fica a de sempre.
     */
    experimentalAreas?: PublicExperimentalAreas;
}>();

const areas = [
    {
        icon: CalendarDays,
        title: 'Planeamento e organização',
        body: 'O ano letivo, as turmas, o horário e as aulas com sumário, preparados a partir dos documentos que a escola já emite.',
        links: [
            {
                label: 'Aulas, sumários e horário',
                href: '/funcionalidades/aulas-e-sumarios',
            },
            { label: 'Turmas e alunos', href: '/funcionalidades/turmas' },
            {
                label: 'Importar e exportar',
                href: '/funcionalidades/importar-e-exportar',
            },
        ],
    },
    {
        icon: Scale,
        title: 'Avaliação das aprendizagens',
        body: 'Critérios, ponderações e escala definidos pela escola. O cálculo é transparente e a classificação é sempre decidida pelo professor.',
        links: [
            { label: 'Avaliação', href: '/funcionalidades/avaliacao' },
            {
                label: 'Relatórios e pautas',
                href: '/funcionalidades/relatorios',
            },
        ],
    },
    {
        icon: HeartHandshake,
        title: 'Acompanhamento e inclusão',
        body: 'A evolução de cada aluno, as estratégias e medidas adotadas e o acompanhamento em Educação Especial e Inclusão (em fase experimental).',
        links: [
            {
                label: 'Acompanhamento',
                href: '/funcionalidades/acompanhamento',
            },
            {
                label: 'Educação Especial e Inclusão',
                href: '/funcionalidades/educacao-especial-e-inclusao',
            },
        ],
    },
    {
        icon: UsersRound,
        title: 'Colaboração entre professores',
        body: 'Pedidos entre colegas, com prazos e respostas registadas, e partilha da configuração de avaliação.',
        links: [{ label: 'Colaboração', href: '/funcionalidades/colaboracao' }],
    },
] as const;

const measures = [
    {
        icon: EyeOff,
        title: 'Identidade separada',
        body: 'Nome cifrado à parte; o pseudónimo é o que circula.',
    },
    {
        icon: Database,
        title: 'Isolamento no servidor',
        body: 'Cada organização só vê o seu contexto, em todas as consultas.',
    },
    {
        icon: KeyRound,
        title: 'Registo de operações',
        body: 'As ações relevantes ficam ligadas a quem as realizou.',
    },
] as const;

const guides = [
    {
        title: 'Como calcular uma classificação com critérios e ponderações',
        href: '/recursos/calcular-classificacao-com-ponderacoes',
    },
    {
        title: 'Avaliação em falta não é zero',
        href: '/recursos/avaliacao-em-falta-nao-e-zero',
    },
    {
        title: 'Grelha de avaliação por domínios: como montar',
        href: '/recursos/grelha-de-avaliacao-por-dominios',
    },
] as const;
</script>

<template>
    <!--
        MUST MATCH App\Support\Seo\LandingSeo::TITLE, which is what the server
        renders and what a crawler reads. The formatter in inertia.ts leaves a
        title that already names the brand alone, so this one survives intact
        instead of coming out as «… - Lapispro».
    -->
    <Head title="Lapispro — Plataforma de apoio aos professores" />

    <MarketingShell v-slot="{ authenticated }" :contact-email="contactEmail">
        <PageHero
            eyebrow="Avaliar. Compreender. Agir."
            title="Plataforma de apoio aos professores"
            title-secondary="na organização e gestão do trabalho letivo"
            title-highlight="professores"
            :image="CAPTURES.pauta"
            image-kind="screenshot"
            :authenticated="authenticated"
        >
            <template #secondary>
                <Button
                    as-child
                    variant="outline"
                    size="lg"
                    class="w-full border-blue-200 text-blue-700 hover:bg-blue-50 hover:text-blue-800 sm:w-auto"
                >
                    <Link href="/funcionalidades"
                        >Conhecer as funcionalidades</Link
                    >
                </Button>
            </template>
        </PageHero>

        <ColorBand
            id="visao-integrada"
            eyebrow="O Lapispro"
            title="Uma visão integrada do trabalho pedagógico"
            lead="Do planeamento à avaliação, do acompanhamento dos alunos ao trabalho com os colegas: a informação é registada uma vez e serve todas as áreas."
        >
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div
                    v-for="area in areas"
                    :key="area.title"
                    class="flex flex-col rounded-2xl border border-slate-200 bg-white p-5"
                >
                    <component
                        :is="area.icon"
                        aria-hidden="true"
                        class="size-5 text-blue-700"
                    />
                    <h3 class="mt-3 font-semibold tracking-tight">
                        {{ area.title }}
                    </h3>
                    <p
                        class="mt-1.5 flex-1 text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ area.body }}
                    </p>
                    <ul class="mt-4 space-y-1.5 border-t border-slate-100 pt-3">
                        <li v-for="link in area.links" :key="link.href">
                            <Link
                                :href="link.href"
                                class="group inline-flex items-center gap-1.5 text-sm font-medium text-blue-700 hover:text-blue-800 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                {{ link.label }}
                                <ArrowRight
                                    aria-hidden="true"
                                    class="size-3.5 transition-transform duration-300 group-hover:translate-x-0.5"
                                />
                            </Link>
                        </li>
                    </ul>
                </div>
            </div>
            <Link
                href="/funcionalidades"
                class="mt-6 inline-flex items-center gap-2 text-sm font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                Ver todas as funcionalidades
                <ArrowRight class="size-4" aria-hidden="true" />
            </Link>
        </ColorBand>

        <LandingExperimentalAreas
            v-if="experimentalAreas"
            :areas="experimentalAreas"
        />

        <LandingAi :offer="offer" />

        <ColorBand
            eyebrow="Configuração"
            title="Adapta-se à organização da sua escola"
            lead="Escalas, menções, domínios e ponderações próprios, períodos ou semestres, o calendário e o horário da escola. Pensado a partir da escola portuguesa, com ligação ao Inovar e ao Intuitivo, e configurável para outras formas de organização."
        />

        <ColorBand
            tone="emerald"
            eyebrow="Segurança e dados"
            title="Dados de alunos exigem proteção desde a origem."
            lead="Nomes cifrados e separados, isolamento por organização no servidor, dois fatores e passkeys, registo de operações, IA com dados pseudonimizados."
        >
            <div class="grid gap-4 sm:grid-cols-3">
                <div
                    v-for="measure in measures"
                    :key="measure.title"
                    class="rounded-2xl bg-white p-5 card-soft"
                >
                    <component
                        :is="measure.icon"
                        aria-hidden="true"
                        class="size-5 text-emerald-700"
                    />
                    <h3 class="mt-3 font-semibold tracking-tight">
                        {{ measure.title }}
                    </h3>
                    <p
                        class="mt-1.5 text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ measure.body }}
                    </p>
                </div>
            </div>
            <Link
                href="/seguranca"
                class="group mt-6 inline-flex items-center gap-2 rounded-full bg-emerald-700 px-5 py-2.5 text-sm font-medium text-white transition-colors hover:bg-emerald-800 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                Como protegemos os dados
                <ArrowRight
                    aria-hidden="true"
                    class="size-4 transition-transform duration-300 group-hover:translate-x-0.5"
                />
            </Link>
        </ColorBand>

        <section class="py-14 sm:py-20">
            <div class="mx-auto w-full max-w-6xl px-6 sm:px-8">
                <div class="max-w-3xl">
                    <p
                        class="text-xs font-semibold tracking-[0.14em] text-blue-700 uppercase"
                    >
                        Guias práticos
                    </p>
                    <h2
                        class="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl"
                    >
                        Recursos para professores
                    </h2>
                </div>
                <ul
                    class="mt-6 divide-y divide-slate-200 border-y border-slate-200"
                >
                    <li v-for="guide in guides" :key="guide.href">
                        <Link
                            :href="guide.href"
                            class="group flex items-center justify-between gap-4 py-3.5 text-[15px] font-medium text-slate-800 hover:text-blue-700 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {{ guide.title }}
                            <ArrowRight
                                aria-hidden="true"
                                class="size-4 shrink-0 text-blue-700 transition-transform duration-300 group-hover:translate-x-0.5"
                            />
                        </Link>
                    </li>
                </ul>
                <Link
                    href="/recursos"
                    class="mt-6 inline-flex items-center gap-2 text-sm font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    Ver todos os guias
                    <ArrowRight class="size-4" aria-hidden="true" />
                </Link>
            </div>
        </section>

        <LandingFinalCta :authenticated="authenticated" />
    </MarketingShell>
</template>

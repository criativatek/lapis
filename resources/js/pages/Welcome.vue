<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ArrowRight,
    BarChart3,
    CalendarDays,
    Database,
    EyeOff,
    FileText,
    KeyRound,
    Scale,
    Users,
} from '@lucide/vue';
import LandingAi from '@/components/landing/LandingAi.vue';
import LandingFinalCta from '@/components/landing/LandingFinalCta.vue';
import LandingHowItWorks from '@/components/landing/LandingHowItWorks.vue';
import RevealOnScroll from '@/components/landing/RevealOnScroll.vue';
import ColorBand from '@/components/marketing/ColorBand.vue';
import MarketingShell from '@/components/marketing/MarketingShell.vue';
import PageHero from '@/components/marketing/PageHero.vue';
import ScreenFrame from '@/components/marketing/ScreenFrame.vue';
import TileArt from '@/components/marketing/TileArt.vue';
import { dashboard } from '@/routes';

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
 * The SEO tags are NOT here: they live in resources/views/app.blade.php, which
 * is rendered even when the SSR process (resources/js/ssr.ts) is down. This
 * <Head> only sets the tab title.
 */

defineProps<{
    contactEmail: string | null;
}>();

const areas = [
    {
        icon: Scale,
        title: 'Avaliação de alunos',
        body: 'Os seus critérios, pesos e escala. Média ponderada, proposta na escala, e o professor a decidir.',
        href: '/funcionalidades/avaliacao',
        tone: 'bg-blue-100 text-blue-700',
        art: null,
    },
    {
        icon: Users,
        title: 'Turmas e alunos',
        body: 'Importe a pauta da escola com nomes, números e fotografias. Um ano letivo de cada vez.',
        href: '/funcionalidades/turmas',
        tone: 'bg-amber-100 text-amber-700',
        art: 'roster',
    },
    {
        icon: BarChart3,
        title: 'Acompanhamento pedagógico',
        body: 'Quadro síntese, evolução por aluno, estratégias e registos — fora do cálculo.',
        href: '/funcionalidades/acompanhamento',
        tone: 'bg-emerald-100 text-emerald-700',
        art: 'trend',
    },
    {
        icon: CalendarDays,
        title: 'Aulas, sumários e horário',
        body: 'Horário, aulas com sumário, sequências reutilizáveis e a agenda do ano letivo.',
        href: '/funcionalidades/aulas-e-sumarios',
        tone: 'bg-blue-100 text-blue-700',
        art: 'timetable',
    },
    {
        icon: FileText,
        title: 'Relatórios e pautas',
        body: 'Relatórios que partem do que já registou. Pautas e quadro síntese exportáveis.',
        href: '/funcionalidades/relatorios',
        tone: 'bg-amber-100 text-amber-700',
        art: 'report',
    },
    {
        icon: Users,
        title: 'Educação Especial e Inclusão',
        body: 'Acompanhamento com ou sem turma, medidas, objetivos, apoios e trabalho em equipa.',
        href: '/funcionalidades/educacao-especial-e-inclusao',
        tone: 'bg-emerald-100 text-emerald-700',
        art: null,
    },
    {
        icon: Users,
        title: 'Colaboração',
        body: 'Pedidos entre colegas, partilha de configurações e continuidade nas substituições.',
        href: '/funcionalidades/colaboracao',
        tone: 'bg-blue-100 text-blue-700',
        art: null,
    },
    {
        icon: Database,
        title: 'Importar e exportar',
        body: 'Intuitivo, INOVAR, listas de turma e uma cópia completa dos seus dados.',
        href: '/funcionalidades/importar-e-exportar',
        tone: 'bg-amber-100 text-amber-700',
        art: null,
    },
] as const;

const facts = [
    {
        icon: Scale,
        value: '3 regras',
        label: 'de cálculo que uma folha não trata: vazio, não aplicável, entrada tardia',
        tone: 'bg-blue-100 text-blue-700',
    },
    {
        icon: EyeOff,
        value: 'Pseudónimos',
        label: 'em vez dos nomes de alunos que a aplicação conhece, em cada pedido de IA; o nome fica cifrado e separado',
        tone: 'bg-emerald-100 text-emerald-700',
    },
    {
        icon: KeyRound,
        value: '2 fatores',
        label: 'e passkeys na conta de cada professor, com códigos de recuperação',
        tone: 'bg-amber-100 text-amber-700',
    },
    {
        icon: Database,
        value: 'Plano Base',
        label: 'gratuito no ano letivo 2026/27, sem cartão',
        tone: 'bg-blue-100 text-blue-700',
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
        body: 'A classificação de um período parte de duas decisões da escola: que domínios se avaliam e quanto pesa cada um.',
        href: '/recursos/calcular-classificacao-com-ponderacoes',
    },
    {
        title: 'Avaliação em falta não é zero',
        body: 'Uma célula vazia numa grelha pode querer dizer muitas coisas: o teste ainda não foi corrigido, o aluno faltou com justificação, entrou na turma depois, ou aquele critério não se lhe aplica.',
        href: '/recursos/avaliacao-em-falta-nao-e-zero',
    },
    {
        title: 'Grelha de avaliação por domínios: como montar',
        body: 'Uma boa grelha poupa horas no fim do período e evita discussões difíceis com alunos e famílias.',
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
    <Head title="Lapispro — Plataforma de apoio ao trabalho docente" />

    <MarketingShell v-slot="{ authenticated }" :contact-email="contactEmail">
        <PageHero
            eyebrow="Avaliar. Compreender. Agir."
            title="Plataforma de apoio ao trabalho docente"
            lead="Avalie com os critérios da sua escola, organize turmas, aulas e sumários, acompanhe cada aluno — também na Educação Especial e Inclusão — e prepare relatórios e reuniões sem refazer contas. A IA ajuda a ler e a escrever; o professor decide sempre."
            :image="{
                src: '/images/landing/grid.webp',
                alt: 'Grelha de resultados de uma turma no Lapispro, com dados fictícios: média ponderada por domínio, proposta na escala e nível atribuído pelo professor.',
                width: 1600,
                height: 854,
            }"
            image-kind="screenshot"
            :authenticated="authenticated"
            cta="Criar conta gratuita"
        >
            <template #secondary>
                <Link
                    :href="authenticated ? dashboard() : '/login'"
                    class="inline-flex h-10 items-center px-2 text-sm font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    {{
                        authenticated
                            ? 'Ir para o painel'
                            : 'Já tem conta? Entrar'
                    }}
                </Link>
            </template>
        </PageHero>

        <!-- Facts, not figures. The reference mockup had «+120 escolas» and
             «99,9% disponibilidade» here; the product has no such numbers and
             the site invents none. These four are true and checkable. -->
        <section class="-mt-6 px-4 pb-14 sm:-mt-8 sm:px-6 sm:pb-20">
            <dl
                class="mx-auto grid w-full max-w-6xl gap-3 sm:grid-cols-2 lg:grid-cols-4"
            >
                <RevealOnScroll
                    v-for="(fact, index) in facts"
                    :key="fact.label"
                    :delay="index * 70"
                    class="flex items-start gap-4 rounded-2xl bg-white px-5 py-5 card-soft"
                >
                    <span
                        aria-hidden="true"
                        class="flex size-11 shrink-0 items-center justify-center rounded-xl clay-disc"
                        :class="fact.tone"
                    >
                        <component :is="fact.icon" class="size-5" />
                    </span>
                    <div class="min-w-0">
                        <dt
                            class="text-xl font-semibold tracking-tight tabular-nums"
                        >
                            {{ fact.value }}
                        </dt>
                        <dd
                            class="text-[13px] leading-snug text-muted-foreground"
                        >
                            {{ fact.label }}
                        </dd>
                    </div>
                </RevealOnScroll>
            </dl>
        </section>

        <ColorBand
            tone="blue"
            eyebrow="O produto"
            title="Uma grelha que sabe o que aconteceu — e nunca inventa um zero."
            lead="Média ponderada por domínio, proposta na escala da escola e o nível que o professor atribui. Vazio não é zero, «não aplicável» sai do denominador, quem chega tarde não é penalizado."
        >
            <ScreenFrame
                :src="'/images/landing/grid.webp'"
                alt="Grelha de resultados de uma turma no Lapispro: média ponderada por domínio, proposta na escala e nível atribuído pelo professor."
                :width="1600"
                :height="854"
                eager
            />
        </ColorBand>

        <ColorBand
            id="funcionalidades"
            eyebrow="Funcionalidades"
            title="Um ano letivo de ponta a ponta."
            lead="Avaliar, acompanhar, planear e documentar — pela ordem em que o trabalho do professor acontece. Cada área tem a sua página."
        >
            <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                <Link
                    v-for="(area, index) in areas"
                    :key="area.href"
                    :href="area.href"
                    class="group relative overflow-hidden rounded-3xl bg-white p-6 card-soft transition-[box-shadow,transform] duration-300 hover:card-soft-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none motion-safe:hover:-translate-y-1 sm:p-7"
                    :class="
                        index === 0
                            ? 'sm:col-span-2 lg:min-h-[19rem]'
                            : undefined
                    "
                >
                    <!-- The bento's big tile: the first area shows the product. -->
                    <img
                        v-if="index === 0"
                        :src="'/images/landing/grid.webp'"
                        alt=""
                        width="1600"
                        height="854"
                        loading="lazy"
                        decoding="async"
                        class="pointer-events-none absolute top-8 -right-6 hidden h-[calc(100%-2rem)] w-[52%] rounded-tl-2xl object-cover object-left-top shadow-[0_20px_50px_-20px_rgba(15,23,42,0.4)] ring-1 ring-black/10 transition-transform duration-500 group-hover:-translate-y-1 lg:block"
                    />
                    <span
                        aria-hidden="true"
                        class="flex size-12 items-center justify-center rounded-2xl clay-disc"
                        :class="area.tone"
                    >
                        <component :is="area.icon" class="size-5" />
                    </span>
                    <h3
                        class="mt-5 text-lg font-semibold tracking-tight"
                        :class="index === 0 ? 'lg:text-2xl' : undefined"
                    >
                        {{ area.title }}
                    </h3>
                    <p
                        class="mt-2 text-sm leading-relaxed text-muted-foreground"
                        :class="
                            index === 0
                                ? 'lg:max-w-[42%] lg:text-base'
                                : undefined
                        "
                    >
                        {{ area.body }}
                    </p>
                    <TileArt v-if="area.art" :kind="area.art" />
                    <span
                        class="mt-5 inline-flex items-center gap-1.5 text-sm font-medium text-blue-700"
                    >
                        Saber mais
                        <ArrowRight
                            aria-hidden="true"
                            class="size-4 transition-transform duration-300 group-hover:translate-x-0.5"
                        />
                    </span>
                </Link>
            </div>
        </ColorBand>

        <LandingHowItWorks />

        <LandingAi />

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

        <ColorBand
            eyebrow="Adapta-se à sua escola"
            title="Adapta-se à organização da sua escola"
            lead="Escalas de 1 a 5, de 0 a 20 ou as que a escola definir, menções, domínios e ponderações próprios, períodos ou semestres e o calendário do ano. O Lapispro foi pensado a partir da escola portuguesa — com ligação ao Inovar e ao Intuitivo — e configura-se para outras formas de organizar a avaliação."
        >
            <Link
                href="/funcionalidades"
                class="inline-flex items-center gap-2 text-sm font-medium text-blue-700 underline underline-offset-4"
            >
                Ver todas as funcionalidades
                <ArrowRight class="size-4" aria-hidden="true" />
            </Link>
        </ColorBand>

        <section class="px-4 py-14 sm:px-6 sm:py-20">
            <div class="mx-auto w-full max-w-6xl">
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
                <div class="mt-8 grid gap-4 md:grid-cols-3">
                    <Link
                        v-for="guide in guides"
                        :key="guide.href"
                        :href="guide.href"
                        class="group rounded-2xl border border-slate-200 bg-white p-6 card-soft transition-transform focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none motion-safe:hover:-translate-y-1"
                    >
                        <h3 class="font-semibold tracking-tight">
                            {{ guide.title }}
                        </h3>
                        <p
                            class="mt-2 text-sm leading-relaxed text-muted-foreground"
                        >
                            {{ guide.body }}
                        </p>
                    </Link>
                </div>
                <Link
                    href="/recursos"
                    class="mt-6 inline-flex items-center gap-2 text-sm font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    Ver todos os guias
                    <ArrowRight class="size-4" aria-hidden="true" />
                </Link>
            </div>
        </section>

        <section class="px-4 py-10 sm:px-6">
            <div
                class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-6"
            >
                <p class="font-medium">
                    O plano Base é gratuito no ano letivo 2026/27, sem cartão.
                </p>
                <Link
                    href="/planos"
                    class="text-sm font-medium text-blue-700 underline underline-offset-4"
                    >Comparar planos</Link
                >
            </div>
        </section>

        <LandingFinalCta :authenticated="authenticated" />
    </MarketingShell>
</template>

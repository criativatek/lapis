<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { computed } from 'vue';
import { LANDING_PRIMARY } from '@/components/landing/chrome';
import {
    SPECIAL_EDUCATION,
    specialEducationCta,
    specialEducationFeatureAccess,
} from '@/components/landing/experimentalAreas';
import type { PublicExperimentalAreas } from '@/components/landing/experimentalAreas';
import LandingFinalCta from '@/components/landing/LandingFinalCta.vue';
import type { Offer } from '@/components/landing/offer';
import BenefitCard from '@/components/marketing/BenefitCard.vue';
import ColorBand from '@/components/marketing/ColorBand.vue';
import { featureFor } from '@/components/marketing/features';
import MarketingShell from '@/components/marketing/MarketingShell.vue';
import PageHero from '@/components/marketing/PageHero.vue';
import ScreenFrame from '@/components/marketing/ScreenFrame.vue';
import { Button } from '@/components/ui/button';
import { dashboard, login } from '@/routes';

/**
 * One of the feature pages. The words come from features.ts by slug;
 * the <title> a crawler reads is rendered by the server from PublicPages, and
 * this <Head> only keeps the tab in agreement with it.
 */
const props = defineProps<{
    slug: string;
    /** Same string the server renders in <title>; with SSR on, this one wins. */
    seoTitle: string;
    contactEmail: string | null;
    offer: Offer;
    /**
     * Só na página da Educação Especial e Inclusão e só com a área aberta: a
     * nota de acesso diz a forma de acesso de hoje em vez de «fale connosco».
     */
    experimentalAreas?: PublicExperimentalAreas;
}>();

const feature = computed(() => featureFor(props.slug));

/**
 * Com a experimentação aberta, o botão da área («Pedir acesso experimental» ou,
 * em ativação pelo próprio, «Ativar o acesso experimental») é a ação principal
 * do primeiro ecrã e «Entrar na aplicação» passa a secundária (slot `actions`
 * do PageHero). Fechada, o primeiro ecrã fica o de sempre.
 */
const openAccess = computed(() =>
    props.experimentalAreas && props.slug === SPECIAL_EDUCATION.id
        ? {
              text: specialEducationFeatureAccess(
                  props.experimentalAreas.accompaniment.until,
              ),
              href: props.experimentalAreas.accompaniment.href,
              cta: specialEducationCta(
                  props.experimentalAreas.accompaniment.activation,
              ),
          }
        : null,
);

// Numa área fora dos planos, «Plano Base gratuito» sugeria que vinha incluída.
const ACCESS_CHIPS = [
    'Privacidade desde a conceção',
    'Autonomia pedagógica do professor',
];
</script>

<template>
    <Head :title="seoTitle" />

    <MarketingShell v-slot="{ authenticated }" :contact-email="contactEmail">
        <PageHero
            :eyebrow="feature.eyebrow"
            :title="feature.title"
            :title-accent="feature.titleAccent"
            :lead="feature.lead"
            :image="feature.figure"
            image-kind="screenshot"
            :authenticated="authenticated"
            :chips="feature.access ? ACCESS_CHIPS : undefined"
        >
            <template v-if="openAccess" #actions="{ spaced }">
                <div
                    class="flex flex-wrap items-center gap-3"
                    :class="spaced ? 'mt-6' : undefined"
                >
                    <Button
                        as-child
                        size="lg"
                        class="group/cta w-full sm:w-auto"
                        :class="LANDING_PRIMARY"
                    >
                        <Link
                            :href="openAccess.href"
                            data-test="feature-access-request"
                        >
                            {{ openAccess.cta }}
                            <ArrowRight
                                aria-hidden="true"
                                class="transition-transform duration-300 group-hover/cta:translate-x-0.5"
                            />
                        </Link>
                    </Button>
                    <Button
                        as-child
                        variant="outline"
                        size="lg"
                        class="w-full rounded-full border-blue-200 text-blue-700 hover:bg-blue-50 hover:text-blue-800 sm:w-auto"
                    >
                        <Link
                            :href="authenticated ? dashboard() : login()"
                            data-test="feature-access-login"
                        >
                            {{
                                authenticated
                                    ? 'Ir para o painel'
                                    : 'Entrar na aplicação'
                            }}
                        </Link>
                    </Button>
                </div>
            </template>
            <template v-if="feature.access" #note>
                <p
                    data-test="feature-access"
                    class="mt-4 max-w-xl text-sm leading-relaxed text-pretty text-slate-700"
                >
                    <template v-if="openAccess">
                        {{ openAccess.text }}
                    </template>
                    <template v-else>
                        {{ feature.access }}
                        <Link
                            href="/contacto"
                            class="font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >Falar connosco</Link
                        >
                    </template>
                </p>
            </template>
        </PageHero>

        <ColorBand tone="blue" :title="feature.claim">
            <ScreenFrame
                v-if="feature.screenshot"
                v-bind="feature.screenshot"
                eager
            />
        </ColorBand>

        <ColorBand
            eyebrow="O que muda"
            title="Feito para a forma como os professores realmente trabalham."
        >
            <div class="grid gap-5 sm:grid-cols-2">
                <BenefitCard
                    v-for="(benefit, index) in feature.benefits"
                    :key="benefit.title"
                    :icon="benefit.icon"
                    :title="benefit.title"
                    :tag="benefit.pro ? 'Pro' : undefined"
                    :body="
                        benefit.ai
                            ? `${benefit.body} ${offer.aiNotice}`
                            : benefit.body
                    "
                    :tone="
                        (['blue', 'amber', 'emerald', 'blue'] as const)[
                            index % 4
                        ]
                    "
                />
            </div>
            <aside
                v-if="feature.framework"
                class="mt-8 rounded-3xl border border-slate-200 bg-slate-50 p-6 sm:p-8"
            >
                <h3 class="text-lg font-semibold tracking-tight">
                    {{ feature.framework.title }}
                </h3>
                <p class="mt-3 max-w-4xl leading-relaxed text-slate-700">
                    {{ feature.framework.body }}
                </p>
            </aside>
        </ColorBand>

        <ColorBand
            tone="amber"
            eyebrow="Como funciona"
            title="Três passos, e fica montado."
        >
            <ol class="grid gap-6 sm:grid-cols-3">
                <li
                    v-for="(step, index) in feature.steps"
                    :key="step.title"
                    class="rounded-3xl bg-white p-6 card-soft"
                >
                    <span
                        aria-hidden="true"
                        class="flex size-10 items-center justify-center rounded-full bg-amber-500 clay-disc text-sm font-semibold text-white tabular-nums"
                    >
                        {{ index + 1 }}
                    </span>
                    <h3 class="mt-4 font-semibold tracking-tight text-balance">
                        {{ step.title }}
                    </h3>
                    <p
                        class="mt-2 text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ step.body }}
                    </p>
                </li>
            </ol>

            <nav
                aria-label="Páginas relacionadas"
                class="mt-10 flex flex-wrap gap-3"
            >
                <Link
                    v-for="link in feature.related"
                    :key="link.href"
                    :href="link.href"
                    class="group inline-flex items-center gap-2 rounded-full bg-white px-4 py-3 text-sm font-medium ring-1 ring-amber-900/10 transition-colors hover:bg-amber-100 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    {{ link.label }}
                    <ArrowRight
                        aria-hidden="true"
                        class="size-4 transition-transform duration-300 group-hover:translate-x-0.5"
                    />
                </Link>
            </nav>
        </ColorBand>

        <LandingFinalCta :authenticated="authenticated" />
    </MarketingShell>
</template>

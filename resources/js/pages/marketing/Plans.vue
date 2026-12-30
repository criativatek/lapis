<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import type {
    HigherEducationState,
    PublicExperimentalAreas,
} from '@/components/landing/experimentalAreas';
import LandingCompare from '@/components/landing/LandingCompare.vue';
import LandingFaq from '@/components/landing/LandingFaq.vue';
import LandingFinalCta from '@/components/landing/LandingFinalCta.vue';
import LandingPricing from '@/components/landing/LandingPricing.vue';
import LandingProHighlights from '@/components/landing/LandingProHighlights.vue';
import LandingVoucher from '@/components/landing/LandingVoucher.vue';
import type { Offer } from '@/components/landing/offer';
import type { LandingPlan } from '@/components/landing/types';
import MarketingShell from '@/components/marketing/MarketingShell.vue';
import PageHero from '@/components/marketing/PageHero.vue';

/**
 * /planos — the three plans, the Fundador condition, the comparison, the
 * voucher and the questions people ask before paying. The pricing section
 * is the same component the landing used, so the two never quote two prices.
 * «Pro em destaque» sits between the cards and the table: the cards say what
 * the Pro is, this says what it does with a school year, and the table
 * (closed by default) is for whoever is already choosing.
 */
const props = defineProps<{
    plans: LandingPlan[];
    offer: Offer;
    seoTitle: string;
    contactEmail: string | null;
    /** Só com a Educação Especial e Inclusão aberta: a linha na comparação. */
    experimentalAreas?: PublicExperimentalAreas;
    /** O estado real do Ensino Superior, para a pergunta frequente. */
    higherEducation?: HigherEducationState;
}>();

/**
 * THE FIRST SCREEN MAY NOT PROMISE WHAT THE REST OF THE PAGE RETRACTS. The
 * badge, the Fundador band and the FAQ answer are gated on `founder.open`
 * (offering the launch price to somebody who can no longer have it was the
 * one materially false sentence this page could say). The hero has to be gated
 * on the same flag, or the promise survives above the fold after the seats or
 * the deadline run out.
 */
const lead = computed(() => {
    const { founder, regularPrice } = props.offer;
    const base = `O plano Base é gratuito e fica ativo sem cartão. O Pro custa ${regularPrice} por 12 meses, sem renovação automática`;

    return founder.open
        ? `${base}; até ${founder.deadline}, os Membros Fundadores pagam ${founder.price} nos primeiros 12 meses. Escolas e agrupamentos falam connosco.`
        : `${base}. Escolas e agrupamentos falam connosco.`;
});

const chips = computed(() =>
    props.offer.founder.open
        ? [
              'Sem cartão',
              'Sem pagamento mensal',
              `Membro Fundador até ${props.offer.founder.seats}`,
          ]
        : ['Sem cartão', 'Sem pagamento mensal', 'Sem renovação automática'],
);
</script>

<template>
    <Head :title="seoTitle" />

    <MarketingShell v-slot="{ authenticated }" :contact-email="contactEmail">
        <PageHero
            eyebrow="Planos"
            title="Comece de graça."
            title-accent="Suba quando o ano pedir mais."
            :lead="lead"
            :image="{
                src: '/images/marketing/planning.webp',
                alt: 'Mesa vista de cima com um planificador semanal, caneta e café.',
            }"
            :authenticated="authenticated"
            primary="register"
            cta="Começar gratuitamente"
            :chips="chips"
        />

        <LandingPricing
            :plans="plans"
            :authenticated="authenticated"
            :contact-email="contactEmail"
            :offer="offer"
            headless
        />
        <LandingProHighlights />
        <LandingCompare
            :plans="plans"
            :offer="offer"
            :experimental-areas="experimentalAreas"
            :higher-education="higherEducation"
        />
        <LandingVoucher />
        <LandingFaq
            :offer="offer"
            :experimental-areas="experimentalAreas"
            :higher-education="higherEducation"
        />
        <LandingFinalCta :authenticated="authenticated" />
    </MarketingShell>
</template>

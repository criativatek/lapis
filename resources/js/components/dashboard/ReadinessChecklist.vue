<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, CheckCircle2, ChevronDown, Circle } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

export type ReadinessItem = {
    id: string;
    /** `essential`: o ano letivo · `work`: disciplinas e turma · `assess`: só para avaliar. */
    tier: 'essential' | 'work' | 'assess';
    name: string;
    description: string;
    completed: boolean;
    /** Falso quando o passo não é seu (é do responsável da organização) ou ainda não tem por onde começar. */
    can_act: boolean;
    is_next: boolean;
    cta: { label: string; href: string } | null;
};

const props = defineProps<{
    items: ReadinessItem[];
    /** Os blocos de trabalho já se mostram: a lista é guia, não porta. */
    canWork: boolean;
    showGettingStartedLink: boolean;
    gettingStartedHref: string;
    /** Só com um ano letivo no contexto: sem ele a lista é o único conteúdo do Painel e não se dispensa. */
    dismissible?: boolean;
    /**
     * Quem vive dos acompanhamentos e não leciona turmas neste ano (E13): só o
     * essencial (o ano letivo) é tarefa; turma, disciplinas e perfis ficam num
     * grupo secundário recolhido, «Só se for lecionar turmas» — nunca como passos
     * necessários.
     */
    accompanimentOnly?: boolean;
    /**
     * Quem tem o Ensino Superior e ainda não tem turmas da escola (o cartão do topo leva lá): a lista
     * da escola fica TODA num grupo recolhido, «Só se também lecionar no básico ou secundário», sem
     * «Próximo passo» e com os botões discretos — o mesmo padrão de `accompanimentOnly`.
     */
    alsoSchool?: boolean;
    /**
     * Ainda sem turma: os passos «Para avaliar» (perfis) ficam recolhidos, com o
     * mesmo padrão do acompanhamento — só interessam a quem já tem turma para avaliar.
     */
    collapseAssess?: boolean;
    /** Um ano letivo posterior a outro e ainda por preparar: leva à página «Preparar este ano letivo». */
    prepareYear?: { label: string; href: string } | null;
    /** O «A seguir» já mostra o próximo passo como ação principal: aqui o botão fica secundário. */
    quietNext?: boolean;
    /** O cartão «Como quer começar?» já leva ao próximo passo: a lista mostra os passos, sem um segundo botão. */
    hideNextAction?: boolean;
}>();

const mainItems = computed(() => {
    // No modo da escola recolhida, a lista toda vai dentro do grupo (o próprio invólucro é o <details>).
    if (props.alsoSchool) {
        return props.items;
    }

    if (props.accompanimentOnly) {
        return props.items.filter((item) => item.tier === 'essential');
    }

    return props.collapseAssess ? props.items.filter((item) => item.tier !== 'assess') : props.items;
});
const optionalItems = computed(() => {
    if (props.alsoSchool) {
        return [];
    }

    if (props.accompanimentOnly) {
        return props.items.filter((item) => item.tier !== 'essential');
    }

    return props.collapseAssess ? props.items.filter((item) => item.tier === 'assess') : [];
});
const optionalLabel = computed(() =>
    props.alsoSchool ? 'Só se também lecionar no básico ou secundário' : props.accompanimentOnly ? 'Só se for lecionar turmas' : 'Para avaliar, mais tarde',
);
// No grupo da escola recolhido, nada compete com o cartão do Ensino Superior: sem selo «Próximo passo» e botões discretos.
const showNextBadge = computed(() => !props.hideNextAction && !props.alsoSchool);
const quietLinks = computed(() => props.quietNext || props.alsoSchool);

const emit = defineEmits<{ dismiss: [] }>();

const TIER_LABEL: Record<ReadinessItem['tier'], string> = {
    essential: 'Essencial',
    work: 'Para trabalhar com turmas',
    assess: 'Para avaliar',
};
</script>

<template>
    <section class="mx-auto w-full max-w-3xl" :aria-labelledby="alsoSchool ? 'readiness-also-school-summary' : 'readiness-heading'" data-testid="readiness-checklist">
        <!-- Com o Ensino Superior à vista, tudo o que é da escola (título, texto, «Como começar» e passos) fica dentro de um só grupo recolhido. -->
        <component
            :is="alsoSchool ? 'details' : 'div'"
            :class="alsoSchool ? 'group rounded-xl border border-dashed border-border p-4' : undefined"
            :data-testid="alsoSchool ? 'readiness-optional' : undefined"
        >
        <summary v-if="alsoSchool" id="readiness-also-school-summary" class="flex min-h-11 cursor-pointer items-center justify-between gap-2 text-sm font-medium">
            {{ optionalLabel }}
            <ChevronDown class="size-4 transition-transform group-open:rotate-180" aria-hidden="true" />
        </summary>
        <div :class="alsoSchool ? 'mt-3 mb-4' : 'mb-5'">
            <div class="flex items-start justify-between gap-3">
                <h2 id="readiness-heading" class="text-lg font-semibold">{{ alsoSchool ? 'Ano letivo da escola' : canWork ? 'Continue a preparar o ano letivo' : 'Prepare o ano letivo' }}</h2>
                <Button
                    v-if="dismissible"
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="min-h-11 shrink-0 sm:min-h-9"
                    data-test="dismiss-readiness"
                    @click="emit('dismiss')"
                >
                    Dispensar a lista
                </Button>
            </div>
            <p class="mt-1 text-sm text-muted-foreground">
                <template v-if="alsoSchool">Para o ensino superior não precisa de nada disto. Se também lecionar no básico ou secundário, prepare aqui o ano da escola.</template>
                <template v-else-if="accompanimentOnly">Para acompanhar alunos basta o ano letivo. Disciplinas, turmas e perfis de avaliação só são precisos se for lecionar turmas.</template>
                <template v-else-if="canWork">O painel já trabalha com o que existe. Só os passos «Para avaliar» são necessários para avaliar — horário, aulas, calendário e registos não dependem deles.</template>
                <template v-else>O ano letivo é o único passo indispensável para começar; os restantes ajudam a ir mais longe e podem esperar.</template>
            </p>
            <Link v-if="prepareYear" :href="prepareYear.href" class="mt-1 mr-4 inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline sm:min-h-9" data-test="prepare-year-link">
                {{ prepareYear.label }}
            </Link>
            <Link v-if="showGettingStartedLink" :href="gettingStartedHref" class="mt-1 inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline sm:min-h-9" data-test="getting-started-link">
                Como começar
            </Link>
        </div>

        <ol v-if="mainItems.length > 0" class="space-y-3" :aria-label="alsoSchool ? optionalLabel : 'Preparação do ano letivo'">
            <li v-for="item in mainItems" :key="item.id" class="rounded-xl border p-4 sm:p-5" :class="item.is_next && showNextBadge ? 'border-primary bg-primary/5 shadow-sm' : 'border-border'" :data-tier="item.tier">
                <div class="flex min-w-0 items-start gap-3 sm:gap-4">
                    <CheckCircle2 v-if="item.completed" class="mt-0.5 size-6 shrink-0 text-emerald-600 dark:text-emerald-400" aria-hidden="true" />
                    <Circle v-else class="mt-0.5 size-6 shrink-0 text-muted-foreground" aria-hidden="true" />

                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="font-medium">{{ item.name }}</h3>
                            <span v-if="item.is_next && showNextBadge" class="rounded-full bg-primary px-2 py-0.5 text-xs font-medium text-primary-foreground">Próximo passo</span>
                            <span class="rounded-full border border-border px-2 py-0.5 text-xs text-muted-foreground" data-testid="readiness-tier">{{ TIER_LABEL[item.tier] }}</span>
                            <span class="sr-only">{{ item.completed ? 'Concluído' : 'Por fazer' }}</span>
                        </div>
                        <p class="mt-1 text-sm text-muted-foreground">{{ item.description }}</p>

                        <Link
                            v-if="item.cta && !hideNextAction"
                            :href="item.cta.href"
                            class="mt-3 inline-flex min-h-11 items-center gap-1.5 rounded-md px-3 py-2 text-sm font-medium sm:min-h-0"
                            :class="quietLinks ? 'border border-border text-primary hover:bg-muted/60' : 'bg-primary text-primary-foreground hover:opacity-90'"
                        >
                            {{ item.cta.label }}
                            <ArrowRight class="size-4" aria-hidden="true" />
                        </Link>
                    </div>
                </div>
            </li>
        </ol>
        </component>

        <!-- O que ainda não é preciso fica recolhido: para quem vive dos acompanhamentos, o que é de turmas; para quem ainda não tem turma, os perfis. -->
        <details v-if="optionalItems.length > 0" class="group mt-4 rounded-xl border border-dashed border-border p-4" data-testid="readiness-optional">
            <summary class="flex min-h-11 cursor-pointer items-center justify-between gap-2 text-sm font-medium">
                {{ optionalLabel }}
                <ChevronDown class="size-4 transition-transform group-open:rotate-180" aria-hidden="true" />
            </summary>
            <ol class="mt-3 space-y-3" :aria-label="optionalLabel">
                <li v-for="item in optionalItems" :key="item.id" class="rounded-xl border p-4 sm:p-5" :class="item.is_next && showNextBadge ? 'border-primary bg-primary/5 shadow-sm' : 'border-border'" :data-tier="item.tier">
                    <div class="flex min-w-0 items-start gap-3 sm:gap-4">
                        <CheckCircle2 v-if="item.completed" class="mt-0.5 size-6 shrink-0 text-emerald-600 dark:text-emerald-400" aria-hidden="true" />
                        <Circle v-else class="mt-0.5 size-6 shrink-0 text-muted-foreground" aria-hidden="true" />

                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-medium">{{ item.name }}</h3>
                                <span v-if="item.is_next && showNextBadge" class="rounded-full bg-primary px-2 py-0.5 text-xs font-medium text-primary-foreground">Próximo passo</span>
                                <span class="rounded-full border border-border px-2 py-0.5 text-xs text-muted-foreground" data-testid="readiness-tier">{{ TIER_LABEL[item.tier] }}</span>
                                <span class="sr-only">{{ item.completed ? 'Concluído' : 'Por fazer' }}</span>
                            </div>
                            <p class="mt-1 text-sm text-muted-foreground">{{ item.description }}</p>

                            <Link
                                v-if="item.cta && !hideNextAction"
                                :href="item.cta.href"
                                class="mt-3 inline-flex min-h-11 items-center gap-1.5 rounded-md px-3 py-2 text-sm font-medium sm:min-h-0"
                            :class="quietLinks ? 'border border-border text-primary hover:bg-muted/60' : 'bg-primary text-primary-foreground hover:opacity-90'"
                            >
                                {{ item.cta.label }}
                                <ArrowRight class="size-4" aria-hidden="true" />
                            </Link>
                        </div>
                    </div>
                </li>
            </ol>
        </details>
    </section>
</template>

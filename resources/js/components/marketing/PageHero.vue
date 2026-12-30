<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, Check } from '@lucide/vue';
import { computed } from 'vue';
import { LANDING_PRIMARY } from '@/components/landing/chrome';
import { Button } from '@/components/ui/button';
import { dashboard, login, register } from '@/routes';

/**
 * The first screen of a public page: a big claim, a picture, one action —
 * inside one rounded card.
 *
 * THE PRODUCT IS THE PICTURE. Pages about what the application does show the
 * application (`imageKind="screenshot"`: a real capture with fictional data,
 * see captures.ts). The photographs that remain, on the institutional pages,
 * are generated and never show a recognisable face — the audience teaches
 * minors, and a stock face on a page about student data reads as exactly the
 * wrong thing.
 *
 * `titleAccent` is the second sentence of the headline, set in blue: the
 * position («menos peso administrativo») in ink, the promise («mais espaço
 * para ser professor») in the action colour. *
 * The `actions` slot replaces the buttons and the «Ainda não tem conta?» line
 * (the Educação Especial e Inclusão page, while its experimentation is open).
 * Without it, the hero renders exactly the actions it always had.
 */

const props = withDefaults(
    defineProps<{
        eyebrow?: string;
        title: string;
        titleAccent?: string;
        /**
         * The rest of the H1, in a smaller size on a line of its own. Still
         * part of the one heading, so a reader and a robot get the whole
         * sentence («Plataforma de apoio aos professores na organização e
         * gestão do trabalho letivo», 0.302.0).
         */
        titleSecondary?: string;
        /** Absent on the home page since 0.302.0: the H1 says it all. */
        lead?: string;
        /** Absent on a page that has no real picture of what it describes: the text takes the full width. */
        image?: { src: string; alt: string; width?: number; height?: number };
        imageKind?: 'photo' | 'screenshot';
        authenticated: boolean;
        cta?: string;
        /** One word of the title to underline in the logo's yellow. */
        titleHighlight?: string;
        primary?: 'login' | 'register';
        /** Short, true facts under the buttons. Three at most. */
        chips?: readonly string[];
    }>(),
    {
        eyebrow: undefined,
        titleAccent: undefined,
        titleSecondary: undefined,
        lead: undefined,
        imageKind: 'photo',
        cta: 'Criar conta gratuita',
        titleHighlight: undefined,
        primary: 'login',
        chips: () => [
            'Plano Base gratuito',
            'Privacidade desde a conceção',
            'Autonomia pedagógica do professor',
        ],
    },
);

const screenshot = computed(
    () => props.image !== undefined && props.imageKind === 'screenshot',
);

/**
 * A capture with no lead: text on the left, the capture on the right and
 * centred on it (the home page, 0.302.0). With a lead the title needs the
 * whole width to stay on two lines, so the capture goes under it.
 */
const split = computed(() => screenshot.value && !props.lead);

const highlighted = computed(() => {
    const word = props.titleHighlight;
    const at = word ? props.title.lastIndexOf(word) : -1;

    if (!word || at < 0) {
        return null;
    }

    return {
        before: props.title.slice(0, at),
        word,
        after: props.title.slice(at + word.length),
    };
});
</script>

<template>
    <!--
        Two arrangements, one DOM order (head, body, picture), so a phone reads
        them top to bottom either way.
        - screenshot: the head (eyebrow + H1) spans the whole card, so the
          title fits two lines and the capture gets the wider column under it
          (0.296.0: in a narrow column the H1 took three to seven lines and the
          capture stayed small);
        - photo: the classic split, the photo filling the right column.
    -->
    <section class="px-4 pt-3 pb-10 sm:px-6 sm:pt-4 sm:pb-12">
        <div
            class="relative mx-auto grid w-full max-w-6xl overflow-hidden rounded-2xl bg-slate-50 shadow-[0_1px_2px_rgba(15,23,42,0.04),0_8px_24px_-12px_rgba(15,23,42,0.12)] ring-1 ring-slate-200/80 sm:rounded-3xl"
            :class="
                image
                    ? split
                        ? 'lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)] lg:grid-rows-[1fr_auto_auto_1fr]'
                        : screenshot
                          ? 'lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] lg:items-start'
                          : 'lg:grid-cols-[minmax(0,0.95fr)_minmax(0,1.05fr)] lg:grid-rows-[auto_1fr]'
                    : ''
            "
        >
            <div
                class="min-w-0 px-6 pt-8 sm:px-10 sm:pt-10"
                :class="
                    split
                        ? 'lg:col-start-1 lg:row-start-2 lg:pt-12 lg:pl-12'
                        : screenshot
                          ? 'lg:col-span-2 lg:pt-10'
                          : 'lg:pt-14'
                "
            >
                <p
                    v-if="eyebrow"
                    class="inline-flex items-center gap-2.5 text-xs font-semibold tracking-[0.14em] text-slate-700 uppercase"
                >
                    <span
                        aria-hidden="true"
                        class="h-[3px] w-7 rounded-full bg-brand-yellow"
                    />
                    {{ eyebrow }}
                </p>
                <h1
                    class="mt-4 text-[2.1rem] font-semibold tracking-tight text-balance text-slate-900 sm:text-[2.6rem] lg:text-[2.9rem] lg:leading-[1.08]"
                    :class="screenshot ? 'max-w-4xl' : undefined"
                >
                    <template v-if="highlighted">
                        {{ highlighted.before
                        }}<span
                            class="underline decoration-brand-yellow decoration-[0.09em] underline-offset-[0.16em]"
                            >{{ highlighted.word }}</span
                        >{{ highlighted.after }}
                    </template>
                    <template v-else>{{ title }}</template>
                    <template v-if="titleSecondary">
                        {{ ' '
                        }}<span
                            class="mt-3 block text-xl leading-snug font-medium tracking-tight text-slate-600 sm:text-2xl lg:text-[1.7rem]"
                            >{{ titleSecondary }}</span
                        >
                    </template>
                    <template v-if="titleAccent">
                        <span class="block text-blue-600">{{
                            titleAccent
                        }}</span>
                    </template>
                </h1>
            </div>

            <div
                class="min-w-0 px-6 pb-8 sm:px-10 sm:pb-10"
                :class="
                    split
                        ? 'pt-7 lg:col-start-1 lg:row-start-3 lg:pt-8 lg:pb-12 lg:pl-12'
                        : screenshot
                          ? 'pt-4 lg:pt-5 lg:pb-10'
                          : 'pt-5 lg:pb-14'
                "
            >
                <p
                    v-if="lead"
                    class="max-w-xl text-base leading-relaxed text-pretty text-slate-600 sm:text-[1.0625rem]"
                >
                    {{ lead }}
                </p>
                <slot name="actions" :spaced="lead !== undefined">
                    <div
                        class="flex flex-wrap items-center gap-3"
                        :class="lead ? 'mt-6' : undefined"
                    >
                        <Button
                            as-child
                            size="lg"
                            class="group/cta w-full sm:w-auto"
                            :class="[
                                LANDING_PRIMARY,
                                split ? 'h-12 px-7 text-base' : undefined,
                            ]"
                        >
                            <Link
                                :href="
                                    authenticated
                                        ? dashboard()
                                        : primary === 'login'
                                          ? login()
                                          : register()
                                "
                            >
                                {{
                                    authenticated
                                        ? 'Ir para o painel'
                                        : primary === 'login'
                                          ? 'Entrar na aplicação'
                                          : cta
                                }}
                                <ArrowRight
                                    aria-hidden="true"
                                    class="transition-transform duration-300 group-hover/cta:translate-x-0.5"
                                />
                            </Link>
                        </Button>
                        <slot name="secondary" />
                    </div>
                    <p
                        v-if="!authenticated && primary === 'login'"
                        class="mt-3 text-sm text-slate-600"
                    >
                        Ainda não tem conta?
                        <Link
                            :href="register()"
                            class="font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >Criar conta</Link
                        >
                    </p>
                </slot>
                <slot name="note" />
                <ul
                    v-if="chips.length"
                    class="mt-5 flex flex-wrap gap-x-5 gap-y-1.5 text-[13px] text-slate-600"
                >
                    <li
                        v-for="chip in chips"
                        :key="chip"
                        class="inline-flex items-center gap-1.5"
                    >
                        <Check
                            aria-hidden="true"
                            class="size-3.5 text-brand-yellow"
                        />
                        {{ chip }}
                    </li>
                </ul>
            </div>

            <div
                v-if="image"
                class="relative min-w-0 lg:min-h-0"
                :class="
                    split
                        ? 'px-6 pb-8 sm:px-10 sm:pb-10 lg:col-start-2 lg:row-span-4 lg:row-start-1 lg:self-center lg:py-12 lg:pr-12 lg:pl-0'
                        : screenshot
                          ? 'px-6 pb-8 sm:px-10 sm:pb-10 lg:py-8 lg:pr-0 lg:pl-0'
                          : 'lg:col-start-2 lg:row-span-2 lg:row-start-1'
                "
            >
                <img
                    :src="image.src"
                    :alt="image.alt"
                    :width="image.width ?? 1600"
                    :height="image.height ?? 1067"
                    fetchpriority="high"
                    decoding="async"
                    class="w-full"
                    :class="
                        split
                            ? 'h-auto rounded-lg shadow-xl ring-1 ring-black/10'
                            : screenshot
                              ? 'h-auto rounded-lg shadow-xl ring-1 ring-black/10 lg:max-h-[24rem] lg:rounded-r-none lg:object-cover lg:object-left-top'
                              : 'h-64 object-cover sm:h-80 lg:absolute lg:inset-0 lg:h-full'
                    "
                />
                <!-- Whatever floats over the photo: a card with the product,
                     or nothing. Kept out of this component so each page can
                     say something different, or say nothing. -->
                <slot name="figure" />
            </div>
        </div>
    </section>
</template>

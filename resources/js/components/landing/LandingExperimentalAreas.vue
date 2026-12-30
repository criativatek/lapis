<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, Check } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { LANDING_PRIMARY } from './chrome';
import {
    JOINT_AREAS,
    jointAreasLead,
    SPECIAL_EDUCATION,
    specialEducationCta,
    specialEducationFreeUntil,
} from './experimentalAreas';
import type { PublicExperimentalAreas } from './experimentalAreas';

/**
 * A Educação Especial e Inclusão no site público (página inicial e
 * /funcionalidades), com o texto aprovado.
 *
 * SÓ EXISTE COM A ÁREA ABERTA. Quem a põe na página só a monta quando o
 * servidor mandou `experimentalAreas` — desligada, a prop nem existe.
 *
 * DUAS FORMAS, UM SÓ BLOCO. Sozinha, a área diz as condições por baixo da
 * lista. Com o Ensino Superior também aberto (e a mesma data), o bloco passa a
 * ser o conjunto «Duas áreas especializadas…»: as condições são ditas uma vez,
 * para as duas, e cada área tem o seu botão — o do Superior é o que a
 * aplicação já usa. Assim o visitante nunca lê duas vezes as mesmas condições.
 *
 * Faixa âmbar pálida, não navy: a cor forte da página continua a ser só uma.
 */
const props = defineProps<{ areas: PublicExperimentalAreas }>();

const accompaniment = computed(() => props.areas.accompaniment);
const joint = computed(() =>
    props.areas.jointUntil !== null && props.areas.higherEducation !== null
        ? {
              until: props.areas.jointUntil,
              higherEducation: props.areas.higherEducation,
          }
        : null,
);
const titleId = computed(() =>
    joint.value ? `${JOINT_AREAS.id}-title` : `${SPECIAL_EDUCATION.id}-title`,
);
</script>

<template>
    <section
        :id="joint ? JOINT_AREAS.id : SPECIAL_EDUCATION.id"
        class="scroll-mt-[4.5rem] bg-amber-50 dots-pattern py-14 sm:py-20"
        :aria-labelledby="titleId"
        :data-test="
            joint ? 'experimental-areas-joint' : 'special-education-block'
        "
    >
        <div class="mx-auto w-full max-w-6xl px-6 sm:px-8">
            <!-- AS DUAS ÁREAS: cabeçalho comum, condições ditas uma vez. -->
            <div v-if="joint" class="max-w-3xl">
                <h2
                    :id="titleId"
                    class="text-2xl leading-tight font-semibold tracking-[-0.02em] text-balance sm:text-4xl"
                    data-test="experimental-areas-joint-title"
                >
                    {{ JOINT_AREAS.title }}
                    <!-- A 390 px o segundo verso é mais pequeno: quatro linhas
                         de título empurravam os cartões para fora do ecrã. -->
                    <span
                        class="mt-1.5 block text-lg text-blue-700 sm:mt-2 sm:text-4xl"
                        >{{ JOINT_AREAS.subtitle }}</span
                    >
                </h2>
                <p
                    class="mt-4 text-lg leading-relaxed text-pretty text-slate-700"
                    data-test="experimental-areas-joint-lead"
                >
                    {{ jointAreasLead(joint.until) }}
                </p>
            </div>

            <div
                class="grid gap-5"
                :class="
                    joint
                        ? 'mt-10 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]'
                        : undefined
                "
            >
                <article
                    class="rounded-3xl bg-white p-6 card-soft sm:p-8"
                    :aria-labelledby="
                        joint ? `${SPECIAL_EDUCATION.id}-card-title` : undefined
                    "
                >
                    <component
                        :is="joint ? 'h3' : 'h2'"
                        :id="
                            joint
                                ? `${SPECIAL_EDUCATION.id}-card-title`
                                : titleId
                        "
                        class="font-semibold tracking-[-0.02em] text-balance"
                        :class="joint ? 'text-2xl' : 'text-3xl sm:text-4xl'"
                    >
                        {{ SPECIAL_EDUCATION.title }}
                    </component>
                    <p
                        class="mt-2 font-medium text-blue-700"
                        :class="joint ? 'text-base' : 'text-lg sm:text-xl'"
                    >
                        {{ SPECIAL_EDUCATION.subtitle }}
                    </p>
                    <p
                        class="mt-4 max-w-3xl leading-relaxed text-pretty text-slate-700"
                    >
                        {{ SPECIAL_EDUCATION.body }}
                    </p>

                    <ul
                        class="mt-6 grid gap-x-6 gap-y-3"
                        :class="joint ? undefined : 'sm:grid-cols-2'"
                        data-test="special-education-items"
                    >
                        <li
                            v-for="item in SPECIAL_EDUCATION.items"
                            :key="item"
                            class="flex items-start gap-2.5 text-[15px] leading-snug text-slate-800"
                        >
                            <Check
                                aria-hidden="true"
                                class="mt-0.5 size-4 shrink-0 text-blue-700"
                            />
                            {{ item }}
                        </li>
                    </ul>

                    <!-- SOZINHA: as condições são desta área. -->
                    <div
                        v-if="!joint"
                        class="mt-8 space-y-1.5 border-t border-slate-100 pt-6 text-[15px] leading-relaxed"
                        data-test="special-education-conditions"
                    >
                        <p class="font-semibold text-slate-900">
                            {{ specialEducationFreeUntil(accompaniment.until) }}
                        </p>
                        <p class="text-slate-700">
                            {{ SPECIAL_EDUCATION.conditions }}
                        </p>
                        <p class="text-slate-700">
                            {{ SPECIAL_EDUCATION.afterwards }}
                        </p>
                    </div>

                    <Button
                        as-child
                        size="lg"
                        class="mt-6 min-h-11 w-full sm:w-auto"
                        :class="LANDING_PRIMARY"
                    >
                        <Link
                            :href="accompaniment.href"
                            data-test="special-education-cta"
                        >
                            {{ specialEducationCta(accompaniment.activation) }}
                            <ArrowRight aria-hidden="true" class="size-4" />
                        </Link>
                    </Button>
                </article>

                <article
                    v-if="joint"
                    class="flex flex-col rounded-3xl bg-white p-6 card-soft sm:p-8"
                    aria-labelledby="ensino-superior-card-title"
                >
                    <h3
                        id="ensino-superior-card-title"
                        class="text-2xl font-semibold tracking-[-0.02em]"
                    >
                        {{ JOINT_AREAS.higherEducation.title }}
                    </h3>
                    <p
                        class="mt-4 flex-1 leading-relaxed text-pretty text-slate-700"
                    >
                        {{ JOINT_AREAS.higherEducation.body }}
                    </p>
                    <Button
                        as-child
                        size="lg"
                        variant="outline"
                        class="mt-6 min-h-11 w-full rounded-full border-blue-200 text-blue-700 hover:bg-blue-50 hover:text-blue-800 sm:w-auto sm:self-start"
                    >
                        <Link
                            :href="joint.higherEducation.href"
                            data-test="higher-education-cta"
                        >
                            {{ JOINT_AREAS.higherEducation.cta }}
                            <ArrowRight aria-hidden="true" class="size-4" />
                        </Link>
                    </Button>
                </article>
            </div>

            <p
                v-if="joint"
                class="mt-6 max-w-3xl text-[15px] leading-relaxed text-pretty text-slate-700"
                data-test="experimental-areas-joint-afterwards"
            >
                {{ JOINT_AREAS.afterwards }}
            </p>
        </div>
    </section>
</template>

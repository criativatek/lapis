<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DemoBanner from '@/components/demo/DemoBanner.vue';
import DemoExperience from '@/components/demo/DemoExperience.vue';
import DemoInstruments from '@/components/demo/DemoInstruments.vue';
import DemoProfileStarter from '@/components/demo/DemoProfileStarter.vue';
import DemoScaleLegend from '@/components/demo/DemoScaleLegend.vue';
import DemoTeacherDecision from '@/components/demo/DemoTeacherDecision.vue';
import DemoTryChanges from '@/components/demo/DemoTryChanges.vue';
import DemoVariationLeft from '@/components/demo/DemoVariationLeft.vue';
import EvaluationSheetTable from '@/components/evaluation-sheets/EvaluationSheetTable.vue';
import EvaluationSheetViewControls from '@/components/evaluation-sheets/EvaluationSheetViewControls.vue';
import { Button } from '@/components/ui/button';
import type { DemoPageProps } from '@/lib/demo';
import type { DemoRecalculationResult } from '@/lib/demoRecalculation';

/**
 * A pauta da turma de demonstração — SÓ LEITURA.
 *
 * Tudo vem do snapshot gerado pelo motor real. A grelha é a MESMA
 * `EvaluationSheetTable` da pauta viva e da pauta guardada, sem ações
 * (`decidable` desligado): os interruptores só escondem colunas. Sem
 * `scaleBands`, como a pauta guardada: os níveis não ganham cor (nenhum aluno
 * fictício aparece marcado a vermelho).
 *
 * «Experimente alterar» (DemoTryChanges) recalcula a pauta no servidor, em
 * memória, com o motor real; a grelha, a legenda e a lista de elementos passam
 * a mostrar esse resultado até «Repor o exemplo». Nada é guardado. O recálculo
 * parte SEMPRE do exemplo original: com um exemplo predefinido escolhido, a
 * página diz que esse exemplo deixou de estar aplicado.
 */
const props = defineProps<DemoPageProps>();

// O recálculo livre, quando existe, vem à frente: é o que o professor acabou de pedir.
const recalculated = ref<DemoRecalculationResult | null>(null);
const shown = computed(() => recalculated.value?.sheet ?? props.variation?.sheet ?? props.sheet);
const shownDomains = computed(() => recalculated.value?.domains ?? props.variation?.domains ?? props.domains);
const shownInstruments = computed(() => recalculated.value?.instruments ?? props.variation?.instruments ?? props.instruments);

const showQuantitative = ref(true);
const showDomainDetail = ref(true);
const showWarnings = ref(true);
const showElements = ref(false);
// O cenário não tem autoavaliação: sem ela, o interruptor nem aparece.
const showSelfAssessment = ref(false);
</script>

<template>
    <Head title="Turma de demonstração — Pauta" />

    <div class="space-y-6 p-4">
        <DemoBanner :notice="notice" current="pauta" :variation-key="variation?.key ?? null" />

        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <h1 class="text-[22px] leading-7 font-semibold">Pauta · {{ demoClass.label }}</h1>
                <p class="text-sm text-muted-foreground">
                    {{ demoClass.subject }} · {{ demoClass.grade_level }} ano · {{ demoClass.period }} · {{ demoClass.academic_year }}
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <!-- A pauta vem primeiro; a experiência de alterar fica logo abaixo, a um clique. -->
                <Button as-child class="min-h-11">
                    <a href="#demo-experience-title" data-testid="demo-jump-try">Experimentar alterações</a>
                </Button>
                <!-- D13: a única ponte para os dados reais; só a estrutura do perfil, com confirmação. -->
                <DemoProfileStarter :starter="profileStarter" />
            </div>
        </header>

        <section aria-labelledby="demo-sheet-title" class="space-y-3">
            <h2 id="demo-sheet-title" class="text-[17px] leading-6 font-semibold">
                {{
                    recalculated
                        ? 'Pauta com as alterações experimentadas (recálculo sobre dados fictícios, não guardado)'
                        : variation
                          ? `Pauta com o exemplo «${variation.title}»`
                          : 'Pauta do exemplo original'
                }}
            </h2>

            <EvaluationSheetViewControls
                v-model:show-quantitative="showQuantitative"
                v-model:show-domain-detail="showDomainDetail"
                v-model:show-warnings="showWarnings"
                v-model:show-self-assessment="showSelfAssessment"
                v-model:show-elements="showElements"
                :elements-available="true"
            />

            <EvaluationSheetTable
                :domains="shown.domains"
                :students="shown.students"
                :show-quantitative="showQuantitative"
                :show-domain-detail="showDomainDetail"
                :show-warnings="showWarnings"
                :show-elements="showElements"
            />

            <p class="text-xs text-muted-foreground">
                «—» significa sem elementos ou por registar, nunca zero. A coluna da classificação fica vazia: na
                demonstração nenhuma decisão é gravada.
            </p>
        </section>

        <DemoExperience page="pauta" :variations="variations" :variation="variation" :canonical="sheet" />

        <DemoTryChanges :editor="editor" :students="students" :domains="domains" :canonical="sheet" @result="recalculated = $event" />

        <DemoVariationLeft v-if="recalculated && variation" :title="variation.title" />

        <!-- A pauta está acima: quem experimenta volta a ela com um gesto. -->
        <Button v-if="recalculated || variation" as-child variant="outline" class="min-h-11">
            <a href="#demo-sheet-title" data-testid="demo-jump-sheet">Ver o resultado na pauta</a>
        </Button>

        <div class="grid gap-4 lg:grid-cols-2">
            <DemoScaleLegend :scale="scale" :domains="shownDomains" :sheet="shown" />
            <DemoTeacherDecision :example="teacherDecisionExample" :sheet="sheet" :student-keys="studentKeys" :scale="scale" />
        </div>

        <DemoInstruments :instruments="shownInstruments" />

    </div>
</template>

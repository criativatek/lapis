<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Printer } from '@lucide/vue';
import { computed, ref } from 'vue';
import AssessmentMomentBanner from '@/components/evaluation-sheets/AssessmentMomentBanner.vue';
import EvaluationSheetTable from '@/components/evaluation-sheets/EvaluationSheetTable.vue';
import EvaluationSheetViewControls from '@/components/evaluation-sheets/EvaluationSheetViewControls.vue';
import InovarFileUnavailableNote from '@/components/evaluation-sheets/InovarFileUnavailableNote.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import type { AssessmentMomentBanner as AssessmentMomentBannerData, EvaluationSheetHistoryEntry, EvaluationSheetSnapshot } from '@/types';

/**
 * Uma pauta guardada, tal como estava.
 *
 * TUDO O QUE SE VÊ AQUI VEM DO SNAPSHOT. Os nomes dos alunos, os domínios, as
 * cores, os níveis, a unidade temporal — nada é lido da configuração atual nem
 * recalculado. Reconstruir a pauta a partir dos dados de hoje seria perguntar
 * ao presente o que o passado dizia, que é exatamente o que esta funcionalidade
 * existe para evitar.
 *
 * SÓ LEITURA. Não há aqui um único controlo que escreva: os toggles escondem
 * colunas e mais nada.
 */

const props = defineProps<{
    schoolClass: { ulid: string; label: string; subject: string };
    entry: EvaluationSheetHistoryEntry;
    /** O momento a que esta pauta pertence. Null nas guardadas antes da consolidação. */
    moment?: AssessmentMomentBannerData | null;
    snapshot: EvaluationSheetSnapshot | null;
    integrityFailure: string | null;
}>();

const showQuantitative = ref(true);
const showDomainDetail = ref(true);
const showWarnings = ref(true);

/**
 * A autoavaliação, se ESTA fotografia a trouxe.
 *
 * Uma pauta guardada antes de a autoavaliação passar a viajar no payload não a
 * tem — e não a inventa: a coluna simplesmente não existe nessa página, como
 * não existia no ecrã de onde a fotografia foi tirada.
 */
const selfAssessmentAvailable = computed(
    () =>
        props.snapshot?.students.some(
            (student) =>
                (student.self_assessment ?? null) !== null ||
                student.domains.some((domain) => (domain.self_assessment ?? null) !== null),
        ) ?? false,
);

const showSelfAssessment = ref(true);

const dateFormatter = new Intl.DateTimeFormat('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric' });
const dateTimeFormatter = new Intl.DateTimeFormat('pt-PT', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
});

function formatDate(value: string | null): string {
    return value === null ? '—' : dateFormatter.format(new Date(value));
}

function formatDateTime(value: string): string {
    return dateTimeFormatter.format(new Date(value));
}
</script>

<template>
    <Head :title="`${entry.moment_label} — ${schoolClass.label}`" />

    <div class="space-y-4 p-4">
        <div>
            <Heading
                :title="entry.moment_label"
                :description="
                    snapshot
                        ? `${snapshot.class.label} · ${snapshot.class.subject} · ${snapshot.period.kind_label} — ${snapshot.period.label}`
                        : schoolClass.subject
                "
            />
            <Link
                :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico`"
                class="text-sm text-muted-foreground hover:underline"
            >
                ← Voltar ao histórico
            </Link>
            <!-- A GRELHA PARA IMPRIMIR DESTE MOMENTO, lida só do que ficou guardado. -->
            <Button as-child v-if="snapshot" variant="outline" size="sm" class="ml-4 text-xs">
                <Link
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico/${entry.ulid}/impressao`"
                >
                    <Printer class="size-3.5" />
                    Grelha para imprimir
                </Link>
            </Button>
        </div>

        <!-- Identificado como histórico, sem ambiguidade possível: quem abre
             esta página tem de perceber ao primeiro olhar que não está a ver a
             pauta atual. -->
        <div class="rounded-lg border border-sky-300 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200">
            <p class="font-medium">Pauta guardada — vista histórica, só de leitura.</p>
            <p class="mt-1">
                Mostra a pauta tal como estava a <strong>{{ formatDate(entry.effective_at) }}</strong
                >. Guardada em {{ formatDateTime(entry.exported_at) }} por {{ entry.author ?? '—' }}.
                Alterações posteriores às notas ou às classificações não mudam nada nesta página.
            </p>
            <p v-if="snapshot" class="mt-1">
                Unidade temporal registada: <strong>{{ snapshot.period.kind_label }} — {{ snapshot.period.label }}</strong
                >.<template v-if="!entry.has_custom_interval"> Âmbito: {{ entry.scope_label }}.</template>
            </p>
            <p v-if="entry.has_custom_interval" class="mt-1" data-testid="snapshot-interval">
                Intervalo personalizado: <strong>{{ entry.interval_label }}</strong
                >. {{ entry.reading_label }}.
            </p>
        </div>

        <InovarFileUnavailableNote v-if="entry.inovar_file_unavailable" />

        <!-- O MOMENTO A QUE ESTA PAUTA PERTENCE, a leitura que mostra e a versão. -->
        <AssessmentMomentBanner v-if="moment" :class-ulid="schoolClass.ulid" :moment="moment" />

        <div
            v-if="integrityFailure"
            class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900"
        >
            <p class="font-medium">Esta pauta guardada não pôde ser mostrada.</p>
            <p class="mt-1">{{ integrityFailure }}</p>
        </div>

        <template v-else-if="snapshot">
            <div
                v-if="snapshot.warnings.length"
                class="rounded-lg border border-sky-300 bg-sky-50 px-4 py-3 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
            >
                <p class="font-medium">
                    Avisos registados no momento em que esta pauta foi guardada
                    ({{ snapshot.warnings.length }}):
                </p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5">
                    <li v-for="(warning, index) in snapshot.warnings" :key="index">{{ warning }}</li>
                </ul>
            </div>

            <EvaluationSheetViewControls
                v-model:show-quantitative="showQuantitative"
                v-model:show-domain-detail="showDomainDetail"
                v-model:show-warnings="showWarnings"
                v-model:show-self-assessment="showSelfAssessment"
                :self-assessment-available="selfAssessmentAvailable"
            />

            <EvaluationSheetTable
                :domains="snapshot.domains"
                :students="snapshot.students"
                :show-quantitative="showQuantitative"
                :show-domain-detail="showDomainDetail"
                :show-warnings="showWarnings"
                :show-self-assessment="showSelfAssessment && selfAssessmentAvailable"
            />

            <p class="text-xs text-muted-foreground">
                "—" significa sem elementos, nunca zero. Os nomes, domínios, cores e níveis desta página são os
                que estavam registados no momento em que a pauta foi guardada.
            </p>
        </template>
    </div>
</template>

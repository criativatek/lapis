<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Download, History as HistoryIcon, Printer } from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import AssessmentMomentCard from '@/components/evaluation-sheets/AssessmentMomentCard.vue';
import FormalMomentsList from '@/components/evaluation-sheets/FormalMomentsList.vue';
import InovarFileUnavailableNote from '@/components/evaluation-sheets/InovarFileUnavailableNote.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import type { AssessmentMomentChain, EvaluationSheetHistoryEntry, FormalMoment } from '@/types';

/**
 * Pautas guardadas — os MOMENTOS da avaliação e, a seguir, as pautas guardadas
 * antes de existirem momentos.
 *
 * Cada momento reúne as duas leituras (período e acumulada) e as suas versões:
 * a válida primeiro, as substituídas por baixo. As pautas anteriores à
 * consolidação histórica não têm cabeçalho e continuam listadas como sempre,
 * por ordem inversa de criação.
 *
 * NADA É FUNDIDO. Guardar três vezes o mesmo momento produz três registos, e
 * os três aparecem: uma pauta guardada é a prova do que estava no ecrã naquele
 * instante, e uma prova que desaparece porque chegou outra não é prova nenhuma.
 *
 * «MAIS RECENTE» NÃO É UMA COLUNA NA BASE DE DADOS. É simplesmente o primeiro
 * item desta lista já ordenada pelo servidor; marcá-lo aqui não pode entrar em
 * contradição com o registo, como uma flag persistida entraria.
 *
 * A unidade temporal («Semestre — 1.º Semestre») vem do SNAPSHOT, não da
 * configuração atual: mudar o nome de um período não reescreve o que a
 * história diz sobre o passado.
 */

const props = withDefaults(defineProps<{
    schoolClass: { ulid: string; label: string; subject: string };
    /** Opcional: páginas e testes anteriores à consolidação não o enviam. */
    moments?: AssessmentMomentChain[];
    /** Os momentos formais do ano e o estado de cada um. Opcional pela mesma razão. */
    formalMoments?: FormalMoment[];
    /** SÓ as pautas guardadas antes da consolidação histórica. */
    entries: EvaluationSheetHistoryEntry[];
    /** Retificar, anular e consolidar: decidido pelo servidor (os observadores só consultam). */
    canManageMoments?: boolean;
}>(), { canManageMoments: true });

/** «Comparar momentos» só faz sentido com pelo menos dois momentos em vigor (nem substituídos nem anulados). */
const comparable = computed(
    () => (props.moments ?? []).filter((chain) => chain.versions.some((version) => version.is_valid)).length >= 2,
);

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

/** «Semestre — 1.º Semestre», tal como estava guardado. Nunca uma palavra fixa. */
function temporalUnit(entry: EvaluationSheetHistoryEntry): string {
    const parts = [entry.period_kind_label, entry.period_label].filter((part): part is string => Boolean(part));

    return parts.length ? parts.join(' — ') : '—';
}

function statusClasses(entry: EvaluationSheetHistoryEntry): string {
    if (entry.warning_count > 0) {
        return 'border-amber-300 bg-amber-50 text-amber-900';
    }

    return entry.has_file ? 'border-sky-300 bg-sky-50 text-sky-900' : 'border-border bg-muted/40 text-muted-foreground';
}
</script>

<template>
    <Head :title="`Pautas guardadas — ${schoolClass.label}`" />

    <div class="space-y-4 p-4">
        <div>
            <Heading
                :title="`Pautas guardadas — ${schoolClass.label}`"
                :description="schoolClass.subject"
            />
            <Link
                :href="`/classes/${schoolClass.ulid}/pauta-avaliacao`"
                class="text-sm text-muted-foreground hover:underline"
            >
                ← Voltar à pauta atual
            </Link>
            <Link
                v-if="comparable"
                :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico/comparar`"
                class="ml-4 inline-flex min-h-11 items-center text-sm text-primary hover:underline md:min-h-0"
                data-test="compare-moments-link"
            >
                Comparar momentos →
            </Link>
        </div>

        <FormalMomentsList v-if="formalMoments?.length" :moments="formalMoments" :can-consolidate="canManageMoments !== false" />

        <EmptyState
            v-if="entries.length === 0 && !(moments?.length)"
            title="Ainda não há pautas guardadas nesta turma."
            description="Guarde uma pauta a partir do ecrã da pauta atual para começar o histórico."
            :icon="HistoryIcon"
        />

        <section v-if="moments?.length" aria-labelledby="moments-heading" class="space-y-3">
            <h2 id="moments-heading" class="text-sm font-semibold">Momentos da avaliação</h2>
            <ul class="space-y-3">
                <AssessmentMomentCard
                    v-for="chain in moments"
                    :id="`momento-${chain.key}`"
                    :key="chain.key"
                    :class-ulid="schoolClass.ulid"
                    :chain="chain"
                    :can-rectify="canManageMoments !== false"
                />
            </ul>
        </section>

        <section v-if="entries.length" aria-labelledby="legacy-heading" class="space-y-3">
        <div>
            <h2 id="legacy-heading" class="text-sm font-semibold">Histórico anterior à consolidação — registos originais</h2>
            <p class="text-xs text-muted-foreground">
                Pautas guardadas antes de existirem momentos que não foi possível integrar no histórico consolidado.
                Abrem como sempre abriram; não têm versões nem retificação.
            </p>
        </div>
        <ul class="space-y-3">
            <li
                v-for="(entry, index) in entries"
                :key="entry.ulid"
                class="rounded-lg border border-border bg-background p-4"
                :class="index === 0 ? 'border-primary/50 ring-1 ring-primary/20' : ''"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <Link
                                :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico/${entry.ulid}`"
                                class="font-medium hover:underline"
                            >
                                {{ entry.moment_label }}
                            </Link>
                            <!-- Só o primeiro da lista já ordenada. Nada disto
                                 está persistido — ver o bloco no topo. -->
                            <span
                                v-if="index === 0"
                                class="rounded-full border border-primary/40 bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary"
                            >
                                Mais recente
                            </span>
                        </div>

                        <p class="text-sm text-muted-foreground">
                            {{ temporalUnit(entry) }} · {{ entry.scope_label }}
                        </p>

                        <dl class="flex flex-wrap gap-x-5 gap-y-1 text-xs text-muted-foreground">
                            <div class="flex gap-1">
                                <dt>Data de referência:</dt>
                                <dd class="font-medium text-foreground">{{ formatDate(entry.effective_at) }}</dd>
                            </div>
                            <div class="flex gap-1">
                                <dt>Guardada em:</dt>
                                <dd class="font-medium text-foreground">{{ formatDateTime(entry.exported_at) }}</dd>
                            </div>
                            <div class="flex gap-1">
                                <dt>Por:</dt>
                                <dd class="font-medium text-foreground">{{ entry.author ?? '—' }}</dd>
                            </div>
                        </dl>
                    </div>

                    <div class="flex flex-col items-end gap-1">
                        <span
                            class="rounded-full border px-2 py-0.5 text-xs font-medium"
                            :class="statusClasses(entry)"
                        >
                            {{ entry.status_label }}
                        </span>
                        <span v-if="entry.warning_count > 0" class="text-xs text-amber-800">
                            {{ entry.warning_count }} {{ entry.warning_count === 1 ? 'aviso' : 'avisos' }}
                        </span>
                        <!-- UMA NAVEGAÇÃO NORMAL, não uma visita Inertia: um
                             ficheiro não volta por uma visita Inertia — o
                             cliente exige uma resposta Inertia e deita fora
                             tudo o resto, e o botão pareceria não fazer nada.
                             O ficheiro vive em disco privado e esta rota é a
                             única porta: autoriza a turma e confirma que o
                             registo é dela. -->
                        <InovarFileUnavailableNote v-if="entry.inovar_file_unavailable" />
                        <Button as-child v-if="entry.has_file" variant="outline" size="sm" class="mt-1 text-xs">
                            <a
                                :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico/${entry.ulid}/ficheiro`"
                            >
                                <Download class="size-3.5" />
                                Grelha do Inovar
                            </a>
                        </Button>

                        <!-- ESTE MOMENTO, EM FICHEIRO. Gerado a partir do que
                             ficou guardado e de mais nada: alterar a pauta atual
                             depois disto não muda uma célula do que sai daqui.
                             Coisa diferente da grelha do Inovar acima — esta é
                             para arquivar e para ler. -->
                        <div class="mt-1 flex items-center gap-1">
                            <span class="text-xs text-muted-foreground">Exportar:</span>
                            <Button as-child variant="outline" size="sm" class="text-xs">
                                <a
                                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico/${entry.ulid}/csv`"
                                    :aria-label="`Exportar ${entry.moment_label} em CSV`"
                                >
                                    <Download class="size-3.5" />
                                    CSV (Excel em português)
                                </a>
                            </Button>
                            <a
                                :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico/${entry.ulid}/csv?formato=convencional`"
                                class="text-xs text-muted-foreground underline-offset-2 hover:underline"
                                :aria-label="`Exportar ${entry.moment_label} em CSV convencional`"
                            >
                                CSV convencional (separador vírgula)
                            </a>
                            <Button as-child variant="outline" size="sm" class="text-xs">
                                <a
                                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico/${entry.ulid}/xlsx`"
                                    :aria-label="`Exportar ${entry.moment_label} em Excel`"
                                >
                                    <Download class="size-3.5" />
                                    Excel
                                </a>
                            </Button>
                            <Button as-child variant="outline" size="sm" class="text-xs">
                                <Link
                                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico/${entry.ulid}/impressao`"
                                    :aria-label="`Grelha para imprimir de ${entry.moment_label}`"
                                >
                                    <Printer class="size-3.5" />
                                    Grelha para imprimir
                                </Link>
                            </Button>
                        </div>
                    </div>
                </div>
            </li>
        </ul>

        </section>

        <p class="text-xs text-muted-foreground">
            Cada pauta guardada é imutável: mostra os valores tal como estavam no momento em que foi guardada,
            e nunca é atualizada por alterações posteriores. Retificar um momento cria uma versão nova, com
            motivo — a anterior fica preservada e visível.
        </p>
    </div>
</template>

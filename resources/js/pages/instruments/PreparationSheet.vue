<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Printer } from '@lucide/vue';
import { nextTick } from 'vue';
import PrintableDocument from '@/components/documents/PrintableDocument.vue';
import Heading from '@/components/Heading.vue';
import AdaptationGroups from '@/components/interventions/AdaptationGroups.vue';
import { Button } from '@/components/ui/button';
import { dayLabel } from '@/lib/assessmentAdaptations';
import type { AdaptationGroup } from '@/lib/assessmentAdaptations';

/**
 * A FOLHA DE PREPARAÇÃO de um elemento de avaliação: quem precisa de quê, por adaptação, para
 * preparar a prova ou para combinar a aplicação com um colega. Pedida de propósito — nunca sai
 * junto com a grelha, a Pauta nem o pacote de reunião. Só nome, número e designação; «Como se
 * avalia» só por opção expressa, e sem ela o servidor nem o manda.
 */
const props = defineProps<{
    instrument: { ulid: string; title: string; applied_on: string; class_label: string; subject: string; is_draft: boolean };
    adaptations: AdaptationGroup[];
    has_how: boolean;
    with_how: boolean;
    can_print: boolean;
}>();

function toggleHow(event: Event): void {
    router.get(`/instruments/${props.instrument.ulid}/preparacao`, (event.target as HTMLInputElement).checked ? { como: '1' } : {}, {
        replace: true,
        preserveScroll: true,
        preserveState: true,
    });
}

function print(): void {
    void nextTick(() => window.print());
}
</script>

<template>
    <!-- O título do separador não diz de que trata a folha nem de quem. -->
    <Head title="Folha de preparação" />

    <div class="mx-auto w-full max-w-3xl space-y-4 p-4">
        <div class="space-y-4 print:hidden">
            <Link
                :href="instrument.is_draft && can_print ? `/instruments/${instrument.ulid}/edit` : instrument.is_draft ? '/instruments' : `/instruments/${instrument.ulid}`"
                class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline"
            >← Voltar ao elemento de avaliação</Link>
            <Heading title="Folha de preparação" description="As adaptações à avaliação em vigor à data deste elemento, agrupadas por adaptação." />

            <template v-if="adaptations.length > 0">
                <p class="rounded-md border border-border bg-muted/30 px-3 py-2 text-sm" data-testid="sheet-audience">
                    Esta folha tem dados de alunos. Destina-se a quem prepara ou aplica este elemento de avaliação: não a afixe, não a projete e não a junte aos documentos da turma.
                </p>
                <div v-if="can_print" class="flex flex-wrap items-center gap-x-6 gap-y-2">
                    <Button type="button" variant="outline" class="min-h-11" @click="print">
                        <Printer class="size-4" aria-hidden="true" />
                        Imprimir
                    </Button>
                    <label v-if="has_how" class="flex min-h-11 items-center gap-2 text-sm">
                        <input type="checkbox" class="size-4" :checked="with_how" data-testid="sheet-how" @change="toggleHow">
                        Incluir «Como se avalia»
                    </label>
                </div>
            </template>
        </div>

        <PrintableDocument compact class="rounded-lg border border-border bg-card p-6 text-sm">
            <div class="mb-4 border-b border-border pb-3">
                <p class="text-xs text-muted-foreground">Folha de preparação</p>
                <h1 class="text-lg font-semibold break-words">{{ instrument.title }}</h1>
                <p class="text-muted-foreground">{{ instrument.class_label }} · {{ instrument.subject }} · {{ dayLabel(instrument.applied_on) }}</p>
            </div>
            <AdaptationGroups v-if="adaptations.length > 0" :groups="adaptations" />
            <p v-else class="text-muted-foreground" data-testid="sheet-empty">Não há adaptações à avaliação em vigor à data deste elemento.</p>
        </PrintableDocument>
    </div>
</template>

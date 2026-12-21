<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ExternalLink } from '@lucide/vue';
import { Dialog, DialogDescription, DialogHeader, DialogScrollContent, DialogTitle } from '@/components/ui/dialog';
import type { IncidentDetail } from '@/lib/recordFollowup';
import { formatDay, studentLabel, weekday } from '@/lib/recordFollowup';

/**
 * One student's «Ocorrências disciplinares» in one class: the date and the
 * description of each, as the search shows them. Consultation only — an
 * incident has no alert, no Inovar message and nothing to mark, and no
 * severity is told apart here.
 */
const props = defineProps<{
    detail: IncidentDetail;
    /** The consultation URL as it stands — where «Voltar» of the record comes back to. */
    currentUrl: string;
}>();

const emit = defineEmits<{ close: [] }>();

function recordHref(recordUlid: string): string {
    const query = new URLSearchParams({ registo: recordUlid, voltar: props.currentUrl });

    return `/classes/${props.detail.class.ulid}/records?${query.toString()}`;
}

function onOpenChange(open: boolean): void {
    if (!open) {
        emit('close');
    }
}
</script>

<template>
    <Dialog :open="true" @update:open="onOpenChange">
        <DialogScrollContent class="max-w-2xl gap-5 p-4 sm:p-6" data-test="incident-case">
            <DialogHeader class="pr-8 text-left">
                <DialogTitle class="text-lg">{{ studentLabel(detail.student.number, detail.student.name) }}</DialogTitle>
                <DialogDescription>
                    {{ detail.class.label }} · {{ detail.class.subject }} — {{ detail.category_label }} — {{ detail.window.label }}
                </DialogDescription>
            </DialogHeader>

            <p class="text-sm font-semibold tabular-nums" data-test="incident-figures">{{ detail.count === 1 ? '1 ocorrência' : `${detail.count} ocorrências` }}</p>

            <section aria-labelledby="incident-list">
                <h3 id="incident-list" class="mb-2 text-sm font-semibold">Registos</h3>
                <p v-if="detail.count === 0" class="rounded-lg border border-dashed border-border px-3 py-2 text-sm text-muted-foreground">
                    Já não há ocorrências disciplinares registadas neste período (foram corrigidas ou apagadas).
                </p>
                <ol v-else class="divide-y divide-border rounded-lg border border-border">
                    <li v-for="incident in detail.incidents" :key="incident.ulid" class="flex items-start gap-3 px-3 py-2">
                        <div class="min-w-0 flex-1 text-sm">
                            <p>
                                <span class="font-medium tabular-nums">{{ formatDay(incident.date) }}</span>
                                <span class="text-muted-foreground"> · {{ weekday(incident.date) }}</span>
                            </p>
                            <p v-if="incident.description" class="mt-0.5 break-words text-muted-foreground">{{ incident.description }}</p>
                        </div>
                        <Link
                            :href="recordHref(incident.ulid)"
                            class="inline-flex min-h-11 shrink-0 items-center gap-1 rounded-md px-2 text-xs font-medium text-primary hover:bg-muted/40"
                            :aria-label="`Abrir o registo de ${formatDay(incident.date)}`"
                        >
                            <ExternalLink class="size-3.5" aria-hidden="true" /> Abrir registo
                        </Link>
                    </li>
                </ol>
            </section>

            <section aria-labelledby="incident-rules" class="space-y-1 border-t border-border pt-4 text-sm text-muted-foreground">
                <h3 id="incident-rules" class="text-sm font-semibold text-foreground">Como se contam</h3>
                <p>Cada registo do tipo «Ocorrência disciplinar» deste aluno nesta turma e neste período conta uma vez. Não gera alertas nem mensagem para o Inovar, e a contagem não distingue a gravidade.</p>
            </section>
        </DialogScrollContent>
    </Dialog>
</template>

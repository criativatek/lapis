<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { FormalMoment, FormalMomentState } from '@/types';

/**
 * OS MOMENTOS FORMAIS DO ANO — unidade, tipo e estado —, tal como o servidor os
 * derivou do calendário e dos momentos válidos. Cada «por consolidar» liga à
 * Pauta certa, já no separador certo.
 *
 * SÓ LEITURA. «Não realizado» é um intercalar que passou sem ser guardado:
 * informa, não alarma.
 */
withDefaults(defineProps<{ moments: FormalMoment[]; canConsolidate?: boolean }>(), { canConsolidate: true });

function stateClasses(state: FormalMomentState): string {
    switch (state) {
        case 'consolidated':
            return 'border-emerald-300 bg-emerald-50 text-emerald-900';
        case 'to_consolidate':
            return 'border-amber-300 bg-amber-50 text-amber-900';
        default:
            return 'border-border bg-muted/40 text-muted-foreground';
    }
}
</script>

<template>
    <section v-if="moments.length" aria-labelledby="formal-moments-heading" class="space-y-2" data-testid="formal-moments">
        <div>
            <h2 id="formal-moments-heading" class="text-sm font-semibold">Momentos formais</h2>
            <p class="text-xs text-muted-foreground">
                O que o ano letivo prevê consolidar. É uma sugestão: nada se consolida sem guardar a pauta.
            </p>
        </div>
        <ul class="divide-y divide-border rounded-lg border border-border bg-background">
            <li
                v-for="moment in moments"
                :key="moment.key"
                class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
            >
                <span>
                    <span class="font-medium">{{ moment.type === 'year_final' ? moment.title : moment.unit_label }}</span>
                    <span class="text-muted-foreground"> · {{ moment.type_label }}</span>
                </span>
                <span class="flex items-center gap-3">
                    <Link
                        v-if="canConsolidate && moment.state === 'to_consolidate' && moment.href"
                        :href="moment.href"
                        class="inline-flex min-h-11 items-center text-xs font-medium underline underline-offset-2 hover:no-underline md:min-h-0"
                        :aria-label="`Consolidar: ${moment.title}`"
                    >
                        Consolidar
                    </Link>
                    <span
                        class="rounded-full border px-2 py-0.5 text-[11px] font-medium"
                        :class="stateClasses(moment.state)"
                    >
                        {{ moment.state_label }}
                    </span>
                </span>
            </li>
        </ul>
    </section>
</template>

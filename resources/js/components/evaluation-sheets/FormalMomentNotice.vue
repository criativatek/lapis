<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { FormalMoment } from '@/types';

/**
 * UM AVISO DISCRETO, SÓ INFORMAÇÃO. «O 1.º Semestre terminou e o momento final
 * ainda não foi consolidado.» e uma ação «Consolidar» que abre o diálogo
 * «Guardar» já preenchido com o título estrutural.
 *
 * Derivado do calendário e dos momentos válidos pelo servidor: não se dispensa,
 * não guarda nenhuma preferência, não notifica ninguém, e não consolida nada —
 * consolidar é o professor a guardar a Pauta.
 */
withDefaults(defineProps<{ moments: FormalMoment[]; canConsolidate?: boolean }>(), { canConsolidate: true });

function sentence(moment: FormalMoment): string {
    return moment.type === 'year_final'
        ? 'O ano letivo terminou e o momento final do ano ainda não foi consolidado.'
        : `O ${moment.unit_label} terminou e o momento final ainda não foi consolidado.`;
}
</script>

<template>
    <ul v-if="moments.length" class="print-hide space-y-1" data-testid="formal-moment-notice" aria-label="Momentos por consolidar">
        <li
            v-for="moment in moments"
            :key="moment.key"
            class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md border border-border bg-muted/20 px-3 py-2 text-sm text-muted-foreground"
        >
            <span>{{ sentence(moment) }}</span>
            <Link
                v-if="moment.href && canConsolidate"
                :href="moment.href"
                preserve-scroll
                class="inline-flex min-h-11 items-center font-medium text-foreground underline underline-offset-2 hover:no-underline md:min-h-0"
                :aria-label="`Consolidar: ${moment.title}`"
            >
                Consolidar
            </Link>
        </li>
    </ul>
</template>

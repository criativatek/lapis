<script lang="ts">
export type GridSummary = {
    ulid: string;
    component: string | null;
    season: string | null;
    confirmed_at: string | null;
};
</script>

<script setup lang="ts">
/**
 * «Corrigir por questões»: por cada prova (e época de exame), criar ou abrir a grelha. Lançar a
 * classificação diretamente, na grelha da unidade, continua a ser o caminho mais simples.
 */
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { SEASON_LABELS } from '@/lib/higherEducation';

const props = defineProps<{
    unit: string;
    components: { ulid: string; label: string }[];
    grids: GridSummary[];
    canEdit: boolean;
    /** Na conclusão restrita: abrem-se as grelhas que há, não se criam outras. */
    creationClosed?: boolean;
}>();

const targets = computed(() => [
    ...props.components.map((component) => ({
        key: component.ulid,
        label: component.label,
        payload: { component: component.ulid },
        grid: props.grids.find((grid) => grid.component === component.ulid),
    })),
    ...Object.entries(SEASON_LABELS).map(([season, label]) => ({
        key: season,
        label: `Exame · ${label}`,
        payload: { season },
        grid: props.grids.find((grid) => grid.season === season),
    })),
]);

const started = computed(() => props.grids.length > 0);

function create(payload: Record<string, string>): void {
    router.post(`/superior/unidades/${props.unit}/grelhas`, payload);
}
</script>

<template>
    <details
        class="rounded-lg border border-border p-3 print:hidden"
        :open="started"
        data-test="grid-launcher"
    >
        <summary
            class="min-h-11 cursor-pointer content-center text-sm font-semibold"
        >
            Corrigir uma prova por questões (opcional)
        </summary>
        <p class="mb-2 text-sm text-muted-foreground">
            Pode escrever a classificação diretamente em baixo. Se preferir
            pontuar questão a questão, crie a grelha da prova: o resultado só
            passa para a pauta quando o confirmar.
        </p>
        <ul class="grid gap-2 sm:grid-cols-2">
            <li
                v-for="target in targets"
                :key="target.key"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border px-3 py-1.5 text-sm"
            >
                <span>{{ target.label }}</span>
                <Button v-if="target.grid" as-child size="sm" variant="outline">
                    <Link
                        :href="`/superior/grelhas/${target.grid.ulid}`"
                        :aria-label="`Abrir a grelha de ${target.label}`"
                        :data-test="`open-grid-${target.key}`"
                        >Abrir grelha</Link
                    >
                </Button>
                <Button
                    v-else-if="canEdit && !creationClosed"
                    type="button"
                    size="sm"
                    variant="ghost"
                    :aria-label="`Criar grelha de ${target.label}`"
                    :data-test="`create-grid-${target.key}`"
                    @click="create(target.payload)"
                    >Criar grelha</Button
                >
            </li>
        </ul>
    </details>
</template>

<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import { computed, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

type Domain = { id: number; label: string; removed?: boolean };
type ItemDomains = { points_possible: number | null; domains: { domain_id: number; points: number }[] };

const props = defineProps<{
    item: ItemDomains;
    domains: Domain[];
    selectedDomainIds: number[];
    mode?: 'points' | 'percent';
}>();

const allocationMode = computed(() => props.mode ?? 'points');

// Many instruments assess a single domain — a "Ficha de Gramática" is all
// Gramática. There is no other distribution possible there, so asking the
// teacher to pick the same domain and type 100% on every question would be
// twenty pointless edits. When exactly one domain is selected, the allocation
// is stated rather than configured.
//
// Presentation only: keeping the single allocation in step with the question's
// points is the parent's job, since form.items is its own state and mutating a
// prop from here would be the wrong way round. The allocation is persisted
// exactly as before, and the calculation engine sees no difference.
const soleDomain = computed(() =>
    props.selectedDomainIds.length === 1
        ? (props.domains.find((domain) => domain.id === props.selectedDomainIds[0]) ?? null)
        : null,
);

const isSingleDomain = computed(
    () =>
        soleDomain.value !== null &&
        props.item.domains.length <= 1 &&
        (props.item.domains.length === 0
            ? !soleDomain.value.removed
            : props.item.domains[0].domain_id === soleDomain.value.id),
);

// Um domínio retirado do perfil só se mantém onde a questão já o tem: nunca se
// oferece para uma associação nova (o servidor recusá-la-ia).
const addableDomains = computed(() =>
    props.domains.filter(
        (domain) =>
            !domain.removed &&
            props.selectedDomainIds.includes(domain.id) &&
            !props.item.domains.some((allocation) => allocation.domain_id === domain.id),
    ),
);

// A parte de uma questão num domínio retirado não se altera (só se pode tirar
// ou passar para outro). Sozinha na questão, mudar os pontos mantém os 100 %.
function isReadOnly(allocation: { domain_id: number }): boolean {
    return (
        (allocationMode.value === 'percent' || props.item.domains.length > 1) &&
        props.domains.some((domain) => domain.id === allocation.domain_id && domain.removed)
    );
}

function readOnlyAttributes(allocation: { domain_id: number }): Record<string, string | boolean> {
    return isReadOnly(allocation)
        ? { readonly: true, 'aria-readonly': 'true', title: 'Domínio retirado do perfil: esta parte não se pode alterar.' }
        : {};
}

// A domain that was unselected after a question was already allocated to it
// stays choosable for THAT row (falling back to the full list) so the select
// never silently drops to a blank/mismatched value.
function optionsFor(allocation: { domain_id: number }): Domain[] {
    const used = new Set(props.item.domains.map((candidate) => candidate.domain_id));

    return props.domains.filter(
        (domain) =>
            (domain.id === allocation.domain_id || (!domain.removed && props.selectedDomainIds.includes(domain.id))) &&
            (!used.has(domain.id) || domain.id === allocation.domain_id),
    );
}

// The three mutations below edit `props.item` in place, which is the design:
// the parent hands this component one entry of its own `form.items` and this is
// where that entry is edited. Rewiring it through emits would change the
// component's contract and the parent's, on the instrument editing screen — a
// refactor, not a lint fix, and it is scheduled separately rather than done in
// passing. The rule is right about the smell; it is suppressed here knowingly,
// line by line, so it keeps firing anywhere else.

function addAllocation(): void {
    const firstSelectable = addableDomains.value[0];

    if (!firstSelectable) {
        return;
    }

    // eslint-disable-next-line vue/no-mutating-props -- intentional: see note above
    props.item.domains.push({ domain_id: firstSelectable.id, points: 0 });
}

function removeAllocation(index: number): void {
    // eslint-disable-next-line vue/no-mutating-props -- intentional: see note above
    props.item.domains.splice(index, 1);
}

function allocationPercent(points: number): number {
    const possible = Number(props.item.points_possible) || 0;

    return possible > 0 ? Math.round(((Number(points) || 0) / possible) * 10000) / 100 : 0;
}

function updateAllocationPercent(index: number, value: string | number): void {
    const percent = Math.min(100, Math.max(0, Number(value) || 0));
    // eslint-disable-next-line vue/no-mutating-props -- intentional: see note above
    props.item.domains[index].points = Math.round((Number(props.item.points_possible) || 0) * percent * 100) / 10000;
}

const allocationPercentTotal = computed(() =>
    props.item.domains.reduce((sum, allocation) => sum + allocationPercent(allocation.points), 0),
);

// The question's total is never typed directly — it's the sum of what's
// entered per domain below, kept in sync here as those points change. Skipped
// for a single-domain instrument, where the parent drives the points the other
// way round and this would fight it.
watch(
    () => props.item.domains,
    () => {
        if (isSingleDomain.value || allocationMode.value === 'percent') {
            return;
        }

        if (props.item.domains.length > 0) {
            // eslint-disable-next-line vue/no-mutating-props -- intentional: see note above
            props.item.points_possible = props.item.domains.reduce(
                (sum, allocation) => sum + (Number(allocation.points) || 0),
                0,
            );
        }
    },
    { deep: true },
);
</script>

<template>
    <!--
        Single-domain instrument: nothing to distribute, so the domain is stated
        rather than configured. The teacher still sees which domain the question
        counts toward — they just never have to type 100% again.
    -->
    <div
        v-if="domains.length && isSingleDomain && soleDomain"
        class="border-t border-border pt-2 text-xs text-muted-foreground"
    >
        Domínio: <span class="text-foreground">{{ soleDomain.label }}</span>
    </div>

    <div
        v-else-if="domains.length"
        class="space-y-1.5 border-t border-border pt-3"
    >
        <div class="flex items-center justify-between">
            <span class="text-xs text-muted-foreground">
                {{ allocationMode === 'percent' ? 'Distribuição por domínio' : 'Cotação por domínio' }}
            </span>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                :disabled="addableDomains.length === 0"
                @click="addAllocation"
            >
                <Plus class="size-3.5" /> Domínio
            </Button>
        </div>
        <div v-for="(allocation, allocationIndex) in item.domains" :key="allocationIndex" class="flex items-center gap-2">
            <select
                v-model.number="allocation.domain_id"
                class="h-7 flex-1 rounded-md border border-input bg-transparent px-2 text-xs text-muted-foreground"
            >
                <option v-for="domain in optionsFor(allocation)" :key="domain.id" :value="domain.id">
                    {{ domain.label }}
                </option>
            </select>
            <Input
                v-if="allocationMode === 'percent'"
                :model-value="allocationPercent(allocation.points)"
                type="number"
                min="0"
                max="100"
                step="0.01"
                class="h-7 w-20 text-xs"
                :class="{ 'cursor-not-allowed border-dashed bg-muted text-muted-foreground': isReadOnly(allocation) }"
                v-bind="readOnlyAttributes(allocation)"
                @update:model-value="updateAllocationPercent(allocationIndex, $event)"
            />
            <Input
                v-else
                v-model.number="allocation.points"
                type="number"
                min="0"
                step="0.25"
                class="h-7 w-16 text-xs"
                :class="{ 'cursor-not-allowed border-dashed bg-muted text-muted-foreground': isReadOnly(allocation) }"
                v-bind="readOnlyAttributes(allocation)"
            />
            <span class="text-xs text-muted-foreground">{{ allocationMode === 'percent' ? '%' : 'pts' }}</span>
            <Button type="button" variant="ghost" size="icon" class="size-7" @click="removeAllocation(allocationIndex)">
                <Trash2 class="size-3.5" />
            </Button>
        </div>
        <p v-if="item.domains.length === 0" class="text-xs text-muted-foreground">
            Sem domínio associado a esta questão ainda — acrescenta-se acima.
        </p>
        <p
            v-else-if="allocationMode === 'percent'"
            class="text-xs"
            :class="Math.abs(allocationPercentTotal - 100) < 0.01 ? 'text-emerald-700' : 'text-destructive'"
        >
            Total: {{ allocationPercentTotal }}%{{ Math.abs(allocationPercentTotal - 100) < 0.01 ? ' ✓' : ' — tem de somar 100%' }}
        </p>
    </div>
    <p v-else class="text-xs text-muted-foreground">
        A turma não tem perfil ativo, por isso não há domínios para distribuir.
    </p>
</template>

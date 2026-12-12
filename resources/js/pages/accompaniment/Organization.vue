<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { HandHeart, Plus } from '@lucide/vue';
import { ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import EndAccompanimentDialog from '@/components/accompaniment/EndAccompanimentDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

export type OrganizationRow = {
    ulid: string;
    professional: string;
    identification: string;
    responsibility_label: string;
    starts_on: string;
    ends_on: string | null;
    ended: boolean;
    can_end: boolean;
    can_edit_terms?: boolean;
    /** Reatribuir (continuidade): terminar e criar para outro profissional, num só ato. */
    can_reassign?: boolean;
};

export type Props = {
    accompaniments: {
        data: OrganizationRow[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    filter: 'vigentes' | 'terminados';
    area: { organization: boolean };
};

const props = defineProps<Props>();

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

function setFilter(filter: Props['filter']): void {
    router.get('/acompanhamento/organizacao', { estado: filter === 'vigentes' ? undefined : filter }, { replace: true, preserveState: true });
}

/**
 * O acompanhamento a terminar, à espera de confirmação. O responsável gere a atribuição e não lê
 * o que se registou nela: a confirmação diz que os objetivos em curso ficam «Por rever», sem
 * número (EndAccompanimentDialog).
 */
const ending = ref<OrganizationRow | null>(null);

function end(row: OrganizationRow): void {
    ending.value = row;
}
</script>

<template>
    <Head title="Acompanhamentos da organização" />

    <div class="w-full space-y-2 p-4">
        <PageHeader title="Acompanhamentos da organização" description="Quem acompanha quem. O responsável vê as atribuições, não o conteúdo dos acompanhamentos.">
            <template #actions>
                <Button as-child class="min-h-11">
                    <Link href="/acompanhamento/novo"><Plus class="size-4" /> Atribuir aluno</Link>
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="organization" :area="area" />

        <div class="flex gap-2" role="group" aria-label="Estado dos acompanhamentos">
            <Button :variant="props.filter === 'vigentes' ? 'default' : 'outline'" size="sm" class="min-h-11" :aria-pressed="props.filter === 'vigentes'" @click="setFilter('vigentes')">
                Em curso
            </Button>
            <Button :variant="props.filter === 'terminados' ? 'default' : 'outline'" size="sm" class="min-h-11" :aria-pressed="props.filter === 'terminados'" @click="setFilter('terminados')">
                Terminados
            </Button>
        </div>

        <EmptyState
            v-if="accompaniments.data.length === 0"
            :title="filter === 'vigentes' ? 'Ainda não há acompanhamentos atribuídos.' : 'Não há acompanhamentos terminados.'"
            :icon="HandHeart"
        />

        <ul v-else class="space-y-3 pt-2" data-testid="organization-list">
            <li v-for="row in accompaniments.data" :key="row.ulid" class="space-y-2 rounded-xl border border-border p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium">{{ row.professional }}</p>
                        <p class="text-sm text-muted-foreground">
                            {{ row.identification }} · {{ row.responsibility_label }} · desde {{ date(row.starts_on) }}
                            <template v-if="row.ends_on"> até {{ date(row.ends_on) }}</template>
                        </p>
                    </div>
                    <Badge variant="secondary">{{ row.ended ? 'Terminado' : 'Em curso' }}</Badge>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="row.can_edit_terms" as-child variant="outline" size="sm" class="min-h-11">
                        <Link :href="`/acompanhamento/${row.ulid}/condicoes`">Responsabilidades e datas</Link>
                    </Button>
                    <Button v-if="row.can_reassign" as-child variant="outline" size="sm" class="min-h-11">
                        <Link :href="`/acompanhamento/${row.ulid}/reatribuir`">Reatribuir</Link>
                    </Button>
                    <Button v-if="row.can_end" variant="outline" size="sm" class="min-h-11" @click="end(row)">Terminar</Button>
                </div>
            </li>
        </ul>

        <EndAccompanimentDialog :ulid="ending?.ulid ?? null" who="professional" :goals-in-progress="null" @close="ending = null" />
    </div>
</template>

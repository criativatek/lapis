<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import TableShell from '@/components/TableShell.vue';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { kindLabel, shortDate, UNNAMED_TEACHER } from '@/lib/classSubstitutions';
import type { ClassSubstitution } from '@/lib/classSubstitutions';

type ClassRow = {
    ulid: string;
    label: string;
    subject: string | null;
    academic_year: string;
    titulars: (string | null)[];
    substitutions: ClassSubstitution[];
};

// Só o responsável da organização chega aqui. A página mostra quem leciona cada turma e as
// datas das substituições — nunca conteúdo pedagógico, e não abre as turmas dos colegas.
const props = defineProps<{ classes: ClassRow[]; unassigned: number }>();

const search = ref('');

const filtered = computed(() => {
    const term = search.value.trim().toLocaleLowerCase('pt-PT');

    if (term === '') {
        return props.classes;
    }

    return props.classes.filter((row) =>
        [row.label, row.subject ?? '', row.academic_year, ...row.titulars, ...row.substitutions.map((item) => item.name)]
            .some((value) => (value ?? '').toLocaleLowerCase('pt-PT').includes(term)),
    );
});

const pending = computed(() =>
    props.classes.flatMap((row) => row.substitutions.filter((item) => item.pending !== null).map((item) => ({ row, item }))),
);

function titularsLabel(row: ClassRow): string {
    return row.titulars.length === 0 ? 'Sem titular' : row.titulars.map((name) => name ?? UNNAMED_TEACHER).join(', ');
}

function datesLabel(item: ClassSubstitution): string {
    const parts = [`desde ${shortDate(item.starts_on)}`];

    if (item.expected_end_on !== null) {
        parts.push(`fim previsto ${shortDate(item.expected_end_on)}`);
    }

    if (item.ends_on !== null) {
        parts.push(`acesso até ${shortDate(item.ends_on)}`);
    }

    return parts.join(' · ');
}
</script>

<template>
    <Head title="Substituições" />

    <div class="mx-auto w-full max-w-4xl space-y-6 p-4">
        <Heading
            title="Substituições"
            description="Quem leciona cada turma: substituições temporárias e passagem de titularidade. Gerir quem leciona uma turma não a abre a quem gere."
        />

        <nav aria-label="Outras páginas da equipa" class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
            <Link href="/team" class="inline-flex min-h-11 items-center underline-offset-4 hover:underline">Equipa</Link>
            <Link href="/classes/reassignment" class="inline-flex min-h-11 items-center underline-offset-4 hover:underline" data-testid="unassigned-link">
                Turmas a reatribuir ({{ props.unassigned }})
            </Link>
        </nav>

        <section v-if="pending.length > 0" class="space-y-2 rounded-lg border border-border p-4" data-testid="substitution-pending">
            <h2 class="text-sm font-medium">Pendências</h2>
            <ul class="space-y-1 text-sm">
                <li v-for="{ row, item } in pending" :key="item.ulid">
                    <Link :href="`/classes/substitutions/${row.ulid}`" class="inline-flex min-h-11 items-center gap-2 underline-offset-4 hover:underline">
                        <span>{{ row.label }} — {{ item.name ?? UNNAMED_TEACHER }}</span>
                        <Badge :variant="item.pending?.tone === 'warning' ? 'destructive' : 'secondary'">{{ item.pending?.label }}</Badge>
                    </Link>
                </li>
            </ul>
        </section>

        <p v-if="props.classes.length === 0" class="text-sm text-muted-foreground">Não há turmas com professor nesta organização.</p>

        <template v-else>
            <div class="max-w-sm">
                <label for="substitutions-search" class="sr-only">Procurar turma ou professor</label>
                <Input id="substitutions-search" v-model="search" type="search" placeholder="Procurar turma ou professor…" class="min-h-11" />
            </div>

            <TableShell head-class="text-xs">
                <template #head>
                    <tr>
                        <th class="px-3 py-2 font-medium">Turma</th>
                        <th class="px-3 py-2 font-medium">Titular</th>
                        <th class="px-3 py-2 font-medium">Substituições em vigor</th>
                        <th class="px-3 py-2 text-right font-medium">Ação</th>
                    </tr>
                </template>
                <template #body>
                    <tr v-for="row in filtered" :key="row.ulid" data-testid="substitution-class-row">
                        <td class="px-3 py-2">
                            <span class="font-medium">{{ row.label }}</span>
                            <span class="block text-xs text-muted-foreground">{{ row.subject ?? '—' }} · {{ row.academic_year }}</span>
                        </td>
                        <td class="px-3 py-2">{{ titularsLabel(row) }}</td>
                        <td class="px-3 py-2">
                            <span v-if="row.substitutions.length === 0" class="text-muted-foreground">—</span>
                            <span v-for="item in row.substitutions" :key="item.ulid" class="block">
                                {{ item.name ?? UNNAMED_TEACHER }} — {{ kindLabel(item.kind) }}
                                <span class="block text-xs text-muted-foreground">{{ datesLabel(item) }}</span>
                            </span>
                        </td>
                        <td class="px-3 py-2 text-right">
                            <Link
                                :href="`/classes/substitutions/${row.ulid}`"
                                class="inline-flex min-h-11 items-center underline-offset-4 hover:underline"
                                :aria-label="`Gerir ${row.label}`"
                            >
                                Gerir
                            </Link>
                        </td>
                    </tr>
                    <tr v-if="filtered.length === 0">
                        <td colspan="4" class="px-3 py-4 text-muted-foreground">Nenhuma turma corresponde à procura.</td>
                    </tr>
                </template>
            </TableShell>
        </template>
    </div>
</template>

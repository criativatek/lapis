<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Pencil, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import StudentNotebookEntryForm from '@/components/accompaniment/StudentNotebookEntryForm.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { notebookDate, scopeBadgeClass } from '@/lib/studentNotebook';
import type { NotebookEntry, NotebookFormOptions, NotebookOption } from '@/lib/studentNotebook';

/**
 * A CADERNETA PEDAGÓGICA do aluno (§10.22): registar depressa (um texto, o tipo e com quem
 * partilhar) e consultar por ordem cronológica, do mais recente, com filtros por tipo, autor e
 * contexto. Cada registo mostra o autor, a data, o contexto e com quem foi partilhado.
 *
 * O servidor decide o que cada pessoa lê e se pode escrever (404 aos outros). Só o autor edita
 * ou elimina um registo; quem já não trabalha hoje com o aluno só restringe a partilha dos seus.
 * O título da página é genérico: o nome do aluno nunca vai para o título.
 */
export type Props = {
    student: { ulid: string; identification: string };
    entries: {
        data: NotebookEntry[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    filters: { tipo: string; autor: string; contexto: string };
    filterOptions: { kinds: NotebookOption[]; authors: NotebookOption[]; contexts: NotebookOption[] };
    totalEntries: number;
    form: NotebookFormOptions;
    can: { write: boolean; change: boolean };
    backHref: string;
};

const props = defineProps<Props>();

const baseUrl = computed(() => `/acompanhamento/alunos/${props.student.ulid}/caderneta`);

// --- Filtros -----------------------------------------------------------------

const kind = ref(props.filters.tipo);
const author = ref(props.filters.autor);
const context = ref(props.filters.contexto);
const filtering = computed(() => props.filters.tipo !== '' || props.filters.autor !== '' || props.filters.contexto !== '');

function applyFilters(): void {
    router.get(
        baseUrl.value,
        { tipo: kind.value || undefined, autor: author.value || undefined, contexto: context.value || undefined },
        { replace: true, preserveState: true, preserveScroll: true },
    );
}

function clearFilters(): void {
    kind.value = '';
    author.value = '';
    context.value = '';
    applyFilters();
}

// --- Edição (um registo de cada vez) ----------------------------------------

const editing = ref<{ ulid: string; mode: 'full' | 'narrow' } | null>(null);

function startEdit(entry: NotebookEntry, mode: 'full' | 'narrow'): void {
    editing.value = { ulid: entry.ulid, mode };
}

// --- Eliminar ------------------------------------------------------------------

const entryToDelete = ref<NotebookEntry | null>(null);
const deleting = ref(false);
const deleteOpen = computed({
    get: () => entryToDelete.value !== null,
    set: (open: boolean) => {
        if (!open) {
            entryToDelete.value = null;
        }
    },
});

function confirmDelete(): void {
    const entry = entryToDelete.value;

    if (entry === null || deleting.value) {
        return;
    }

    deleting.value = true;
    router.delete(`${baseUrl.value}/${entry.ulid}`, {
        preserveScroll: true,
        onFinish: () => {
            deleting.value = false;
            entryToDelete.value = null;
        },
    });
}

// --- Paginação -------------------------------------------------------------------

const paginated = computed(() => props.entries.links.length > 3);

/** As setas escritas aqui: o projeto não tem `lang/pt_PT/pagination.php`. */
function pageLinkLabel(index: number, label: string): string {
    if (index === 0) {
        return '‹ Anterior';
    }

    if (index === props.entries.links.length - 1) {
        return 'Seguinte ›';
    }

    return label;
}
</script>

<template>
    <!-- O título é genérico de propósito: o nome do aluno nunca vai para o título da página. -->
    <Head title="Caderneta pedagógica" />

    <div class="mx-auto w-full max-w-3xl space-y-4 p-4">
        <PageHeader
            :title="`Caderneta pedagógica de ${student.identification}`"
            description="Anotações rápidas de quem trabalha com o aluno: conquistas, dificuldades, estratégias úteis e o que se observa. Distinta do diário e dos lembretes pessoais."
        >
            <template #actions>
                <Button as-child variant="outline" class="min-h-11">
                    <Link :href="backHref">Voltar</Link>
                </Button>
            </template>
        </PageHeader>

        <section v-if="can.write" id="novo-registo" class="scroll-mt-4 space-y-3 rounded-xl border border-border p-4" aria-labelledby="novo-registo-titulo">
            <h2 id="novo-registo-titulo" class="text-base font-semibold">Novo registo</h2>
            <StudentNotebookEntryForm :options="form" :action="baseUrl" method="post" id-prefix="new-entry" submit-label="Guardar registo" />
        </section>
        <p v-else-if="can.change" class="rounded-lg border border-border bg-muted/40 p-3 text-sm text-muted-foreground" data-testid="notebook-read-only">
            Já não trabalhas hoje com este aluno: vês só os registos que escreveste, e podes restringir a partilha deles ou eliminá-los.
        </p>

        <section class="space-y-3" aria-labelledby="registos-titulo">
            <h2 id="registos-titulo" class="text-base font-semibold">Registos</h2>

            <div v-if="totalEntries > 0" class="grid grid-cols-1 gap-3 sm:grid-cols-3" data-testid="notebook-filters">
                <div class="grid gap-1">
                    <Label for="filter-kind">Tipo</Label>
                    <NativeSelect id="filter-kind" v-model="kind" class="h-11" @change="applyFilters">
                        <option value="">Todos os tipos</option>
                        <option v-for="option in filterOptions.kinds" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                </div>
                <div class="grid gap-1">
                    <Label for="filter-author">Autor</Label>
                    <NativeSelect id="filter-author" v-model="author" class="h-11" @change="applyFilters">
                        <option value="">Todos os autores</option>
                        <option v-for="option in filterOptions.authors" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                </div>
                <div class="grid gap-1">
                    <Label for="filter-context">Contexto</Label>
                    <NativeSelect id="filter-context" v-model="context" class="h-11" @change="applyFilters">
                        <option value="">Todos os contextos</option>
                        <option v-for="option in filterOptions.contexts" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                </div>
            </div>
            <Button v-if="filtering" type="button" variant="ghost" class="min-h-11" data-testid="clear-filters" @click="clearFilters">Limpar filtros</Button>

            <p v-if="totalEntries === 0" class="text-sm text-muted-foreground" data-testid="notebook-empty">Ainda não há registos que possas ler nesta caderneta.</p>
            <p v-else-if="entries.data.length === 0" class="text-sm text-muted-foreground" data-testid="notebook-no-results">Nenhum registo com estes filtros.</p>

            <ul v-else class="space-y-3">
                <li v-for="entry in entries.data" :key="entry.ulid" class="space-y-2 rounded-xl border border-border p-3" data-testid="notebook-entry">
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                        <span class="font-medium">{{ entry.kind_label }}</span>
                        <span class="text-muted-foreground">· {{ notebookDate(entry.occurred_on) }}</span>
                        <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs" :class="scopeBadgeClass(entry.scope)" data-testid="notebook-entry-scope">
                            {{ entry.scope_label }}
                        </span>
                    </div>
                    <p class="text-xs text-muted-foreground" data-testid="notebook-entry-meta">
                        {{ entry.author }} · {{ entry.context_label }}<template v-if="entry.edited"> · editado</template>
                    </p>

                    <StudentNotebookEntryForm
                        v-if="editing && editing.ulid === entry.ulid"
                        :options="form"
                        :action="`${baseUrl}/${entry.ulid}`"
                        method="put"
                        :entry="entry"
                        :mode="editing.mode"
                        :id-prefix="`edit-${entry.ulid}`"
                        @saved="editing = null"
                        @cancel="editing = null"
                    />
                    <template v-else>
                        <p class="text-sm whitespace-pre-line [overflow-wrap:anywhere]">{{ entry.body }}</p>

                        <div v-if="entry.is_own && can.change" class="flex flex-wrap gap-2">
                            <Button v-if="entry.can_edit" type="button" variant="outline" class="min-h-11" data-testid="notebook-entry-edit" @click="startEdit(entry, 'full')">
                                <Pencil class="size-4" aria-hidden="true" /> Editar
                            </Button>
                            <Button
                                v-else-if="entry.can_narrow && entry.scope !== 'private'"
                                type="button"
                                variant="outline"
                                class="min-h-11"
                                data-testid="notebook-entry-narrow"
                                @click="startEdit(entry, 'narrow')"
                            >
                                Restringir a partilha
                            </Button>
                            <Button v-if="entry.can_delete" type="button" variant="ghost" class="min-h-11" data-testid="notebook-entry-delete" @click="entryToDelete = entry">
                                <Trash2 class="size-4" aria-hidden="true" /> Eliminar
                            </Button>
                        </div>
                    </template>
                </li>
            </ul>

            <nav v-if="paginated" class="flex flex-wrap gap-1" aria-label="Páginas da caderneta">
                <template v-for="(link, index) in entries.links" :key="index">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-md border border-border px-3 text-sm"
                        :class="link.active ? 'bg-primary text-primary-foreground' : 'hover:bg-muted/40'"
                        :aria-current="link.active ? 'page' : undefined"
                        preserve-scroll
                    >
                        {{ pageLinkLabel(index, link.label) }}
                    </Link>
                    <span v-else class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-md border border-border px-3 text-sm text-muted-foreground opacity-50">
                        {{ pageLinkLabel(index, link.label) }}
                    </span>
                </template>
            </nav>
        </section>

        <Dialog v-model:open="deleteOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Eliminar registo?</DialogTitle>
                    <DialogDescription>O registo deixa de aparecer na caderneta, para ti e para quem o lia.</DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button type="button" variant="secondary" class="min-h-11" :disabled="deleting" @click="entryToDelete = null">Cancelar</Button>
                    <Button type="button" variant="destructive" class="min-h-11" :disabled="deleting" data-testid="confirm-delete" @click="confirmDelete">
                        <Trash2 class="size-4" aria-hidden="true" /> Eliminar
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

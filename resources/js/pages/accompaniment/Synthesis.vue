<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { reactive } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useUnsavedSource } from '@/composables/useUnsavedForms';
import type { SynthesisSection } from '@/lib/syntheses';

/**
 * O editor de uma SÍNTESE DE AVALIAÇÃO (E13, contributo 1, decisão 1). Cada secção mostra
 * os FACTOS registados (as tabelas que vão também para o PDF e o Word) ao lado do texto
 * composto, que o profissional revê e reescreve: o sistema compõe, não conclui. «Finalizar»
 * congela tudo; uma síntese finalizada não se altera — uma nova versão cria-se a partir
 * dela. Sem IA em nenhuma secção.
 *
 * O título da página é genérico: o nome do aluno nunca vai para o título.
 */
export type Props = {
    synthesis: {
        ulid: string;
        title: string;
        status: 'draft' | 'finalized';
        status_label: string;
        scope_label: string;
        author: string;
        is_own: boolean;
        created_at: string;
        finalized_at: string | null;
        based_on: { ulid: string; title: string } | null;
    };
    /** `href` só para quem acompanha hoje o aluno: a ficha não abre a mais ninguém. */
    student: { ulid: string | null; identification: string | null; href?: string | null };
    /** Porque está só de leitura (acompanhamento terminado; adenda C1). */
    readOnlyNote?: string | null;
    /** De que dia são os dados e, com escolha, que é parcial — como no PDF e no Word. */
    notices?: string[];
    sections: SynthesisSection[];
    can: { update: boolean; finalize: boolean; delete: boolean; derive: boolean; export: boolean };
    area?: { organization: boolean };
};

const props = defineProps<Props>();

const drafts = reactive<Record<string, string>>(Object.fromEntries(props.sections.map((section) => [section.key, section.body ?? ''])));
const saving = reactive<Record<string, boolean>>({});

const base = `/acompanhamento/sinteses/${props.synthesis.ulid}`;

/** A gravação do texto de uma secção está a sair agora (a guarda nunca a interroga). */
let savingText = false;

/** Guarda o texto de uma secção e diz se o servidor o aceitou. */
function saveSection(section: SynthesisSection): Promise<boolean> {
    if (!section.ulid) {
        return Promise.resolve(false);
    }

    return new Promise((resolve) => {
        let accepted = false;

        saving[section.key] = true;
        savingText = true;

        try {
            router.put(
                `${base}/seccoes/${section.ulid}`,
                { body: drafts[section.key] ?? '' },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        accepted = true;
                        // O que ficou guardado é o que o servidor devolve (pode tê-lo aparado).
                        drafts[section.key] = props.sections.find((row) => row.key === section.key)?.body ?? '';
                    },
                    onFinish: () => {
                        saving[section.key] = false;
                        resolve(accepted);
                    },
                },
            );
        } finally {
            savingText = false;
        }
    });
}

function save(section: SynthesisSection): void {
    void saveSection(section);
}

/** As secções cujo texto no ecrã difere do que está guardado. */
function unsavedSections(): SynthesisSection[] {
    return props.can.update ? props.sections.filter((section) => section.ulid && (drafts[section.key] ?? '') !== (section.body ?? '')) : [];
}

// ALTERAÇÕES POR GUARDAR (a guarda única da aplicação, useUnsavedForms): o texto das secções só
// se grava em «Guardar texto». Sair, finalizar ou regenerar com texto por guardar pergunta
// primeiro; «Guardar e continuar» grava todas as secções mexidas, uma a uma.
useUnsavedSource({
    label: 'Síntese de avaliação',
    isDirty: () => unsavedSections().length > 0,
    isSubmitting: () => savingText,
    async save(): Promise<boolean> {
        for (const section of unsavedSections()) {
            if (!(await saveSection(section))) {
                return false;
            }
        }

        return true;
    },
    discard: () => props.sections.forEach((section) => (drafts[section.key] = section.body ?? '')),
});

function toggleIncluded(section: SynthesisSection): void {
    if (!section.ulid) {
        return;
    }

    router.put(`${base}/seccoes/${section.ulid}`, { included: !section.included }, { preserveScroll: true });
}

function restore(section: SynthesisSection): void {
    if (!section.ulid) {
        return;
    }

    router.post(`${base}/seccoes/${section.ulid}/restaurar`, {}, {
        preserveScroll: true,
        onSuccess: () => {
            const fresh = props.sections.find((row) => row.key === section.key);
            drafts[section.key] = fresh?.body ?? '';
        },
    });
}

function regenerate(): void {
    router.post(`${base}/gerar`, {}, {
        preserveScroll: true,
        onSuccess: () => props.sections.forEach((section) => (drafts[section.key] = section.body ?? '')),
    });
}

function finalize(): void {
    if (window.confirm('Finalizar a síntese? Depois de finalizada não se altera; uma correção faz-se numa nova versão.')) {
        router.post(`${base}/finalizar`, {}, { preserveScroll: true });
    }
}

function derive(): void {
    router.post(`${base}/derivar`);
}

function destroy(): void {
    if (window.confirm('Eliminar este rascunho? Não pode ser desfeito.')) {
        router.delete(base);
    }
}

function paragraphs(body: string | null): string[] {
    return (body ?? '')
        .split(/\n\s*\n/)
        .map((chunk) => chunk.trim())
        .filter((chunk) => chunk !== '');
}
</script>

<template>
    <Head title="Síntese de avaliação" />

    <div class="mx-auto w-full max-w-3xl space-y-3 p-4">
        <PageHeader :title="synthesis.title" :description="`${student.identification ?? ''} · ${synthesis.scope_label}`">
            <template #actions>
                <Button v-if="student.href" as-child variant="outline" size="sm" class="min-h-11">
                    <Link :href="student.href">Voltar ao aluno</Link>
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="students" :area="area ?? { organization: false }" />

        <div class="flex flex-wrap items-center gap-2 text-sm" data-testid="synthesis-meta">
            <Badge :variant="synthesis.status === 'finalized' ? 'default' : 'secondary'" data-testid="synthesis-status">{{ synthesis.status_label }}</Badge>
            <span class="text-muted-foreground">Autor: {{ synthesis.author }}</span>
            <Link v-if="synthesis.based_on" :href="`/acompanhamento/sinteses/${synthesis.based_on.ulid}`" class="inline-flex min-h-11 items-center text-xs underline underline-offset-4">
                Criada a partir de «{{ synthesis.based_on.title }}»
            </Link>
        </div>

        <div v-if="(notices ?? []).length > 0" class="space-y-0.5 text-xs text-muted-foreground" data-testid="synthesis-notices">
            <p v-for="notice in notices" :key="notice">{{ notice }}</p>
        </div>

        <p v-if="readOnlyNote" class="rounded-md border border-border bg-muted/50 p-3 text-sm" role="status" data-testid="synthesis-read-only">
            {{ readOnlyNote }}
        </p>

        <p v-if="synthesis.status === 'draft' && can.update" class="rounded-md bg-muted/50 p-3 text-xs text-muted-foreground" data-testid="synthesis-draft-note">
            Rascunho composto a partir dos registos, sem conclusões: em cada secção estão os factos registados e um texto que pode
            reescrever. Diga por palavras suas o que os registos significam — a síntese só diz o que foi registado.
        </p>

        <div class="flex flex-wrap gap-2" data-testid="synthesis-actions">
            <template v-if="can.export">
                <Button as-child variant="outline" class="min-h-11">
                    <a :href="`${base}/pdf`" data-testid="synthesis-pdf">Exportar PDF</a>
                </Button>
                <Button as-child variant="outline" class="min-h-11">
                    <a :href="`${base}/word`" data-testid="synthesis-docx">Exportar Word</a>
                </Button>
            </template>
            <Button v-if="can.update" type="button" variant="outline" class="min-h-11" data-testid="synthesis-regenerate" @click="regenerate">
                Atualizar factos
            </Button>
            <Button v-if="can.finalize" type="button" class="min-h-11" data-testid="synthesis-finalize" @click="finalize">Finalizar</Button>
            <Button v-if="synthesis.status === 'finalized' && can.derive" type="button" variant="outline" class="min-h-11" data-testid="synthesis-derive" @click="derive">
                Criar nova versão
            </Button>
            <Button v-if="can.delete" type="button" variant="ghost" class="min-h-11 text-destructive" data-testid="synthesis-delete" @click="destroy">
                Eliminar rascunho
            </Button>
        </div>

        <section
            v-for="section in sections"
            :key="section.key"
            class="space-y-3 rounded-xl border border-border p-3"
            :class="{ 'opacity-60': !section.included }"
            :aria-labelledby="`synthesis-${section.key}`"
            data-testid="synthesis-section"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 :id="`synthesis-${section.key}`" class="text-base font-semibold">{{ section.heading }}</h2>
                <label v-if="can.update && section.ulid" class="flex min-h-11 items-center gap-2 text-xs">
                    <input type="checkbox" class="size-4" :checked="section.included" data-testid="synthesis-include" @change="toggleIncluded(section)" />
                    Incluir no documento
                </label>
            </div>

            <details class="group rounded-lg bg-muted/40" :open="section.tables.length > 0" data-testid="synthesis-facts">
                <summary class="flex min-h-11 cursor-pointer items-center justify-between gap-2 px-3 text-sm font-medium">
                    Factos registados
                    <ChevronDown class="size-4 transition-transform group-open:rotate-180" aria-hidden="true" />
                </summary>
                <div class="space-y-3 px-3 pb-3">
                    <p v-if="section.tables.length === 0" class="text-xs text-muted-foreground">Não há registos para esta secção no intervalo.</p>
                    <div v-for="(table, index) in section.tables" :key="index" class="space-y-1 overflow-x-auto">
                        <p v-if="table.caption" class="text-xs font-semibold">{{ table.caption }}</p>
                        <table class="w-full min-w-max text-left text-xs">
                            <thead>
                                <tr>
                                    <th v-for="header in table.headers" :key="header" class="border-b border-border px-2 py-1 font-medium">{{ header }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(row, rowIndex) in table.rows" :key="rowIndex">
                                    <td v-for="(cell, cellIndex) in row" :key="cellIndex" class="border-b border-border/60 px-2 py-1 align-top whitespace-pre-line">{{ cell }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </details>

            <div v-if="can.update && section.ulid" class="space-y-2">
                <label :for="`synthesis-body-${section.key}`" class="text-xs font-medium text-muted-foreground">
                    Texto da secção <span v-if="section.edited">(editado por si)</span>
                </label>
                <textarea
                    :id="`synthesis-body-${section.key}`"
                    v-model="drafts[section.key]"
                    rows="6"
                    class="w-full rounded-md border border-input bg-transparent p-3 text-sm"
                    data-testid="synthesis-body"
                />
                <div class="flex flex-wrap gap-2">
                    <Button type="button" class="min-h-11" :disabled="saving[section.key]" data-testid="synthesis-save" @click="save(section)">Guardar texto</Button>
                    <Button v-if="section.can_restore" type="button" variant="outline" class="min-h-11" data-testid="synthesis-restore" @click="restore(section)">
                        Repor texto composto
                    </Button>
                </div>
            </div>
            <div v-else class="space-y-2 text-sm" data-testid="synthesis-text">
                <p v-if="paragraphs(section.body).length === 0" class="text-muted-foreground">Sem texto.</p>
                <p v-for="(paragraph, index) in paragraphs(section.body)" :key="index" class="whitespace-pre-line">{{ paragraph }}</p>
            </div>
        </section>
    </div>
</template>

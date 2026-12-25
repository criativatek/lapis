<script setup lang="ts">
import type { DemoReportDocument } from '@/lib/demo';

/**
 * O relatório de turma da demonstração, como documento — SÓ LEITURA.
 *
 * É o array que o ReportDocumentBuilder real produziu no gerador, o MESMO que o
 * PDF e o Word imprimem: título, linha de metadados, carimbo de rascunho,
 * secções em parágrafos, listas e tabelas. Esta folha só o desenha. Nenhuma
 * secção é escrita aqui, e as que a aplicação não preencheu não aparecem.
 */
defineProps<{
    document: DemoReportDocument;
}>();
</script>

<template>
    <article class="rounded-[14px] border border-border bg-white p-5 text-neutral-900 shadow-sm sm:p-10 dark:bg-white" aria-labelledby="demo-report-title" data-testid="demo-report">
        <p v-if="document.draft_note" class="mb-4 text-xs font-semibold tracking-wide text-neutral-600 uppercase">{{ document.draft_note }}</p>
        <p v-if="document.identity?.name" class="text-sm text-neutral-700">{{ document.identity.name }}</p>
        <div class="mt-6 border-b border-neutral-300 pb-4">
            <h3 id="demo-report-title" class="font-serif text-[1.4rem] leading-tight">{{ document.title }}</h3>
            <p v-if="document.subtitle" class="mt-1 text-sm text-neutral-700">{{ document.subtitle }}</p>
            <p v-for="note in document.notices ?? []" :key="note" class="mt-1 text-xs text-neutral-700">{{ note }}</p>
        </div>

        <div class="mt-6 space-y-6">
            <section v-for="(section, index) in document.sections" :key="index" class="space-y-2" :data-testid="`demo-report-section-${index}`">
                <h4 class="text-[0.95rem] leading-snug font-semibold">{{ section.heading }}</h4>
                <template v-for="(block, blockIndex) in section.blocks" :key="blockIndex">
                    <template v-if="block.kind === 'list'">
                        <p v-if="block.lead" class="text-sm leading-relaxed">{{ block.lead }}</p>
                        <ul class="ml-5 list-disc space-y-1 text-sm leading-relaxed">
                            <li v-for="(item, itemIndex) in block.items ?? []" :key="itemIndex">{{ item }}</li>
                        </ul>
                    </template>
                    <p v-else class="text-sm leading-relaxed whitespace-pre-line">{{ block.text }}</p>
                </template>
                <div v-for="(table, tableIndex) in section.tables" :key="`t${tableIndex}`" class="overflow-x-auto" tabindex="0" role="region" :aria-label="table.caption ?? section.heading">
                    <table class="w-full min-w-[24rem] border-collapse text-sm tabular-nums">
                        <caption v-if="table.caption" class="pb-1 text-left text-xs text-neutral-700">{{ table.caption }}</caption>
                        <thead>
                            <tr>
                                <th v-for="(header, headerIndex) in table.headers" :key="headerIndex" scope="col" class="border-b border-neutral-400 px-2 py-1 text-left text-xs font-semibold">
                                    {{ header }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(row, rowIndex) in table.rows" :key="rowIndex" class="border-b border-neutral-200">
                                <td v-for="(cell, cellIndex) in row" :key="cellIndex" class="px-2 py-1" :class="(table.numeric ?? []).includes(cellIndex) ? 'text-right' : ''">
                                    {{ cell }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="mt-10 space-y-8 text-sm">
            <p v-if="document.meta.author" class="text-neutral-700">{{ document.meta.author }}</p>
            <div class="w-56 border-t border-neutral-500 pt-1.5 text-xs text-neutral-700">{{ document.meta.signature_caption }}</div>
        </div>
    </article>
</template>

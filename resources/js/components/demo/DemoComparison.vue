<script setup lang="ts">
import type { DemoComparison, DemoReading } from '@/lib/demo';
import { pct } from '@/lib/results';

/**
 * O que mudou na pauta: os alunos cujo resultado global, nível ou aviso de
 * cobertura o motor deu diferente, antes e depois. Serve os exemplos
 * predefinidos e o recálculo livre — os valores vêm sempre do motor.
 */
withDefaults(
    defineProps<{
        comparison: DemoComparison[];
        caption: string;
        testid?: string;
    }>(),
    { testid: 'demo-comparison' },
);

function readingText(value: DemoReading): string {
    const level = value.level === null ? 'sem nível' : `nível ${value.level}${value.levelLabel ? ` (${value.levelLabel})` : ''}`;

    return `${pct(value.normalized)} · ${level}`;
}
</script>

<template>
    <div>
        <h3 class="text-sm font-semibold">O que muda na pauta ({{ comparison.length }} {{ comparison.length === 1 ? 'aluno' : 'alunos' }})</h3>
        <p v-if="comparison.length === 0" class="mt-1 text-sm text-muted-foreground">Nenhum resultado muda.</p>
        <!-- No telemóvel, uma lista: cinco colunas não cabem em 390 px sem esconder o «depois». -->
        <ul v-if="comparison.length" class="mt-2 divide-y divide-border text-sm sm:hidden" :data-testid="`${testid}-list`">
            <li v-for="row in comparison" :key="row.enrollmentId" class="space-y-0.5 py-2">
                <p class="font-medium">{{ row.number ?? '—' }}. {{ row.name }}</p>
                <p><span class="text-muted-foreground">Antes:</span> {{ readingText(row.before) }}</p>
                <p><span class="text-muted-foreground">Depois:</span> <span class="font-medium">{{ readingText(row.after) }}</span></p>
                <p class="text-muted-foreground">
                    {{ row.levelChanged ? 'Muda o nível proposto.' : 'Muda a percentagem; o nível mantém-se.' }}
                    <template v-if="row.coverageChanged">
                        {{ row.after.coverageWarning ? ' Passa a ter aviso de cobertura.' : ' Deixa de ter aviso de cobertura.' }}
                    </template>
                </p>
            </li>
        </ul>
        <div v-if="comparison.length" class="mt-2 hidden overflow-x-auto rounded-md focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none sm:block" tabindex="0" role="region" :aria-label="caption">
            <table class="w-full min-w-[34rem] text-sm tabular-nums" :data-testid="testid">
                <caption class="sr-only">{{ caption }}</caption>
                <thead>
                    <tr class="border-b border-border text-left text-xs text-muted-foreground">
                        <th scope="col" class="py-2 pr-3 font-semibold">N.º</th>
                        <th scope="col" class="py-2 pr-3 font-semibold">Aluno</th>
                        <th scope="col" class="py-2 pr-3 font-semibold">Antes</th>
                        <th scope="col" class="py-2 pr-3 font-semibold">Depois</th>
                        <th scope="col" class="py-2 font-semibold">O que mudou</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in comparison" :key="row.enrollmentId" class="border-b border-border last:border-0">
                        <td class="py-2 pr-3">{{ row.number ?? '—' }}</td>
                        <th scope="row" class="py-2 pr-3 text-left font-medium">{{ row.name }}</th>
                        <td class="py-2 pr-3">{{ readingText(row.before) }}</td>
                        <td class="py-2 pr-3 font-medium">{{ readingText(row.after) }}</td>
                        <td class="py-2">
                            <span v-if="row.levelChanged">Muda o nível proposto.</span>
                            <span v-else>Muda a percentagem; o nível mantém-se.</span>
                            <span v-if="row.coverageChanged">
                                {{ row.after.coverageWarning ? ' Passa a ter aviso de cobertura.' : ' Deixa de ter aviso de cobertura.' }}
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>

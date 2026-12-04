<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import type { AssessmentMomentSummary, YearSynthesisDocument, YearSynthesisReading } from '@/types';

/**
 * A avaliação contínua do Quadro Síntese, tal como ficou no final do ano.
 *
 * TUDO O QUE SE VÊ AQUI VEM DO DOCUMENTO CONGELADO. Unidades, domínios e alunos
 * são cópias literais; nada se lê do Quadro vivo nem se recalcula. Só leitura.
 */
const props = defineProps<{
    schoolClass: { ulid: string; label: string; subject: string };
    moment: AssessmentMomentSummary;
    synthesis: YearSynthesisDocument | null;
    integrityFailure: string | null;
}>();

const dateTimeFormatter = new Intl.DateTimeFormat('pt-PT', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
});

const formula = computed(() => {
    const units = props.synthesis?.units ?? [];

    if (units.length === 0) {
        return '';
    }

    return props.synthesis?.weights_declared
        ? `Média ponderada: ${units.map((unit) => `${unit.label} × ${percent(unit.weight_percent)}`).join(' + ')}.`
        : `Média entre ${units.map((unit) => unit.label).join(' e ')}.`;
});

function percent(value: string | null): string {
    return value === null ? '—' : `${String(Number(value)).replace('.', ',')}%`;
}

function reading(value: YearSynthesisReading): string {
    return value.value === null ? '—' : percent(value.value);
}

function domainReading(student: YearSynthesisDocument['students'][number], name: string): string {
    const found = student.domains.find((candidate) => candidate.name === name);

    return found === undefined ? '—' : reading(found);
}

function levelText(value: YearSynthesisReading): string {
    return value.level === null ? '' : `${value.level.code} — ${value.level.label}`;
}

function decisionText(value: YearSynthesisReading): string {
    const decision = value.decision;

    if (decision === null) {
        return '—';
    }

    return decision.level !== null ? decision.level.code : (decision.value ?? '—');
}

function unitCell(value: YearSynthesisReading, index: number): string {
    const unit = value.units[index];

    return unit === undefined || !unit.counted ? '—' : percent(unit.value);
}

const hasDomains = computed(() => (props.synthesis?.domains.length ?? 0) > 0);
</script>

<template>
    <Head :title="`Avaliação contínua — ${schoolClass.label}`" />

    <div class="space-y-4 p-4">
        <div>
            <Heading
                :title="`Avaliação contínua — ${moment.title}`"
                :description="`${schoolClass.label} · ${schoolClass.subject}`"
            />
            <Link
                :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico`"
                class="text-sm text-muted-foreground hover:underline"
            >
                ← Voltar ao histórico
            </Link>
        </div>

        <div class="rounded-lg border border-sky-300 bg-sky-50 px-4 py-3 text-sm text-sky-900" data-testid="synthesis-banner">
            <p class="font-medium">Quadro Síntese guardado — vista histórica, só de leitura.</p>
            <p class="mt-1">
                {{ moment.kind_label }} · versão {{ moment.version }} ·
                <strong data-testid="synthesis-status">{{ moment.status_label }}</strong>. Confirmado em
                {{ dateTimeFormatter.format(new Date(moment.confirmed_at)) }}. Alterações posteriores às notas ou às
                classificações não mudam nada nesta página.
            </p>
        </div>

        <div
            v-if="integrityFailure"
            class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900"
            data-testid="synthesis-integrity"
        >
            <p class="font-medium">Esta avaliação contínua não pôde ser mostrada.</p>
            <p class="mt-1">{{ integrityFailure }}</p>
        </div>

        <template v-else-if="synthesis">
            <p class="text-sm text-muted-foreground">{{ formula }}</p>

            <div class="overflow-x-auto rounded-lg border border-border">
                <table class="w-full min-w-max text-sm" data-testid="synthesis-table">
                    <thead class="bg-muted/40 text-left text-xs">
                        <tr>
                            <th class="px-3 py-2 font-medium">N.º</th>
                            <th class="px-3 py-2 font-medium">Aluno</th>
                            <th v-for="unit in synthesis.units" :key="unit.label" class="px-3 py-2 text-right font-medium">
                                {{ unit.label }}
                                <span class="block font-normal text-muted-foreground">peso {{ percent(unit.weight_percent) }}</span>
                            </th>
                            <th class="px-3 py-2 text-right font-medium">Avaliação contínua</th>
                            <th class="px-3 py-2 font-medium">Nível proposto</th>
                            <th class="px-3 py-2 font-medium">Decisão</th>
                            <th v-for="domain in synthesis.domains" :key="domain.name" class="px-3 py-2 text-right font-medium">
                                {{ domain.name }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="student in synthesis.students" :key="student.enrollment_id" class="border-t border-border">
                            <td class="px-3 py-2 text-muted-foreground">{{ student.class_number ?? '—' }}</td>
                            <td class="px-3 py-2 font-medium">{{ student.name }}</td>
                            <td v-for="(unit, index) in synthesis.units" :key="unit.label" class="px-3 py-2 text-right">
                                {{ unitCell(student, index) }}
                            </td>
                            <td class="px-3 py-2 text-right font-medium">{{ reading(student) }}</td>
                            <td class="px-3 py-2">{{ levelText(student) || '—' }}</td>
                            <td class="px-3 py-2">{{ decisionText(student) }}</td>
                            <td v-for="domain in synthesis.domains" :key="domain.name" class="px-3 py-2 text-right">
                                {{ domainReading(student, domain.name) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="hasDomains" class="text-xs text-muted-foreground">
                As colunas dos domínios mostram a avaliação contínua de cada domínio, pela mesma regra da global.
            </p>
        </template>
    </div>
</template>

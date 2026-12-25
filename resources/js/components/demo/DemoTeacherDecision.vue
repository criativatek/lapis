<script setup lang="ts">
import { computed } from 'vue';
import type { DemoScale, DemoSheet, DemoTeacherDecisionExample } from '@/lib/demo';
import { pct } from '@/lib/results';

/**
 * A proposta é do sistema; a decisão é do professor (§3.3).
 *
 * A proposta vem do snapshot (o motor real). A decisão é um FACTO FICTÍCIO do
 * cenário, só apresentado: não é gravada em lado nenhum, nem na pauta mostrada
 * nesta página, onde a coluna da classificação continua vazia.
 */
const props = defineProps<{
    example: DemoTeacherDecisionExample;
    sheet: DemoSheet;
    studentKeys: Record<string, string>;
    scale: DemoScale;
}>();

const student = computed(() => {
    if (props.example === null) {
        return null;
    }

    return props.sheet.students.find((row) => props.studentKeys[String(row.enrollment_id)] === props.example?.student) ?? null;
});

const decidedLabel = computed(() => props.scale.levels.find((level) => level.code === props.example?.decided_level_code)?.label ?? null);
</script>

<template>
    <section
        v-if="example && student"
        aria-labelledby="demo-decision-title"
        class="space-y-3 rounded-[10px] border border-border bg-card p-4"
        data-testid="demo-teacher-decision"
    >
        <h2 id="demo-decision-title" class="text-[17px] leading-6 font-semibold">A proposta e a decisão do professor</h2>
        <p class="text-sm">
            {{ student.class_number }}. {{ student.name }}
        </p>
        <dl class="grid gap-3 text-sm sm:grid-cols-2">
            <div class="rounded-md border border-dashed border-border p-3">
                <dt class="text-xs font-semibold text-muted-foreground">Proposta calculada pela aplicação</dt>
                <dd class="mt-1 italic" data-testid="demo-decision-proposal">
                    {{ student.overall.scale_level_code ?? '—' }} — {{ student.overall.scale_level_label ?? 'sem nível' }}
                    ({{ pct(student.overall.normalized_value) }})
                </dd>
            </div>
            <div class="rounded-md border border-border p-3">
                <dt class="text-xs font-semibold text-muted-foreground">Decisão do professor (exemplo fictício)</dt>
                <dd class="mt-1 font-medium" data-testid="demo-decision-decided">
                    {{ example.decided_level_code }} — {{ decidedLabel ?? '' }}
                </dd>
            </div>
        </dl>
        <p class="text-sm"><span class="font-medium">Fundamentação (exemplo):</span> {{ example.reason }}</p>
        <p class="text-xs text-muted-foreground">
            A aplicação propõe; quem decide é o professor. Este exemplo só é apresentado: na demonstração nenhuma
            decisão é gravada.
        </p>
    </section>
</template>

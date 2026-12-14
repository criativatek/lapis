<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { MeasureGoal } from '@/lib/curricularAdaptation';

/** Os objetivos individuais que uma medida serve — só os que o servidor deixou ler. */
defineProps<{ goals: MeasureGoal[] }>();
</script>

<template>
    <div v-if="goals.length > 0" class="text-sm" data-testid="measure-goals">
        <p class="text-xs font-medium text-muted-foreground">{{ goals.length === 1 ? 'Serve o objetivo' : 'Serve os objetivos' }}</p>
        <ul class="space-y-0.5">
            <li v-for="goal in goals" :key="goal.ulid" class="break-words">
                <Link
                    v-if="goal.href"
                    :href="goal.href"
                    class="inline-flex min-h-11 items-center text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-0"
                    >{{ goal.description }}</Link
                >
                <span v-else>{{ goal.description }}</span>
                <span class="text-xs text-muted-foreground"> · {{ goal.status_label }}</span>
            </li>
        </ul>
    </div>
</template>

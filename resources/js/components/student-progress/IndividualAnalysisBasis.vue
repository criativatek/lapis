<script setup lang="ts">
import type { IndividualEvidenceElement } from '@/lib/individualAnalysis';
import { shortDate } from '@/lib/individualAnalysis';

/**
 * The elements a conclusion or a suggestion rests on. One is named at once;
 * several are a single line that opens with one touch, and shows each with its
 * date (a `title` tooltip does not exist on a touch screen).
 *
 * Links open in another tab: a reading is not saved.
 */
defineProps<{ elements: IndividualEvidenceElement[] }>();

const LINK = 'inline-flex min-h-11 items-center underline underline-offset-2';
</script>

<template>
    <div v-if="elements.length === 1" class="text-xs text-muted-foreground" data-test="individual-analysis-basis">
        Com base em:
        <a :href="elements[0].url" target="_blank" rel="noopener" :class="LINK">
            {{ elements[0].title }} ({{ shortDate(elements[0].applied_on) }})
        </a>
    </div>
    <details v-else-if="elements.length > 1" class="text-xs text-muted-foreground" data-test="individual-analysis-basis">
        <summary class="min-h-11 cursor-pointer py-3">Com base em {{ elements.length }} elementos</summary>
        <div v-for="element in elements" :key="element.ulid">
            <a :href="element.url" target="_blank" rel="noopener" :class="LINK">
                {{ element.title }} ({{ shortDate(element.applied_on) }})
            </a>
        </div>
    </details>
</template>

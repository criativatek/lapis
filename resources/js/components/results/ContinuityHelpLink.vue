<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CircleHelp } from '@lucide/vue';
import { CONTINUITY_HELP_ARTICLE } from '@/lib/finalClassification';
import { show } from '@/routes/help';
</script>

<template>
    <Link
        :href="show(CONTINUITY_HELP_ARTICLE).url"
        class="inline-flex min-h-11 items-center gap-1 text-xs font-medium text-primary underline-offset-2 hover:underline sm:min-h-0 print:hidden"
        data-test="continuity-help"
    >
        <CircleHelp class="size-3.5" aria-hidden="true" />
        Como se passa de um semestre à classificação final
    </Link>
</template>

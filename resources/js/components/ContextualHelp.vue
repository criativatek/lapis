<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { CircleHelp } from '@lucide/vue';
import { show } from '@/routes/help';

/**
 * "Precisa de ajuda?" — up to a few Centro de Ajuda links relevant to the
 * page it sits on (A2, Onboarding & Help).
 *
 * THE ARTICLES ARE ALWAYS A PROP, NEVER FETCHED HERE. The containing page's
 * controller resolves them server-side, through `HelpCenter::forContext()`,
 * and passes them down as an ordinary Inertia prop — the same "the
 * controller decides, the component renders" split every other page in this
 * app already follows. This component makes no request of its own.
 *
 * RENDERS NOTHING when there are no articles — a page with no relevant help
 * content shows no empty "Precisa de ajuda?" box. Used deliberately on only
 * a few pages (assessment-profiles, instruments, roster-import preview and,
 * since E12, the new-class form and the class page);
 * elsewhere, a single one-line explainer belongs on the existing `help`
 * prop already established on `KpiCard.vue` (a native `title` tooltip), not
 * on a second mechanism.
 */

type Article = {
    id: string;
    title: string;
    summary: string;
};

withDefaults(defineProps<{ articles?: Article[] }>(), { articles: () => [] });
</script>

<template>
    <!-- Uma linha, sem caixa: a ajuda está à mão sem ocupar o lugar do trabalho. -->
    <div
        v-if="articles.length > 0"
        class="flex flex-wrap items-baseline gap-x-3"
    >
        <h2
            class="flex items-center gap-1.5 text-sm font-medium text-muted-foreground"
        >
            <CircleHelp aria-hidden="true" class="size-4" />
            Precisa de ajuda?
        </h2>
        <ul class="flex flex-wrap gap-x-4">
            <li v-for="article in articles.slice(0, 3)" :key="article.id">
                <Link
                    :href="show(article.id).url"
                    :title="article.summary"
                    class="inline-flex min-h-11 items-center text-sm font-medium text-primary underline-offset-2 hover:underline sm:min-h-0"
                >
                    {{ article.title }}
                </Link>
                <p class="sr-only">{{ article.summary }}</p>
            </li>
        </ul>
    </div>
</template>

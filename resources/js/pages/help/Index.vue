<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Search as SearchIcon } from '@lucide/vue';
import { computed, ref } from 'vue';
import HelpAssistantPanel from '@/components/ai/HelpAssistantPanel.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { search, show } from '@/routes/help';

type Article = {
    id: string;
    title: string;
    summary: string;
};

type Category = {
    category: string;
    articles: Article[];
};

type Reference = { id: string; title: string; url: string };

defineProps<{
    categories: Category[];
    // The assistant's state and its transient answer, both decided
    // server-side — see HelpController::assistantProps().
    ai: { available: boolean; reason: string | null };
    helpAnswer?: {
        question: string;
        text: string;
        references: Reference[];
        sufficient: boolean;
    } | null;
    helpAnswerError?: { message: string } | null;
}>();

const term = ref('');

function doSearch(): void {
    // Same "GET with a query param, server round-trip" shape
    // resources/js/pages/admin/Accounts.vue already uses for its own search
    // box — the article set is small enough that nothing more elaborate
    // (live filtering, debouncing) earns its cost here.
    router.get(search().url, { q: term.value });
}

// No contexto do ensino superior a ajuda é só os artigos: sem o assistente de IA (a IA não faz
// parte da experiência do superior). A escola não muda: sem a chave, `inHigherEducation` é falso.
const inHigherEducation = computed(
    () => usePage().props.higherEducation?.active === true,
);
</script>

<template>
    <Head title="Centro de Ajuda" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading
            title="Centro de Ajuda"
            description="Artigos sobre como utilizar o Lapispro."
        />

        <form class="flex items-center gap-2" @submit.prevent="doSearch">
            <div class="relative flex-1">
                <SearchIcon
                    aria-hidden="true"
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <input
                    v-model="term"
                    type="search"
                    aria-label="Pesquisar na ajuda"
                    placeholder="Pesquisar na ajuda…"
                    class="h-11 w-full rounded-md border border-input bg-transparent pr-3 pl-9 text-sm md:h-10"
                />
            </div>
            <button
                type="submit"
                class="h-11 shrink-0 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground hover:opacity-90 md:h-10"
            >
                Pesquisar
            </button>
        </form>

        <!-- Under the search box, above the articles: a question is what a
             teacher arrives with, and the article list is what they fall back
             to. Never a floating bubble, and nowhere but here. -->
        <HelpAssistantPanel
            v-if="!inHigherEducation"
            :ai="ai"
            :answer="helpAnswer"
            :error="helpAnswerError"
        />

        <EmptyState
            v-if="categories.length === 0"
            title="Ainda não há artigos de ajuda."
            description="Enquanto os artigos não estão disponíveis, a equipa do Lapispro responde pelo suporte."
            data-test="help-empty"
        >
            <template #action>
                <Button as-child variant="outline" class="min-h-11 md:min-h-9">
                    <Link href="/support/novo">Pedir ajuda ao suporte</Link>
                </Button>
            </template>
        </EmptyState>

        <div v-else class="space-y-8">
            <section
                v-for="group in categories"
                :key="group.category"
                class="space-y-3"
            >
                <h2
                    class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                >
                    {{ group.category }}
                </h2>
                <ul
                    class="divide-y divide-border rounded-lg border border-border"
                >
                    <li v-for="article in group.articles" :key="article.id">
                        <Link
                            :href="show(article.id).url"
                            class="block px-4 py-3 hover:bg-muted/40"
                        >
                            <p class="text-sm font-medium">
                                {{ article.title }}
                            </p>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                {{ article.summary }}
                            </p>
                        </Link>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>

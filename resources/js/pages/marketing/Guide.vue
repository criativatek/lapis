<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { GUIDES, guideFor } from '@/components/marketing/guides';
import type { TextSegment } from '@/components/marketing/guides';
import MarketingShell from '@/components/marketing/MarketingShell.vue';

const props = defineProps<{
    slug: string;
    seoTitle: string;
    contactEmail: string | null;
}>();

const guide = computed(() => guideFor(props.slug));
const otherGuides = computed(() =>
    GUIDES.filter((candidate) => candidate.slug !== props.slug),
);

function segmentKey(segment: TextSegment, index: number): string {
    return `${segment.text}-${index}`;
}
</script>

<template>
    <Head :title="seoTitle" />

    <MarketingShell :contact-email="contactEmail">
        <article class="overflow-hidden px-4 py-14 sm:px-6 sm:py-20">
            <div class="mx-auto w-full max-w-[70ch]">
                <nav
                    aria-label="Breadcrumb"
                    class="flex min-w-0 items-center gap-2 text-sm text-muted-foreground"
                >
                    <Link
                        href="/recursos"
                        class="shrink-0 rounded underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        Recursos
                    </Link>
                    <span aria-hidden="true">›</span>
                    <span class="min-w-0 truncate">{{ guide.h1 }}</span>
                </nav>

                <header class="mt-6 border-b border-slate-200 pb-10">
                    <h1
                        class="text-4xl leading-tight font-semibold tracking-tight text-balance sm:text-5xl"
                    >
                        {{ guide.h1 }}
                    </h1>
                    <p
                        class="mt-5 text-lg leading-relaxed text-muted-foreground sm:text-xl"
                    >
                        {{ guide.lead }}
                    </p>
                    <p class="mt-5 text-sm text-muted-foreground">
                        Revisto a 16 de dezembro de 2026
                    </p>
                </header>

                <section
                    v-for="section in guide.sections"
                    :key="section.heading"
                    class="mt-10"
                    :class="
                        section.lapispro
                            ? 'rounded-2xl border border-blue-100 bg-blue-50/60 p-6 sm:p-8'
                            : undefined
                    "
                >
                    <h2 class="text-2xl font-semibold tracking-tight">
                        {{ section.heading }}
                    </h2>

                    <template
                        v-for="(block, blockIndex) in section.blocks"
                        :key="`${section.heading}-${blockIndex}`"
                    >
                        <p
                            v-if="block.type === 'paragraph'"
                            class="mt-4 leading-7 text-slate-700"
                        >
                            <template
                                v-for="(segment, segmentIndex) in block.content"
                                :key="segmentKey(segment, segmentIndex)"
                            >
                                <Link
                                    v-if="segment.href"
                                    :href="segment.href"
                                    class="font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    {{ segment.text }}
                                </Link>
                                <strong v-else-if="segment.strong">{{
                                    segment.text
                                }}</strong>
                                <template v-else>{{ segment.text }}</template>
                            </template>
                        </p>

                        <ul
                            v-else-if="block.type === 'list'"
                            class="mt-4 list-disc space-y-3 pl-6 leading-7 text-slate-700"
                        >
                            <li
                                v-for="(item, itemIndex) in block.items"
                                :key="itemIndex"
                            >
                                <template
                                    v-for="(segment, segmentIndex) in item"
                                    :key="segmentKey(segment, segmentIndex)"
                                >
                                    <Link
                                        v-if="segment.href"
                                        :href="segment.href"
                                        class="font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        {{ segment.text }}
                                    </Link>
                                    <strong v-else-if="segment.strong">{{
                                        segment.text
                                    }}</strong>
                                    <template v-else>{{
                                        segment.text
                                    }}</template>
                                </template>
                            </li>
                        </ul>

                        <div
                            v-else-if="block.type === 'table'"
                            class="mt-5 max-w-full overflow-x-auto rounded-xl border border-slate-200"
                        >
                            <table
                                class="w-full min-w-max border-collapse text-left text-sm"
                            >
                                <thead class="bg-slate-50">
                                    <tr>
                                        <th
                                            v-for="header in block.headers"
                                            :key="header"
                                            scope="col"
                                            class="border-b border-slate-200 px-4 py-3 font-semibold whitespace-nowrap"
                                        >
                                            {{ header }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="(row, rowIndex) in block.rows"
                                        :key="rowIndex"
                                        class="border-b border-slate-100 last:border-b-0"
                                    >
                                        <td
                                            v-for="(cell, cellIndex) in row"
                                            :key="cellIndex"
                                            class="px-4 py-3 align-top"
                                        >
                                            {{ cell }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <p
                            v-else
                            class="mt-5 overflow-x-auto rounded-xl bg-slate-100 px-5 py-4 font-medium whitespace-nowrap text-slate-800"
                        >
                            <template
                                v-for="(segment, segmentIndex) in block.content"
                                :key="segmentKey(segment, segmentIndex)"
                            >
                                <strong v-if="segment.strong">{{
                                    segment.text
                                }}</strong>
                                <template v-else>{{ segment.text }}</template>
                            </template>
                        </p>
                    </template>
                </section>

                <aside class="mt-14 border-t border-slate-200 pt-8">
                    <h2 class="text-xl font-semibold tracking-tight">
                        Outros guias
                    </h2>
                    <ul class="mt-4 space-y-3">
                        <li
                            v-for="otherGuide in otherGuides"
                            :key="otherGuide.slug"
                        >
                            <Link
                                :href="`/recursos/${otherGuide.slug}`"
                                class="font-medium text-blue-700 underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                {{ otherGuide.h1 }}
                            </Link>
                        </li>
                    </ul>
                </aside>
            </div>
        </article>
    </MarketingShell>
</template>

<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import type { NextUp } from '@/lib/nextUp';

defineProps<{ next: NextUp }>();
defineEmits<{ showPending: [] }>();
</script>

<template>
    <section class="rounded-2xl border border-border bg-card p-4 sm:p-5" aria-labelledby="next-up-heading" data-testid="next-up">
        <h2 id="next-up-heading" class="text-base font-semibold">A seguir</h2>

        <div class="mt-2 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
            <div class="min-w-0" data-testid="next-up-main">
                <p class="text-xs text-muted-foreground">{{ next.main.origin }}</p>
                <p class="font-medium break-words">{{ next.main.title }}</p>
                <p v-if="next.main.detail" class="text-sm text-muted-foreground">{{ next.main.detail }}</p>
            </div>
            <Button as-child class="min-h-11 shrink-0">
                <Link :href="next.main.href" data-testid="next-up-action">{{ next.main.action }}<ArrowRight class="size-4" aria-hidden="true" /></Link>
            </Button>
        </div>

        <div v-if="next.later.length > 0 || next.remaining > 0" class="mt-3 border-t border-border pt-2">
            <template v-if="next.later.length > 0">
                <p class="text-xs text-muted-foreground">Depois</p>
                <ul>
                    <li v-for="entry in next.later" :key="entry.key">
                        <Link
                            :href="entry.href"
                            class="group flex min-h-11 flex-wrap items-center justify-between gap-x-4 rounded-md text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            data-testid="next-up-later"
                        >
                            <span class="min-w-0 break-words">{{ entry.title }}</span>
                            <span class="shrink-0 font-medium text-primary group-hover:underline">{{ entry.action }}</span>
                        </Link>
                    </li>
                </ul>
            </template>
            <button
                v-if="next.remaining > 0"
                type="button"
                class="inline-flex min-h-11 items-center rounded-md text-sm text-muted-foreground hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                data-testid="next-up-remaining"
                @click="$emit('showPending')"
            >
                Ver restantes ({{ next.remaining }})
            </button>
        </div>
    </section>
</template>

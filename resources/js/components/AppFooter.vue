<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';

const version = usePage().props.appVersion;
</script>

<template>
    <footer class="flex items-center justify-between border-t border-border px-4 py-3 text-xs text-muted-foreground">
        <span>Lapispro v{{ version }}</span>
        <Link href="/novidades" class="relative hover:underline after:absolute after:-inset-x-2 after:-inset-y-2" data-test="footer-whats-new">Novidades</Link>
    </footer>
</template>

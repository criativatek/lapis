<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';
import AuthSimpleLayout from '@/layouts/auth/AuthSimpleLayout.vue';
import { consumeRedraw } from '@/lib/historyRestoration';

defineOptions({ layout: AuthSimpleLayout });

defineProps<{
    /** Why the student was brought back here (an old link, a session that ended). */
    notice?: string | null;
}>();

const form = useForm({ code: '' });

/**
 * `replace`: the code came in the address, so that history entry must go — Inertia writes the
 * «#» back into it, and «Atrás» would walk straight into the form again.
 */
function submit(replace = false): void {
    // «Atrás» até aqui (ou uma segunda ligação colada, que só muda o «#») não
    // conta contra o formulário que o servidor vai agora entregar.
    consumeRedraw();
    form.post('/auto', { replace });
}

/**
 * The QR and the personal link carry the code after the «#», which never reaches a server log.
 * The page's own head script (app.blade.php) has already taken it off the address bar and left
 * it in `window.__selfAssessmentCode`; a second link pasted on a page already open only changes
 * the hash, and is read and cleared here.
 */
function useCodeFromAddress(): void {
    const code = window.__selfAssessmentCode ?? window.location.hash.slice(1);

    delete window.__selfAssessmentCode;

    if (code === '') {
        return;
    }

    window.history.replaceState(window.history.state, '', window.location.pathname);
    form.code = code;
    submit(true);
}

onMounted(() => {
    useCodeFromAddress();
    // A second link pasted on a computer already showing this page only changes the hash.
    window.addEventListener('hashchange', useCodeFromAddress);
});
onBeforeUnmount(() => window.removeEventListener('hashchange', useCodeFromAddress));
</script>

<template>
    <Head title="Autoavaliação" />

    <div class="w-full space-y-4">
        <div class="space-y-1 text-center">
            <h1 class="text-xl font-medium">Autoavaliação</h1>
            <p class="text-sm text-muted-foreground">Escreve o código do teu cartão.</p>
        </div>

        <p v-if="notice" role="status" class="rounded-md border border-border bg-muted/30 px-3 py-2 text-sm" data-test="notice">{{ notice }}</p>

        <form class="space-y-3" @submit.prevent="submit()">
            <label for="code" class="sr-only">Código do cartão</label>
            <input
                id="code"
                v-model="form.code"
                name="code"
                type="text"
                maxlength="20"
                placeholder="XXXX-XXXX"
                autocomplete="off"
                autocapitalize="characters"
                spellcheck="false"
                required
                class="min-h-12 w-full rounded-md border border-border bg-background px-3 text-center font-mono text-xl tracking-widest uppercase"
                :aria-invalid="form.errors.code ? 'true' : undefined"
                :aria-describedby="form.errors.code ? 'code-error' : undefined"
            />
            <p v-if="form.errors.code" id="code-error" role="alert" class="text-sm text-destructive">{{ form.errors.code }}</p>
            <button
                type="submit"
                class="min-h-11 w-full rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:opacity-90 disabled:opacity-50"
                :disabled="form.processing"
            >
                Entrar
            </button>
        </form>
    </div>
</template>

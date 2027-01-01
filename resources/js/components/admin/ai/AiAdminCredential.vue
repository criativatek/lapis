<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';

export type AiAdministration = {
    credential_set: boolean;
    credential_hint: string | null;
    credential_set_at: string | null;
    unavailable_reason: string | null;
    can_test: boolean;
};

const props = defineProps<{ administration: AiAdministration }>();

// The same field name as the other credential, which is never flashed back.
const form = useForm({ ai_credential: '' });
const replacing = ref(!props.administration.credential_set);

const reasons: Record<string, string> = {
    off: 'A IA está desativada nesta instalação.',
    credential_missing:
        'Indisponível: falta uma chave própria para o fornecedor em vigor. Nada é enviado com a de produção.',
    model_missing: 'Falta indicar o modelo.',
    fake_in_production: 'O fornecedor simulado não pode ser usado em produção.',
    provider_not_approved: 'O fornecedor em vigor não está aprovado.',
    provider_not_listed:
        'O fornecedor em vigor ainda não consta da lista de subcontratantes em vigor.',
};

const state = computed(() =>
    props.administration.unavailable_reason === null
        ? 'Disponível para as contas de administração.'
        : (reasons[props.administration.unavailable_reason] ?? 'Indisponível.'),
);

const label = computed(() => {
    if (!props.administration.credential_set) {
        return 'Não configurada no backoffice';
    }

    return props.administration.credential_hint
        ? `Configurada (••••${props.administration.credential_hint})`
        : 'Configurada';
});

function save(): void {
    form.post('/admin/ai/admin-credential', {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('ai_credential');
            replacing.value = false;
        },
    });
}

function remove(): void {
    router.delete('/admin/ai/admin-credential', { preserveScroll: true });
}

function test(): void {
    router.post('/admin/ai/admin-test', {}, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-3 rounded-lg border border-border p-4">
        <div>
            <h2 class="text-sm font-medium">Credencial de administração</h2>
            <p class="mt-1 text-xs text-muted-foreground">
                Workspace separado, usado apenas pelas contas excecionadas.
                Guardada cifrada no servidor e nunca devolvida a este ecrã.
            </p>
        </div>

        <div class="rounded-md bg-muted/40 px-3 py-2 text-sm">
            <span data-test="admin-credential-state">{{ label }}</span>
        </div>
        <p class="text-sm" data-test="admin-engine-state">{{ state }}</p>

        <div v-if="!replacing" class="flex flex-wrap gap-2">
            <Button variant="outline" type="button" @click="replacing = true">
                Substituir credencial de administração
            </Button>
            <Button variant="destructive-soft" type="button" @click="remove">
                Remover credencial de administração
            </Button>
        </div>

        <form v-else class="space-y-2" @submit.prevent="save">
            <label class="text-sm">
                <span class="mb-1 block font-medium">
                    Nova credencial de administração
                </span>
                <input
                    v-model="form.ai_credential"
                    type="password"
                    autocomplete="off"
                    spellcheck="false"
                    class="w-full rounded-md border border-border bg-background px-3 py-2 font-mono"
                />
                <span
                    v-if="form.errors.ai_credential"
                    class="mt-1 block text-xs text-red-600"
                >
                    {{ form.errors.ai_credential }}
                </span>
            </label>
            <div class="flex gap-2">
                <Button type="submit" :disabled="form.processing">
                    Guardar credencial de administração
                </Button>
                <Button
                    v-if="administration.credential_set"
                    variant="outline"
                    type="button"
                    @click="replacing = false"
                >
                    Cancelar
                </Button>
            </div>
        </form>

        <Button
            v-if="administration.can_test"
            variant="outline"
            type="button"
            @click="test"
        >
            Testar credencial de administração
        </Button>
    </div>
</template>

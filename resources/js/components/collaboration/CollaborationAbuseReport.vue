<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

/**
 * «Denunciar utilização abusiva» de um convite ou de um pedido direto (0.259.0). Abre um pedido
 * de suporte com o tipo e uma referência do convite ou do pedido — NUNCA o seu conteúdo. O
 * comentário é opcional e é de quem denuncia; a página pede-lhe que não copie o conteúdo nem
 * dados de alunos. Depois de enviar, a pessoa segue para o pedido de suporte criado.
 */
const props = defineProps<{
    endpoint: string;
    subject: 'invitation' | 'request' | 'material';
}>();

const open = ref(false);
const form = useForm({ note: '' });

function submit(): void {
    form.post(props.endpoint, {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            form.reset();
        },
    });
}
</script>

<template>
    <div class="space-y-2" data-testid="abuse-report">
        <Button
            v-if="!open"
            type="button"
            variant="ghost"
            class="min-h-11 text-muted-foreground"
            data-testid="abuse-report-open"
            @click="open = true"
            >Denunciar utilização abusiva</Button
        >
        <form
            v-else
            class="space-y-2 rounded-md border border-border p-3"
            data-testid="abuse-report-form"
            @submit.prevent="submit"
        >
            <p class="text-sm">
                A denúncia chega ao suporte do Lapispro como um pedido de
                suporte, com uma referência
                {{
                    subject === 'invitation' ? 'deste convite' : subject === 'material' ? 'deste material' : 'deste pedido'
                }}
                — nunca o seu conteúdo. Pode acompanhá-la em «Suporte».
            </p>
            <div class="grid gap-1">
                <Label for="abuse-report-note"
                    >O que aconteceu (opcional)</Label
                >
                <textarea
                    id="abuse-report-note"
                    v-model="form.note"
                    rows="3"
                    maxlength="2000"
                    class="rounded-md border border-border bg-transparent px-3 py-2 text-sm"
                    data-testid="abuse-report-note"
                />
                <p class="text-xs text-muted-foreground">
                    Não copie o conteúdo
                    {{ subject === 'invitation' ? 'do convite' : subject === 'material' ? 'do material' : 'do pedido' }}
                    nem dados de alunos: o suporte não precisa deles para
                    analisar a denúncia.
                </p>
                <InputError :message="form.errors.note" />
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    variant="destructive"
                    class="min-h-11"
                    :disabled="form.processing"
                    data-testid="abuse-report-submit"
                    >Enviar a denúncia</Button
                >
                <Button
                    type="button"
                    variant="ghost"
                    class="min-h-11"
                    @click="open = false"
                    >Cancelar</Button
                >
            </div>
        </form>
    </div>
</template>

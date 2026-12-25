<script setup lang="ts">
import { ClipboardPaste } from '@lucide/vue';
import { Button } from '@/components/ui/button';

/**
 * O AVISO DE QUE HÁ UMA ATIVIDADE COPIADA (0.276.0): enquanto existir, as horas livres da grelha dizem
 * «colar aqui». Sai com «Cancelar» ou com Esc. `role="status"` para o leitor de ecrã o anunciar.
 */
defineProps<{ title: string }>();

defineEmits<{ cancel: [] }>();
</script>

<template>
    <div
        class="flex flex-wrap items-center gap-2 rounded-md border border-primary/40 bg-primary/5 p-2 text-sm print:hidden"
        role="status"
        data-testid="paste-bar"
    >
        <ClipboardPaste class="size-4 shrink-0 text-primary" aria-hidden="true" />
        <p class="min-w-0 flex-1">
            A copiar <strong class="font-medium">«{{ title }}»</strong>. Escolha uma hora livre para <strong class="font-medium">colar aqui</strong>.
        </p>
        <Button type="button" variant="outline" size="sm" class="min-h-11 sm:min-h-8" @click="$emit('cancel')">Cancelar (Esc)</Button>
    </div>
</template>

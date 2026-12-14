<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

/**
 * CONSULTAR um bloco que não se edita aqui: uma aula, o apoio de um colega, uma atividade externa.
 * Mostra o que a grelha já tinha — nenhum dado novo — e diz onde se muda. As ações vêm da página.
 */
export type ConsultedEntry = {
    title: string;
    /** «Terça-feira, 13/10, 10:00–10:50». */
    when: string;
    detail?: string | null;
    note?: string | null;
};

defineProps<{ entry: ConsultedEntry | null }>();

const emit = defineEmits<{ close: [] }>();
</script>

<template>
    <Dialog :open="entry !== null" @update:open="(open) => !open && emit('close')">
        <DialogContent v-if="entry !== null" class="max-w-md" data-testid="week-entry-dialog">
            <DialogHeader>
                <DialogTitle>{{ entry.title }}</DialogTitle>
                <DialogDescription>{{ entry.when }}</DialogDescription>
            </DialogHeader>
            <div class="space-y-2 text-sm">
                <p v-if="entry.detail" class="wrap-anywhere">{{ entry.detail }}</p>
                <p v-if="entry.note" class="text-muted-foreground">{{ entry.note }}</p>
            </div>
            <DialogFooter class="gap-2">
                <slot name="actions" />
                <Button type="button" variant="secondary" class="min-h-11" @click="emit('close')">Fechar</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

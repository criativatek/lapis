<script setup lang="ts">
import { EllipsisVertical } from '@lucide/vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { TimetableActivity } from './types';

/**
 * O MENU DE UMA ATIVIDADE NA GRELHA (0.276.0): as alternativas ao arrastar que funcionam no telemóvel e
 * por teclado. «Mover…» e «Copiar para…» abrem um pequeno diálogo de dia e hora; «Copiar» põe a atividade
 * na «área de transferência» e as horas livres passam a «Colar aqui»; «Duplicar…» abre o formulário de
 * criação já preenchido. SÓ APRESENTAÇÃO: quem a mostra decide se há permissão (o servidor recusa na mesma).
 */
defineProps<{ activity: TimetableActivity }>();

defineEmits<{ move: []; 'copy-to': []; copy: []; duplicate: [] }>();
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <button
                type="button"
                class="inline-flex size-9 items-center justify-center rounded-md text-muted-foreground transition-colors outline-none hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                :aria-label="`Ações de ${activity.title}`"
                data-testid="activity-actions"
            >
                <EllipsisVertical class="size-4" aria-hidden="true" />
            </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" :side-offset="4" class="min-w-48">
            <DropdownMenuItem class="min-h-11 sm:min-h-8" data-action="move" @select="$emit('move')">Mover…</DropdownMenuItem>
            <DropdownMenuItem class="min-h-11 sm:min-h-8" data-action="copy" @select="$emit('copy')">Copiar</DropdownMenuItem>
            <DropdownMenuItem class="min-h-11 sm:min-h-8" data-action="copy-to" @select="$emit('copy-to')">Copiar para…</DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem class="min-h-11 sm:min-h-8" data-action="duplicate" @select="$emit('duplicate')">Duplicar…</DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>

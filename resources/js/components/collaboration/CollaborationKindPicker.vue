<script setup lang="ts">
import { Info } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { KindOption } from '@/lib/collaborationRequests';

/**
 * O tipo de um pedido de colaboração (0.303.0): as categorias atuais em duas colunas (uma no
 * telemóvel), com a designação a negrito e, em cada uma, um ícone de informação com a nota
 * explicativa — por passagem do rato, por foco de teclado e por toque (o botão alterna-a). A
 * nota também está ligada ao rádio por `aria-describedby`. Abaixo, só a nota da categoria
 * escolhida. Com «Outros» pede a especificação (obrigatória, até 120 caracteres).
 *
 * Os tooltips da reka-ui não abrem com toque; por isso a nota é controlada aqui.
 */
const props = withDefaults(
    defineProps<{
        kinds: KindOption[];
        /** Prefixo dos ids, para haver mais do que um seletor na mesma página. */
        idPrefix?: string;
        kindError?: string;
        otherError?: string;
    }>(),
    { idPrefix: 'kind', kindError: undefined, otherError: undefined },
);

const kind = defineModel<string>({ default: '' });
const other = defineModel<string>('other', { default: '' });

/** A nota aberta (por rato, foco ou toque), uma de cada vez. */
const hovered = ref<string | null>(null);
const focused = ref<string | null>(null);
const pinned = ref<string | null>(null);

const selected = computed(() => props.kinds.find((option) => option.value === kind.value) ?? null);
const isOther = computed(() => kind.value === 'other');

function isOpen(value: string): boolean {
    return hovered.value === value || focused.value === value || pinned.value === value;
}

function toggle(value: string): void {
    pinned.value = pinned.value === value ? null : value;
}

function close(): void {
    pinned.value = null;
    hovered.value = null;
}

function choose(value: string): void {
    kind.value = value;

    if (value !== 'other') {
        other.value = '';
    }
}
</script>

<template>
    <fieldset class="space-y-2" data-testid="kind-picker">
        <legend class="text-sm font-medium">Tipo de pedido</legend>
        <div class="grid gap-2 sm:grid-cols-2">
            <div
                v-for="option in kinds"
                :key="option.value"
                class="relative flex min-h-11 items-center gap-1 rounded-md border border-border has-[:checked]:border-primary has-[:checked]:bg-primary/5"
                data-testid="kind-option"
            >
                <label class="flex min-h-11 flex-1 items-center gap-3 px-3 py-2 text-sm">
                    <input
                        type="radio"
                        :name="`${idPrefix}-radio`"
                        :value="option.value"
                        :checked="kind === option.value"
                        :aria-describedby="option.note ? `${idPrefix}-note-${option.value}` : undefined"
                        class="size-5 shrink-0"
                        required
                        @change="choose(option.value)"
                    />
                    <span class="font-semibold" data-testid="kind-label">{{ option.label }}</span>
                </label>
                <template v-if="option.note">
                    <!-- A nota para leitores de ecrã (sempre no DOM, ligada ao rádio). -->
                    <span :id="`${idPrefix}-note-${option.value}`" class="sr-only">{{ option.note }}</span>
                    <button
                        type="button"
                        class="mr-1 inline-flex size-8 shrink-0 items-center justify-center rounded-md text-muted-foreground hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                        :aria-label="`Sobre «${option.label}»`"
                        :aria-expanded="isOpen(option.value)"
                        data-testid="kind-info"
                        @click="toggle(option.value)"
                        @mouseenter="hovered = option.value"
                        @mouseleave="hovered = null"
                        @focus="focused = option.value"
                        @blur="focused = null"
                        @keydown.esc="close"
                    >
                        <Info class="size-4" aria-hidden="true" />
                    </button>
                    <span
                        v-show="isOpen(option.value)"
                        class="absolute top-full right-0 left-0 z-20 mt-1 rounded-md bg-foreground px-3 py-2 text-xs text-background shadow-md"
                        aria-hidden="true"
                        data-testid="kind-popover"
                    >
                        {{ option.note }}
                    </span>
                </template>
            </div>
        </div>
        <!-- Uma só região viva, sempre no DOM: trocar o elemento impediria o anúncio. -->
        <p :class="selected?.note ? 'text-sm text-muted-foreground' : 'sr-only'" aria-live="polite" data-testid="kind-note">{{ selected?.note ?? '' }}</p>
        <InputError :message="kindError" />

        <div v-if="isOther" class="grid gap-2" data-testid="kind-other-field">
            <Label :for="`${idPrefix}-other`">Especifique o tipo de pedido</Label>
            <Input :id="`${idPrefix}-other`" v-model="other" maxlength="120" required class="h-11" :aria-describedby="`${idPrefix}-other-help`" data-testid="kind-other" />
            <p :id="`${idPrefix}-other-help`" class="text-xs text-muted-foreground" data-testid="kind-other-help">Em poucas palavras, o tipo de pedido (por exemplo: «Transição de ciclo»). O que pretende escreve-se em «Finalidade».</p>
            <InputError :message="otherError" />
        </div>
    </fieldset>
</template>

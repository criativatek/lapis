<script setup lang="ts">
/**
 * Com um exemplo predefinido escolhido e um recálculo livre ativo, a página
 * diz, à vista, que o exemplo deixou de estar aplicado: o recálculo parte
 * sempre do exemplo original. Sem isto a pauta voltava ao original sem aviso,
 * com o botão do exemplo ainda marcado.
 */
defineProps<{
    title: string;
}>();
</script>

<template>
    <p
        role="status"
        class="rounded-[10px] border border-border bg-card px-4 py-3 text-sm"
        data-testid="demo-variation-left"
    >
        O exemplo «{{ title }}» deixou de estar aplicado: as alterações
        experimentadas partem sempre do exemplo original. Para o voltar a ver,
        use «Repor o exemplo».
    </p>
</template>

<script setup lang="ts">
/**
 * Uma Pauta exportada para o Inovar cuja folha Excel já não existe (o ficheiro
 * não faz parte do backup). Não se refaz: a grelha do Inovar depende da grelha
 * da escola, da correspondência das linhas e das escolhas do professor, e
 * gerá-la agora com os resultados de hoje não seria a daquele momento.
 */
</script>

<template>
    <p
        class="max-w-prose rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground"
        data-test="inovar-file-unavailable"
    >
        Exportada para o Inovar. A folha Excel gerada na altura não está disponível (não é incluída no backup). Os
        resultados guardados continuam consultáveis e podem ser exportados em Excel do Lapispro.
    </p>
</template>

<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import TeachingLevelChoice from '@/components/teaching-levels/TeachingLevelChoice.vue';
import { Button } from '@/components/ui/button';
import type { TeachingLevels } from '@/types/navigation';

/** «Níveis em que leciono» nas Configurações: guardar nunca transforma nem esconde dados. */
const props = defineProps<{
    preference: TeachingLevels | null;
    /** Acesso técnico: vê-se a preferência, não se altera. */
    readOnly?: boolean;
    /** O que esta conta pode fazer quanto ao superior (só com a chave ligada). */
    higherAccess?:
        'active' | 'available' | 'institution' | 'unavailable' | 'ended';
}>();

const form = useForm<{ teaching_levels: TeachingLevels | null }>({
    teaching_levels: props.preference,
});

watch(
    () => props.preference,
    (preference) => {
        form.teaching_levels = preference;
    },
);

function save(): void {
    form.put('/settings/education-levels', { preserveScroll: true });
}
</script>

<template>
    <form class="space-y-3" @submit.prevent="save">
        <p v-if="readOnly" role="note" class="text-sm text-muted-foreground">
            Acesso técnico: esta escolha é do próprio e só pode ser consultada.
        </p>
        <TeachingLevelChoice
            v-model="form.teaching_levels"
            legend="Níveis em que leciono"
            :error="form.errors.teaching_levels"
            :disabled="readOnly"
        />
        <p class="text-sm text-muted-foreground">
            Orienta a entrada e o menu. Mudar esta escolha não apaga, não
            transforma nem esconde dados.
        </p>
        <Button
            type="submit"
            class="min-h-11"
            :disabled="
                readOnly || form.processing || form.teaching_levels === null
            "
            data-test="save-teaching-levels"
            >Guardar</Button
        >
    </form>

    <template v-if="preference === 'higher' || preference === 'both'">
        <div
            v-if="higherAccess === 'available'"
            class="space-y-2 rounded-xl border border-border p-4"
            data-test="higher-activate-card"
        >
            <p class="text-sm font-medium">
                O ensino superior ainda não está ativo nesta conta
            </p>
            <p class="text-sm text-muted-foreground">
                Está em fase experimental e é gratuito durante a experimentação.
            </p>
            <Button class="min-h-11" as-child>
                <Link href="/ensino-superior/ativar">Ler e ativar</Link>
            </Button>
        </div>
        <p
            v-else-if="higherAccess === 'institution'"
            class="text-sm text-muted-foreground"
            data-test="higher-institution"
        >
            Nesta instituição, o acesso ao ensino superior depende da
            administração.
        </p>
        <p
            v-else-if="higherAccess === 'ended'"
            class="text-sm text-muted-foreground"
            data-test="higher-ended"
        >
            O período de experimentação do ensino superior terminou. Os seus
            dados mantêm-se e pode exportá-los em Configurações › Perfil,
            «Exportar os meus dados».
        </p>
        <p
            v-else-if="higherAccess === 'unavailable'"
            class="text-sm text-muted-foreground"
            data-test="higher-unavailable"
        >
            A ativação do ensino superior não está disponível nesta conta. Pode
            pedir ajuda em «Suporte».
        </p>
    </template>
</template>

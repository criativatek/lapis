<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import TeachingLevelChoice from '@/components/teaching-levels/TeachingLevelChoice.vue';
import { Button } from '@/components/ui/button';
import type { TeachingLevels } from '@/types/navigation';

/** «Níveis em que leciono» nas Configurações: guardar nunca transforma nem esconde dados. */
const props = defineProps<{
    preference: TeachingLevels | null;
    /** Acesso técnico: vê-se a preferência, não se altera. */
    readOnly?: boolean;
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
</template>

<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

/**
 * «Permitir que outros professores me encontrem pelo nome» (secção 16). Desligada por omissão. Ao
 * ligá-la, a página diz exatamente o que os outros veem e mostra-o tal como aparece.
 */
const props = defineProps<{
    name: string;
    findable: boolean;
    professionalInfo: string | null;
    professionalInfoMax: number;
    acceptsInvitations: boolean;
}>();

const id = useId();
const form = useForm({
    findable_by_name: props.findable,
    professional_info: props.professionalInfo ?? '',
});

const shownInfo = computed(() =>
    form.professional_info.replace(/\s+/g, ' ').trim(),
);

function save(): void {
    form.post('/colaboracao/colegas/pesquisa/preferencia', {
        preserveScroll: true,
    });
}
</script>

<template>
    <section
        id="encontrar-me"
        class="scroll-mt-4 space-y-2 rounded-lg border border-border p-3"
        data-testid="discovery"
    >
        <h2 class="text-sm font-medium">Ser encontrado pelo nome</h2>
        <form class="space-y-3" @submit.prevent="save">
            <label class="flex min-h-11 items-center gap-3 text-sm">
                <input
                    v-model="form.findable_by_name"
                    type="checkbox"
                    class="size-5 shrink-0"
                    :aria-describedby="`${id}-what`"
                    data-testid="discovery-findable"
                />
                Permitir que outros professores me encontrem pelo nome.
            </label>
            <p :id="`${id}-what`" class="text-xs text-muted-foreground">
                Quem tem conta no Lapispro e procura pelo seu nome, para o
                convidar, vê só o nome da sua conta e a informação profissional
                que escrever. Nunca vê o seu email, contactos, turmas ou alunos.
                Cada convite continua a depender de o aceitar, e pode desligar
                quando quiser.
            </p>
            <InputError :message="form.errors.findable_by_name" />
            <template v-if="form.findable_by_name">
                <div class="grid gap-1">
                    <Label :for="`${id}-info`"
                        >Informação profissional (opcional)</Label
                    >
                    <input
                        :id="`${id}-info`"
                        v-model="form.professional_info"
                        type="text"
                        :maxlength="professionalInfoMax"
                        autocomplete="off"
                        placeholder="Português, 3.º ciclo"
                        :aria-describedby="`${id}-info-help`"
                        class="h-11 w-full rounded-md border border-border bg-transparent px-3 text-sm"
                        data-testid="discovery-info"
                    />
                    <p
                        :id="`${id}-info-help`"
                        class="text-xs text-muted-foreground"
                    >
                        Ajuda a distingui-lo de quem tem um nome igual. Sem
                        emails, ligações ou telefones.
                    </p>
                    <InputError :message="form.errors.professional_info" />
                </div>
                <div class="space-y-1">
                    <p class="text-xs text-muted-foreground">
                        O que os outros professores veem:
                    </p>
                    <p
                        class="rounded-md border border-dashed border-border p-3 text-sm break-words"
                        data-testid="discovery-preview"
                    >
                        <span class="font-medium">{{ name }}</span>
                        <span
                            v-if="shownInfo"
                            class="block text-muted-foreground"
                            >{{ shownInfo }}</span
                        >
                    </p>
                </div>
                <p
                    v-if="!acceptsInvitations"
                    class="text-xs text-amber-900 dark:text-amber-200"
                    data-testid="discovery-needs-invitations"
                >
                    Não recebe convites de colaboração, por isso ainda não
                    aparece na pesquisa. Ligue «Receber convites de colaboração»
                    nas preferências.
                </p>
            </template>
            <Button
                type="submit"
                variant="outline"
                class="min-h-11"
                :disabled="form.processing"
                data-testid="discovery-submit"
                >Guardar</Button
            >
        </form>
    </section>
</template>

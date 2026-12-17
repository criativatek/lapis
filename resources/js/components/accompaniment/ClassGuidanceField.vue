<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';

/**
 * «O que fazer na aula com este aluno»: o ÚNICO texto livre que quem acompanha escreve para os
 * professores das turmas do aluno (`accompaniments.shared_note`, cifrado; nunca vai para a IA).
 * De natureza exclusivamente pedagógica: não recebe diagnósticos nem informação clínica, e não
 * repete o perfil pedagógico, as medidas nem os objetivos partilhados. Um só componente, para
 * que a criação e a edição digam o mesmo.
 */
defineProps<{ error?: string; rows?: number }>();

const model = defineModel<string>({ required: true });
</script>

<template>
    <div class="grid gap-2">
        <Label for="shared-note">O que fazer na aula com este aluno</Label>
        <textarea
            id="shared-note"
            v-model="model"
            :rows="rows ?? 4"
            maxlength="2000"
            aria-describedby="shared-note-help"
            class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm"
        />
        <div id="shared-note-help" class="space-y-1 text-xs text-muted-foreground" data-testid="class-guidance-help">
            <p>Só indicações pedagógicas para a aula. Não escreva diagnósticos nem informação clínica.</p>
            <p>Não repita o perfil pedagógico, as medidas nem os objetivos partilhados.</p>
            <p>Leem-no os professores das turmas do aluno, na «Evolução do aluno».</p>
        </div>
        <InputError :message="error" />
    </div>
</template>

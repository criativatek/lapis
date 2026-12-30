<script setup lang="ts">
import { UserPlus } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { PossibleStudent } from '@/lib/possibleStudents';
import { describeOrigins } from '@/lib/possibleStudents';

/**
 * «Já existe um aluno parecido» — o aviso antes de criar um aluno novo.
 *
 * Um aluno tem uma identidade única na organização: se já existe, usa-se; se é outra pessoa (um
 * homónimo), cria-se um novo. O ecrã sugere e o professor decide. Quem já está na turma não se
 * oferece para usar; e `canUse` falso esconde «usar» a todos — numa sessão de suporte técnico, em
 * que o servidor recusaria a inscrição. «É outro aluno: criar novo» fica sempre.
 */
const props = withDefaults(defineProps<{
    open: boolean;
    candidates: PossibleStudent[];
    busy?: boolean;
    /** O que «usar» faz neste ecrã: «Usar este aluno» por omissão. */
    useLabel?: string;
    error?: string | null;
    /** Falso numa sessão de suporte técnico: «usar» não aparece. Por omissão, verdadeiro. */
    canUse?: boolean;
}>(), {
    // Um booleano omitido seria `false` em Vue; o comportamento de sempre é oferecer «usar».
    canUse: true,
});

const emit = defineEmits<{
    'update:open': [value: boolean];
    use: [student: PossibleStudent];
    'create-new': [];
}>();

// Todos os parecidos já estão nesta turma: não há nada a acrescentar. Só muda o texto da sessão de
// suporte técnico (ramo sem «Usar este aluno»); o texto do professor fica como estava.
const allAlreadyInClass = computed(() => props.candidates.length > 0 && props.candidates.every((student) => student.already_in_class));
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-lg" data-test="possible-students-dialog">
            <DialogHeader>
                <DialogTitle>Já existe um aluno parecido</DialogTitle>
                <DialogDescription v-if="canUse">
                    Compare o código, o processo e as turmas que aparecem. Um nome parecido não basta para concluir que é a mesma pessoa. Se for, use o aluno que já existe: fica com o mesmo
                    nome, código e história. Se é outro aluno, crie um novo.
                </DialogDescription>
                <!-- Sem «Usar este aluno» (sessão de suporte técnico): o texto não manda fazer o que
                     o ecrã não oferece. -->
                <DialogDescription v-else data-test="possible-students-cannot-use">
                    Compare o código, o processo e as turmas que aparecem. Um nome parecido não basta para concluir que é a mesma pessoa.
                    <template v-if="allAlreadyInClass">Se for o mesmo, já está nesta turma: não crie outro.</template>
                    <template v-else>
                        Numa sessão de suporte técnico não é possível usar o aluno que já existe: se for o mesmo, não crie outro; se ainda não estiver nesta turma, só o professor o pode
                        acrescentar.
                    </template>
                    Se é outro aluno, crie um novo.
                </DialogDescription>
            </DialogHeader>

            <ul class="space-y-3">
                <li
                    v-for="student in candidates"
                    :key="student.ulid"
                    class="space-y-2 rounded-lg border border-border p-3 text-sm"
                    data-test="possible-student"
                >
                    <div>
                        <p class="font-medium">{{ student.name }}</p>
                        <p class="text-xs text-muted-foreground">
                            <span class="font-mono">{{ student.pseudonym }}</span>
                            <template v-if="student.process_number">
                                · proc. {{ student.process_number }}
                            </template>
                        </p>
                        <p v-if="student.origins.length" class="text-xs break-words text-muted-foreground">
                            {{ describeOrigins(student) }}
                        </p>
                        <p v-if="student.accompanied" class="text-xs text-muted-foreground">
                            Acompanha-o em EE/Inclusão.
                        </p>
                    </div>
                    <p
                        v-if="student.already_in_class"
                        class="text-xs font-medium text-amber-700 dark:text-amber-400"
                        data-test="already-in-class"
                    >
                        Este aluno já está nesta turma.
                    </p>
                    <Button
                        v-else-if="canUse"
                        type="button"
                        class="min-h-11 w-full sm:w-auto"
                        :disabled="busy"
                        @click="emit('use', student)"
                    >
                        <UserPlus class="size-4" /> {{ useLabel ?? 'Usar este aluno' }}
                    </Button>
                </li>
            </ul>

            <p v-if="error" class="text-sm text-destructive" role="alert">{{ error }}</p>

            <DialogFooter class="gap-2 sm:justify-between">
                <Button type="button" variant="ghost" class="min-h-11" :disabled="busy" @click="emit('update:open', false)">
                    Cancelar
                </Button>
                <Button type="button" variant="outline" class="min-h-11" :disabled="busy" @click="emit('create-new')">
                    É outro aluno: criar novo
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

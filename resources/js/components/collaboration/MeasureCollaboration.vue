<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ref, useId } from 'vue';
import LinkedDirectRequests from '@/components/collaboration/LinkedDirectRequests.vue';
import type { LinkedDirectRequest } from '@/lib/collaborationRequests';

/**
 * «PEDIR COLABORAÇÃO» A PARTIR DE UMA MEDIDA (0.262.0) e o estado dos pedidos que quem vê já fez
 * a partir dela. O servidor decide os alunos (`students`): um pedido é sempre sobre um aluno, por
 * isso numa medida de grupo escolhe-se de quem; uma medida para toda a turma não os traz.
 */
defineProps<{
    students: { name: string; href: string }[];
    requests: LinkedDirectRequest[];
    /** Numa medida de grupo mostra-se sempre o nome, mesmo que só reste um aluno por pedir. */
    group: boolean;
}>();

const open = ref(false);
const listId = useId();
const linkClass = 'inline-flex min-h-11 items-center px-1 text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';
</script>

<template>
    <div class="space-y-1 text-xs print:hidden" data-testid="measure-collaboration">
        <Link v-if="!group && students.length === 1" :href="students[0].href" :class="linkClass" data-testid="request-from-class-measure">Pedir colaboração</Link>
        <template v-else-if="students.length > 0">
            <button type="button" :class="linkClass" :aria-expanded="open" :aria-controls="listId" data-testid="choose-student" @click="open = !open">Pedir colaboração</button>
            <div v-if="open" :id="listId" class="rounded-md border border-border px-3 py-2">
                <p class="text-muted-foreground">Sobre que aluno? Um pedido é sempre sobre um só aluno.</p>
                <ul class="flex flex-wrap gap-x-4">
                    <li v-for="(student, index) in students" :key="index">
                        <Link :href="student.href" :class="linkClass" data-testid="request-about-student">{{ student.name }}</Link>
                    </li>
                </ul>
            </div>
        </template>
        <LinkedDirectRequests :requests="requests" title="Pedidos de colaboração" />
    </div>
</template>

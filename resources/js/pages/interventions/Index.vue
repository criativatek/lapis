<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { BookOpenText, ChevronRight, HeartHandshake, Plus } from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

type ClassRow = { ulid: string; label: string; subject: string; academic_year: string; interventions_count: number };

defineProps<{ classes: ClassRow[] }>();

// Presentation only — see results/Index.vue's `canCreateClass` for the same
// pattern and the reasoning (assessments/Index.vue's `canImportGrids`).
const canCreateClass = computed(() => usePage().props.modules.includes('classes'));
</script>

<template>
    <Head title="Estratégias e Medidas" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading title="Estratégias e Medidas" description="Estratégias, medidas de apoio e acompanhamento pedagógico, por turma." />

        <!-- Acesso rápido à consulta do referencial (o mesmo de EE/Inclusão): está em todos os planos e não depende de nenhum aluno. -->
        <Link
            href="/medidas-e-adaptacoes"
            class="flex min-h-11 items-center gap-3 rounded-xl border border-primary/30 bg-primary/5 p-3 hover:bg-primary/10 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            data-testid="interventions-measures-reference"
        >
            <BookOpenText class="size-5 shrink-0 text-primary" aria-hidden="true" />
            <span class="min-w-0">
                <span class="block text-sm font-semibold">Consultar medidas e adaptações</span>
                <span class="block text-xs text-muted-foreground">Ler o que o referencial prevê, sem escolher aluno. Nada fica registado.</span>
            </span>
        </Link>

        <EmptyState v-if="classes.length === 0" title="Ainda não tem turmas." :icon="HeartHandshake">
            <template v-if="canCreateClass" #action>
                <Button as-child>
                    <Link href="/classes/create"><Plus class="size-4" /> Criar a primeira turma</Link>
                </Button>
            </template>
        </EmptyState>

        <ul v-else class="divide-y divide-border overflow-hidden rounded-lg border border-border">
            <li v-for="schoolClass in classes" :key="schoolClass.ulid">
                <Link :href="`/classes/${schoolClass.ulid}/interventions`" class="flex items-center justify-between gap-3 px-4 py-3 hover:bg-muted/30">
                    <span>
                        <span class="font-medium">{{ schoolClass.label }}</span>
                        <span class="ml-2 text-sm text-muted-foreground">{{ schoolClass.subject }} · {{ schoolClass.academic_year }}</span>
                    </span>
                    <span class="flex items-center gap-3">
                        <span class="text-xs text-muted-foreground">{{ schoolClass.interventions_count }} intervenções</span>
                        <ChevronRight class="size-4 text-muted-foreground" />
                    </span>
                </Link>
            </li>
        </ul>
    </div>
</template>

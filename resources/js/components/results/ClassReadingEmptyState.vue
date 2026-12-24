<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { Component } from 'vue';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';
import { useClassAccess } from '@/composables/useClassAccess';

/**
 * O vazio das leituras de uma turma (Resultados, Quadro Síntese,
 * Classificações, Pauta): diz o que falta e dá o passo seguinte.
 *
 * Duas causas apenas: o ano letivo não tem períodos, ou não há alunos a ler.
 * Apresentação — o servidor continua a decidir quem pode escrever.
 */
const props = withDefaults(
    defineProps<{
        classUlid: string;
        hasPeriods: boolean;
        /** Classificações só lê quem frequenta a disciplina no período. */
        attendingOnly?: boolean;
        /** Quando a página já tem a sua ação principal. */
        secondary?: boolean;
        icon?: Component;
    }>(),
    { attendingOnly: false, secondary: false, icon: undefined },
);

const { archived, canManageRoster } = useClassAccess();

const content = computed(() => {
    if (!props.hasPeriods) {
        return {
            title: 'O ano letivo desta turma ainda não tem períodos.',
            description:
                'Os períodos definem-se em «Ano letivo e disciplinas», por quem gere a organização.',
            href: '/academic-years',
            action: 'Ver os anos letivos',
        };
    }

    const canAdd = canManageRoster.value && !archived.value;
    const href = `/classes/${props.classUlid}`;

    if (props.attendingOnly) {
        return {
            title: 'Sem alunos neste período.',
            description:
                'A turma não tem alunos, ou nenhum frequenta a disciplina neste período. A lista está na página da turma.',
            href,
            action: 'Ver os alunos da turma',
        };
    }

    return {
        title: 'Esta turma ainda não tem alunos.',
        description: canAdd
            ? 'A lista da turma importa-se ou preenche-se na página da turma.'
            : 'A lista da turma está na página da turma.',
        href,
        action: canAdd ? 'Adicionar alunos' : 'Ver a turma',
    };
});
</script>

<template>
    <EmptyState
        :title="content.title"
        :description="content.description"
        :icon="icon"
        data-test="class-reading-empty"
    >
        <template #action>
            <Button
                as-child
                :variant="secondary ? 'outline' : 'default'"
                class="min-h-11 md:min-h-9 print:hidden"
            >
                <Link :href="content.href">{{ content.action }}</Link>
            </Button>
        </template>
    </EmptyState>
</template>

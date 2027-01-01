<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ClipboardList } from '@lucide/vue';
import { ref } from 'vue';
import ContextualHelp from '@/components/ContextualHelp.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import ElementAdaptationsField from '@/components/instruments/ElementAdaptationsField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import type { ProfileRequirement } from '@/lib/profileRequirement';
import InstrumentForm from './InstrumentForm.vue';

type Option = { id: number; label: string; default_purpose?: string };

type ItemRow = {
    ulid?: string;
    code: string;
    label: string;
    points_possible: number | null;
    is_bonus: boolean;
    has_scores?: boolean;
    domains: { domain_id: number; allocation_percent: number }[];
};

type ImportableInstrument = {
    ulid: string;
    title: string;
    class_label: string;
    applied_on: string;
    total_points: number | null;
    allow_bonus: boolean;
    items: (Omit<ItemRow, 'ulid'> & { ulid: string; has_criterion_note: boolean })[];
};

type SharedInstrument = Omit<ImportableInstrument, 'class_label'> & {
    share_ulid: string;
    shared_by_name: string;
    subject_label: string | null;
    // De outro utilizador do Lapispro (fotografia do envio), com os domínios sem correspondência.
    share_kind?: 'account';
    unmatched_domains?: string[];
};

type ClassOption = { ulid: string; label: string };

type HelpArticle = { id: string; title: string; summary: string };

// schoolClass present (the usual case, reached from a specific class): the
// form below renders exactly as it always has. schoolClass absent (reached
// from Elementos de Avaliação's own "+ Novo" button, via instruments.create-
// picker): no class is known yet, so periods/types/domains — meaningless
// without one — are never sent either, and a lightweight picker is shown
// instead. Picking a class there navigates into THIS SAME route/page for
// that specific class — a normal GET, not a second creation path.
const props = defineProps<{
    schoolClass?: { ulid: string; label: string } | null;
    classes?: ClassOption[];
    periods?: (Option & { starts_on?: string; ends_on?: string })[];
    today?: string;
    types?: Option[];
    domains?: Option[];
    importableInstruments?: ImportableInstrument[];
    // «Partilhados comigo»: elementos que colegas da escola partilharam (só a estrutura).
    sharedInstruments?: SharedInstrument[];
    // «Copiar para uma turma» a partir de «Partilhados comigo»: a partilha já escolhida.
    preselectedShare?: string | null;
    defaultAcademicPeriodId?: number | null;
    defaultCreationMode?: 'quick';
    helpArticles?: HelpArticle[];
    // A turma não tem perfil: o que falta e como se resolve no formulário (F1).
    profileRequirement?: ProfileRequirement | null;
    // P8.1: conteúdos/aprendizagens já usados nesta turma e nas da mesma disciplina.
    contentSuggestions?: string[];
}>();

const selectedClassUlid = ref<string | null>(props.classes?.[0]?.ulid ?? null);

function continueToClass(): void {
    if (!selectedClassUlid.value) {
        return;
    }

    router.visit(`/classes/${selectedClassUlid.value}/instruments/create`);
}
</script>

<template>
    <Head title="Novo elemento de avaliação" />

    <div v-if="schoolClass" class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading
            :title="`Novo Elemento de Avaliação — ${schoolClass.label}`"
            description="Grelha de correção — Defina os domínios, questões e cotações deste Elemento de Avaliação."
        />
        <ContextualHelp :articles="helpArticles" />
        <InstrumentForm
            :periods="periods ?? []"
            :today="today"
            :types="types ?? []"
            :domains="domains ?? []"
            :importable-instruments="importableInstruments"
            :shared-instruments="sharedInstruments"
            :preselected-share="preselectedShare"
            :default-academic-period-id="defaultAcademicPeriodId"
            :default-creation-mode="defaultCreationMode"
            :school-class="schoolClass"
            :profile-requirement="profileRequirement ?? null"
            :content-suggestions="contentSuggestions ?? []"
            :submit-url="`/classes/${schoolClass.ulid}/instruments`"
            method="post"
        >
            <template #adaptations="{ date }">
                <ElementAdaptationsField :class-ulid="schoolClass.ulid" :date="date" />
            </template>
        </InstrumentForm>
    </div>

    <div v-else class="mx-auto w-full max-w-lg space-y-6 p-4">
        <Heading
            title="Novo Elemento de Avaliação"
            description="Pode escolher aqui a turma do novo elemento de avaliação."
        />

        <EmptyState
            v-if="!classes || classes.length === 0"
            title="Ainda não tem nenhuma turma sua."
            description="Cada elemento de avaliação pertence a uma turma. Depois de criar a turma, pode voltar aqui e escolhê-la."
            :icon="ClipboardList"
            data-test="picker-empty"
        >
            <template #action>
                <Button as-child class="min-h-11 md:min-h-9">
                    <Link href="/classes/create">Criar turma</Link>
                </Button>
            </template>
        </EmptyState>

        <form v-else class="space-y-4" @submit.prevent="continueToClass">
            <div class="grid gap-2">
                <Label for="picker-class">Turma</Label>
                <select
                    id="picker-class"
                    v-model="selectedClassUlid"
                    class="h-11 rounded-md border border-input bg-transparent px-3 text-sm md:h-10"
                >
                    <option v-for="option in classes" :key="option.ulid" :value="option.ulid">{{ option.label }}</option>
                </select>
            </div>
            <Button type="submit" class="min-h-11 md:min-h-9" :disabled="!selectedClassUlid">Continuar</Button>
        </form>
    </div>
</template>

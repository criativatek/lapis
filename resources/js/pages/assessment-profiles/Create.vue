<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import ContextualHelp from '@/components/ContextualHelp.vue';
import Heading from '@/components/Heading.vue';
import ProfileForm from './ProfileForm.vue';

type Option = {
    id: number;
    label: string;
    system?: boolean;
    kind: string;
    min_value: number;
    max_value: number;
    ulid?: string;
    organization_default?: boolean;
    levels?: {
        code: string;
        label: string;
        from_percent?: number;
        inovar_code?: string | null;
        is_negative?: boolean;
    }[];
};

type HelpArticle = { id: string; title: string; summary: string };

const props = defineProps<{
    academicYears: Option[];
    subjects: Option[];
    scales: Option[];
    defaultScaleId?: number | null;
    /** A turma a partir da qual se abriu o formulário: traz a disciplina dela. */
    classContext?: { class_label: string; subject_id: number } | null;
    helpArticles?: HelpArticle[];
}>();

// Mesmo padrão de «Nova turma»: o ano do contexto e, havendo uma só, a única
// disciplina (e o único ano). Aberto a partir de uma turma, a disciplina é a da
// turma. Nunca uma obrigação — mudam-se à vontade.
const contextYear = (usePage().props.workContext as { academicYear?: string | null } | undefined)?.academicYear;
const defaultYearId = (props.academicYears.find((year) => year.label === contextYear) ?? (props.academicYears.length === 1 ? props.academicYears[0] : undefined))?.id ?? null;
const classSubject = props.subjects.find((subject) => subject.id === props.classContext?.subject_id);
const defaultSubjectId = classSubject?.id ?? (props.subjects.length === 1 ? props.subjects[0].id : null);
const subjectHint = classSubject ? `Preenchida a partir da turma ${props.classContext?.class_label}. Pode ser alterada.` : null;
</script>

<template>
    <Head title="Novo perfil de avaliação" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading
            title="Novo perfil de avaliação"
            description="Defina domínios, ponderações e a escala. O perfil fica em preparação até o tornar disponível."
        />
        <ContextualHelp :articles="helpArticles" />
        <ProfileForm
            :academic-years="academicYears"
            :subjects="subjects"
            :scales="scales"
            :default-scale-id="defaultScaleId"
            :default-academic-year-id="defaultYearId"
            :default-subject-id="defaultSubjectId"
            :subject-hint="subjectHint"
            submit-url="/assessment-profiles"
            method="post"
        />
    </div>
</template>

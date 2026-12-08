<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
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
type DomainRow = { name: string; weight: number };

const props = defineProps<{
    profile: {
        ulid: string;
        name: string;
        academic_year_id: number;
        subject_id: number;
        grade_levels: string[];
        description: string | null;
        change_note: string | null;
        scale_id: number | null;
        editing_active: boolean;
        domains: DomainRow[];
    };
    academicYears: Option[];
    subjects: Option[];
    scales: Option[];
    canManage: boolean;
}>();

const initial = {
    name: props.profile.name,
    academic_year_id: props.profile.academic_year_id,
    subject_id: props.profile.subject_id,
    grade_levels: props.profile.grade_levels,
    description: props.profile.description,
    change_note: props.profile.change_note ?? '',
    scale_id: props.profile.scale_id,
    domains: props.profile.domains.length
        ? props.profile.domains
        : [{ name: '', weight: 0 }],
};
</script>

<template>
    <Head :title="canManage ? `Editar ${profile.name}` : profile.name" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading
            :title="canManage ? `Editar ${profile.name}` : profile.name"
            :description="
                canManage
                    ? 'Ajuste os domínios e ponderações da versão em preparação.'
                    : 'Os domínios e ponderações com que este perfil avalia.'
            "
        />

        <Link
            :href="`/assessment-profiles/${profile.ulid}/versions`"
            class="text-sm text-primary hover:underline"
            data-test="versions-link"
        >
            Ver o histórico de versões e as turmas que usam este perfil
        </Link>

        <p
            v-if="canManage && profile.editing_active"
            class="rounded-md border border-blue-300 bg-blue-50 px-4 py-3 text-sm text-blue-900"
        >
            Este perfil já está disponível. Guardar as alterações abre uma nova
            versão em preparação — a versão disponível, as turmas e os seus
            resultados mantêm-se intactos até tornar a nova disponível.
        </p>

        <ProfileForm
            :academic-years="academicYears"
            :subjects="subjects"
            :scales="scales"
            :initial="initial"
            :submit-url="`/assessment-profiles/${profile.ulid}`"
            method="put"
            :can-manage="canManage"
        />
    </div>
</template>

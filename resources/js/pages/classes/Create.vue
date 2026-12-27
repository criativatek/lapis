<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import ContextualHelp from '@/components/ContextualHelp.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Option = { id: number; label: string };
type ProfileOption = { version_id: number; label: string; subject_id: number; academic_year_id?: number; academic_year?: string | null; grade_levels?: string[] };

const props = withDefaults(
    defineProps<{
        academicYears: Option[];
        subjects: Option[];
        profiles: ProfileOption[];
        canCreateAcademicYear: boolean;
        canCreateSubject: boolean;
        /** Há anos letivos, mas todos encerrados ou arquivados: nenhum recebe turmas novas. */
        hasClosedYears?: boolean;
        helpArticles?: { id: string; title: string; summary: string }[];
    }>(),
    { helpArticles: () => [], hasClosedYears: false },
);

// Valores iniciais — nunca uma obrigação, o professor muda-os à vontade:
// o ano letivo do contexto (o do chip do cabeçalho) e, quando só há uma
// opção, essa mesma.
const page = usePage();
const contextYearLabel = (page.props.workContext as { academicYear?: string | null } | undefined)?.academicYear;
const initialYear = props.academicYears.find((year) => year.label === contextYearLabel) ?? (props.academicYears.length === 1 ? props.academicYears[0] : undefined);
const initialSubject = props.subjects.length === 1 ? props.subjects[0] : undefined;

const form = useForm<{
    label: string;
    academic_year_id: number | null;
    subject_id: number | null;
    grade_level: string;
    assessment_profile_version_id: number | null;
    is_support_class: boolean;
}>({
    is_support_class: false,
    label: '',
    academic_year_id: initialYear?.id ?? null,
    subject_id: initialSubject?.id ?? null,
    grade_level: '',
    assessment_profile_version_id: null,
});

// Only profiles for the chosen subject can be assigned. Those of the chosen
// academic year come first; a profile of another year is still offered (they
// are reused across years) but says which year it belongs to.
const availableProfiles = computed(() => {
    const ofSubject = props.profiles.filter((profile) => profile.subject_id === form.subject_id);
    const sameYear = (profile: ProfileOption) => form.academic_year_id !== null && profile.academic_year_id === form.academic_year_id;

    return [...ofSubject.filter(sameYear), ...ofSubject.filter((profile) => !sameYear(profile))].map((profile) => ({
        ...profile,
        displayLabel: sameYear(profile) || !profile.academic_year ? profile.label : `${profile.label} · ${profile.academic_year}`,
    }));
});

// Um perfil de outro ano de escolaridade pode ser legítimo: avisa-se antes de
// criar, sem bloquear. A mesma comparação do servidor (GuardProfileAssociation).
const gradeLevelNote = computed(() => {
    // «7», «7º», «7.º» e «7.°» são o mesmo ano; o resto compara-se tal como está.
    const comparable = (level: string) => level.trim().replace(/^(\d+)\s*\.?\s*[º°]?$/, '$1');
    const gradeLevel = form.grade_level.trim();
    const chosen = props.profiles.find((profile) => profile.version_id === form.assessment_profile_version_id);
    const levels = (chosen?.grade_levels ?? []).map((level) => level.trim()).filter((level) => level !== '');

    if (gradeLevel === '' || levels.length === 0 || levels.map(comparable).includes(comparable(gradeLevel))) {
        return null;
    }

    const last = levels[levels.length - 1];
    const listed = levels.length === 1 ? last : `${levels.slice(0, -1).join(', ')} e ${last}`;

    return `O perfil escolhido é do ${listed} ano de escolaridade, e esta turma é do ${gradeLevel} ano. Confirme que é este o perfil que pretende.`;
});

// The single profile that fits both the subject and the year — the only one
// worth choosing for the teacher. Several, or none: they choose (or leave it).
function soleProfileFor(): number | null {
    const matches = props.profiles.filter((profile) => profile.subject_id === form.subject_id && form.academic_year_id !== null && profile.academic_year_id === form.academic_year_id);

    return matches.length === 1 ? matches[0].version_id : null;
}

function syncProfile(): void {
    // Mudar de disciplina ou de ano: o perfil escolhido só sobrevive se for da
    // disciplina e do ano agora escolhidos. Um de outro ano pode voltar a ser
    // escolhido à mão depois.
    const chosen = props.profiles.find((profile) => profile.version_id === form.assessment_profile_version_id);

    if (form.assessment_profile_version_id !== null && (chosen === undefined || chosen.subject_id !== form.subject_id || chosen.academic_year_id !== form.academic_year_id)) {
        form.assessment_profile_version_id = null;
    }

    if (form.assessment_profile_version_id === null) {
        form.assessment_profile_version_id = soleProfileFor();
    }
}

syncProfile();
watch([() => form.subject_id, () => form.academic_year_id], syncProfile);

// `limit` (App\Support\Limits\Limits::assertCanIncreaseFor) is never a field
// of this form — read through a string index the same way
// academic-years/Form.vue does for its own dynamic error keys.
const limitError = computed(() => (form.errors as Record<string, string>).limit);

// A class always belongs to a year and a subject. Without either the two
// required selects are empty and there is nothing to choose, so the page says
// what is missing instead of leaving a form that cannot be completed.
const missingAcademicYear = computed(() => props.academicYears.length === 0);
const missingSubject = computed(() => props.subjects.length === 0);
const missingPrerequisite = computed(() => missingAcademicYear.value || missingSubject.value);

function submit(): void {
    form.post('/classes', { preserveScroll: true });
}
</script>

<template>
    <Head title="Nova turma" />

    <div class="mx-auto w-full max-w-2xl space-y-6 p-4">
        <Heading title="Nova turma" description="Uma turma é avaliada por um perfil ativo." />

        <div v-if="missingPrerequisite" class="space-y-3 rounded-lg border border-border bg-muted/40 p-4" role="status" data-testid="missing-prerequisites">
            <p class="text-sm font-medium">Antes de criar a turma, falta preparar o seguinte.</p>
            <p class="text-sm text-muted-foreground">Uma turma pertence sempre a um ano letivo e a uma disciplina.</p>
            <ul class="space-y-3 text-sm">
                <li v-if="missingAcademicYear" class="flex flex-wrap items-center justify-between gap-2">
                    <span v-if="hasClosedYears" data-testid="only-closed-years">Todos os anos letivos estão encerrados; crie um novo ano letivo para abrir turmas.</span>
                    <span v-else>Ainda não existe nenhum ano letivo.</span>
                    <Button v-if="canCreateAcademicYear" as-child variant="outline" size="sm">
                        <Link href="/academic-years/create">Criar ano letivo</Link>
                    </Button>
                    <span v-else class="text-muted-foreground">Peça ao responsável da organização que o crie.</span>
                </li>
                <li v-if="missingSubject" class="flex flex-wrap items-center justify-between gap-2">
                    <span>Ainda não existe nenhuma disciplina.</span>
                    <Button v-if="canCreateSubject" as-child variant="outline" size="sm">
                        <Link href="/subjects">Adicionar disciplina</Link>
                    </Button>
                    <span v-else class="text-muted-foreground">Peça ao responsável da organização que a adicione.</span>
                </li>
            </ul>
        </div>

        <form class="space-y-4" @submit.prevent="submit">
            <div class="grid gap-2">
                <Label for="label">Designação</Label>
                <Input id="label" v-model="form.label" placeholder="Ex.: 7.º A" />
                <InputError :message="form.errors.label" />
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="academic_year_id">Ano letivo</Label>
                    <select id="academic_year_id" v-model.number="form.academic_year_id" class="border-input h-9 rounded-md border bg-transparent px-3 text-sm">
                        <option :value="null" disabled>Escolher…</option>
                        <option v-for="year in academicYears" :key="year.id" :value="year.id">{{ year.label }}</option>
                    </select>
                    <InputError :message="form.errors.academic_year_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="subject_id">Disciplina</Label>
                    <select id="subject_id" v-model.number="form.subject_id" class="border-input h-9 rounded-md border bg-transparent px-3 text-sm">
                        <option :value="null" disabled>Escolher…</option>
                        <option v-for="subject in subjects" :key="subject.id" :value="subject.id">{{ subject.label }}</option>
                    </select>
                    <InputError :message="form.errors.subject_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="grade_level">Ano de escolaridade</Label>
                    <Input id="grade_level" v-model="form.grade_level" maxlength="16" placeholder="Ex.: 7.º" />
                    <p class="text-xs text-muted-foreground">Opcional.</p>
                    <InputError :message="form.errors.grade_level" />
                </div>
                <div class="grid gap-2">
                    <Label for="assessment_profile_version_id">Perfil de avaliação</Label>
                    <select id="assessment_profile_version_id" v-model.number="form.assessment_profile_version_id" class="border-input h-9 rounded-md border bg-transparent px-3 text-sm">
                        <option :value="null">Sem perfil por agora</option>
                        <option v-for="profile in availableProfiles" :key="profile.version_id" :value="profile.version_id">{{ profile.displayLabel }}</option>
                    </select>
                    <InputError :message="form.errors.assessment_profile_version_id" />
                    <p v-if="gradeLevelNote" role="alert" data-test="grade-level-note" class="text-xs font-medium text-amber-800 dark:text-amber-300">
                        {{ gradeLevelNote }}
                    </p>
                    <p v-if="form.subject_id && availableProfiles.length === 0" class="text-xs text-muted-foreground">
                        Não há perfis ativos para esta disciplina. Pode criar a turma e associar depois.
                    </p>
                </div>
            </div>

            <div class="flex items-start gap-3 rounded-lg border border-border p-3">
                <Checkbox
                    id="is_support_class"
                    :model-value="form.is_support_class"
                    class="mt-0.5"
                    @update:model-value="form.is_support_class = $event === true"
                />
                <div class="grid gap-1">
                    <Label for="is_support_class">Turma de apoio</Label>
                    <p class="text-xs text-muted-foreground">
                        Pode reunir alunos de várias turmas. Os alunos que já estão nas suas turmas são adicionados sem serem criados de novo.
                    </p>
                </div>
            </div>

            <InputError :message="limitError" />
            <div class="flex items-center gap-2">
                <Button type="submit" :disabled="form.processing || missingPrerequisite">Criar turma</Button>
                <Button as-child variant="ghost" class="min-h-11 md:min-h-0">
                    <Link href="/classes" data-test="cancel">Cancelar</Link>
                </Button>
            </div>
        </form>

        <ContextualHelp :articles="helpArticles" />
    </div>
</template>

<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { changeSentence } from '@/lib/studentProfile';
import type { PedagogicalProfile } from '@/lib/studentProfile';

/**
 * O PERFIL PEDAGÓGICO do aluno (§10.20): interesses, potencialidades e atividades
 * extraescolares pedagogicamente relevantes. Tudo opcional, rápido de preencher no telemóvel.
 * Lê e escreve quem tem hoje uma relação com o aluno; o servidor decide (404 aos outros).
 *
 * Sem dados de saúde nem clínicos: o formulário di-lo junto de cada campo, e o servidor só
 * aceita atividades do tipo extraescolar. O título da página é genérico.
 */
type ActivityRow = {
    ulid: string | null;
    kind: 'extracurricular';
    label: string;
    weekday: string;
    starts_at: string;
    ends_at: string;
    note: string;
};

export type Props = {
    student: { ulid: string; identification: string };
    profile: PedagogicalProfile;
    backHref: string;
    maxActivities: number;
};

const props = defineProps<Props>();

const WEEKDAYS: { value: string; label: string }[] = [
    { value: '1', label: 'Segunda-feira' },
    { value: '2', label: 'Terça-feira' },
    { value: '3', label: 'Quarta-feira' },
    { value: '4', label: 'Quinta-feira' },
    { value: '5', label: 'Sexta-feira' },
    { value: '6', label: 'Sábado' },
    { value: '7', label: 'Domingo' },
];

const form = useForm({
    interests: props.profile.interests ?? '',
    strengths: props.profile.strengths ?? '',
    activities: props.profile.activities.map(
        (activity): ActivityRow => ({
            ulid: activity.ulid,
            kind: 'extracurricular',
            label: activity.label,
            weekday: activity.weekday === null ? '' : String(activity.weekday),
            starts_at: activity.starts_at ?? '',
            ends_at: activity.ends_at ?? '',
            note: activity.note ?? '',
        }),
    ),
    lock_version: props.profile.lock_version,
});

const canAdd = computed(() => form.activities.length < props.maxActivities);

function addActivity(): void {
    if (!canAdd.value) {
        return;
    }

    form.activities.push({ ulid: null, kind: 'extracurricular', label: '', weekday: '', starts_at: '', ends_at: '', note: '' });
}

function removeActivity(index: number): void {
    form.activities.splice(index, 1);
}

function errorOf(index: number, field: string): string | undefined {
    return (form.errors as Record<string, string | undefined>)[`activities.${index}.${field}`];
}

function submit(): void {
    form.transform((data) => ({
        ...data,
        activities: data.activities.map((activity) => ({
            ...activity,
            weekday: activity.weekday === '' ? null : Number(activity.weekday),
            starts_at: activity.starts_at === '' ? null : activity.starts_at,
            ends_at: activity.ends_at === '' ? null : activity.ends_at,
            note: activity.note.trim() === '' ? null : activity.note,
        })),
    })).put(`/acompanhamento/alunos/${props.student.ulid}/perfil`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair desta página com o formulário mexido pergunta primeiro
// (a guarda única da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Perfil pedagógico', submit });
</script>

<template>
    <!-- O título é genérico de propósito: o nome do aluno nunca vai para o título da página. -->
    <Head title="Perfil pedagógico" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader :title="`Perfil pedagógico de ${student.identification}`" description="Do aluno na organização, não de uma turma. Tudo é opcional.">
            <template #actions>
                <Button as-child variant="outline" class="min-h-11">
                    <Link :href="backHref">Voltar</Link>
                </Button>
            </template>
        </PageHeader>

        <form class="space-y-6" @submit.prevent="submit" data-testid="pedagogical-profile-form">
            <p class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100" data-testid="no-health-hint">
                Não registe informação de saúde nem clínica — diagnósticos, terapias, medicação ou relatórios. Descreva o que ajuda a trabalhar com o aluno: o que o
                interessa, aquilo em que se destaca e as atividades que faz fora da escola.
            </p>

            <p v-if="form.errors.lock_version" class="rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive" role="alert">
                {{ form.errors.lock_version }}
            </p>

            <div class="grid gap-2">
                <Label for="interests">Interesses</Label>
                <textarea
                    id="interests"
                    v-model="form.interests"
                    rows="3"
                    maxlength="2000"
                    class="min-h-11 w-full rounded-md border border-border bg-transparent px-3 py-2 text-base md:text-sm"
                    placeholder="Ex.: gosta de futebol e de banda desenhada."
                />
                <p v-if="profile.changes.interests" class="text-xs text-muted-foreground">{{ changeSentence(profile.changes.interests) }}</p>
                <InputError :message="form.errors.interests" />
            </div>

            <div class="grid gap-2">
                <Label for="strengths">Potencialidades</Label>
                <textarea
                    id="strengths"
                    v-model="form.strengths"
                    rows="3"
                    maxlength="2000"
                    class="min-h-11 w-full rounded-md border border-border bg-transparent px-3 py-2 text-base md:text-sm"
                    placeholder="Ex.: comunica bem oralmente; é persistente em tarefas práticas."
                />
                <p v-if="profile.changes.strengths" class="text-xs text-muted-foreground">{{ changeSentence(profile.changes.strengths) }}</p>
                <InputError :message="form.errors.strengths" />
            </div>

            <fieldset class="space-y-3">
                <legend class="text-sm font-medium">Atividades extraescolares</legend>
                <p class="text-xs text-muted-foreground">
                    Só as que ajudam a trabalhar com o aluno (desporto, música, escuteiros, explicações…). Com dia e horas aparecem no horário do aluno como «Atividade
                    externa». Terapias e intervenções técnicas não se registam aqui.
                </p>
                <p v-if="profile.changes.activities" class="text-xs text-muted-foreground">{{ changeSentence(profile.changes.activities) }}</p>
                <InputError :message="form.errors.activities" />

                <p v-if="form.activities.length === 0" class="text-sm text-muted-foreground">Nenhuma atividade registada.</p>

                <ol class="space-y-3">
                    <li v-for="(activity, index) in form.activities" :key="activity.ulid ?? `new-${index}`" class="space-y-3 rounded-xl border border-border p-3" data-testid="activity-row">
                        <div class="flex items-end gap-2">
                            <div class="grid flex-1 gap-1">
                                <Label :for="`activity-label-${index}`">Atividade</Label>
                                <Input :id="`activity-label-${index}`" v-model="activity.label" maxlength="120" class="h-11" placeholder="Ex.: Natação" />
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                class="min-h-11 min-w-11"
                                :aria-label="`Remover a atividade ${index + 1}`"
                                data-testid="remove-activity"
                                @click="removeActivity(index)"
                            >
                                <Trash2 class="size-4" aria-hidden="true" />
                            </Button>
                        </div>
                        <InputError :message="errorOf(index, 'label')" />

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div class="grid gap-1">
                                <Label :for="`activity-weekday-${index}`">Dia</Label>
                                <NativeSelect :id="`activity-weekday-${index}`" v-model="activity.weekday" class="h-11">
                                    <option value="">Sem dia fixo</option>
                                    <option v-for="day in WEEKDAYS" :key="day.value" :value="day.value">{{ day.label }}</option>
                                </NativeSelect>
                                <InputError :message="errorOf(index, 'weekday')" />
                            </div>
                            <div class="grid gap-1">
                                <Label :for="`activity-start-${index}`">Início</Label>
                                <Input :id="`activity-start-${index}`" v-model="activity.starts_at" type="time" class="h-11" />
                                <InputError :message="errorOf(index, 'starts_at')" />
                            </div>
                            <div class="grid gap-1">
                                <Label :for="`activity-end-${index}`">Fim</Label>
                                <Input :id="`activity-end-${index}`" v-model="activity.ends_at" type="time" class="h-11" />
                                <InputError :message="errorOf(index, 'ends_at')" />
                            </div>
                        </div>

                        <div class="grid gap-1">
                            <Label :for="`activity-note-${index}`">Nota (opcional)</Label>
                            <Input :id="`activity-note-${index}`" v-model="activity.note" maxlength="300" class="h-11" placeholder="Ex.: às quartas sai mais cedo da escola." />
                            <InputError :message="errorOf(index, 'note') ?? errorOf(index, 'kind')" />
                        </div>
                    </li>
                </ol>

                <Button type="button" variant="outline" class="min-h-11" :disabled="!canAdd" data-testid="add-activity" @click="addActivity">
                    <Plus class="size-4" aria-hidden="true" /> Adicionar atividade
                </Button>
                <p v-if="!canAdd" class="text-xs text-muted-foreground">No máximo {{ maxActivities }} atividades.</p>
            </fieldset>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing" data-testid="save-profile">Guardar</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link :href="backHref">Cancelar</Link></Button>
            </div>
        </form>
    </div>
</template>

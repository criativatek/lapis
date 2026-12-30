<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import ClassGuidanceField from '@/components/accompaniment/ClassGuidanceField.vue';
import ResponsibilityChecklist from '@/components/accompaniment/ResponsibilityChecklist.vue';
import SensitiveTextHint from '@/components/accompaniment/SensitiveTextHint.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import PossibleStudentsDialog from '@/components/students/PossibleStudentsDialog.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { describeOrigins, findPossibleStudents } from '@/lib/possibleStudents';
import type { PossibleStudent } from '@/lib/possibleStudents';

export type ClassOption = { ulid: string; label: string; subject: string; academic_year: string };
export type StudentOption = { ulid: string; identification: string; pseudonym: string; class_number: number | null };
export type MemberOption = { id: number; name: string };
export type ResponsibilityOption = { value: string; label: string };
export type DefaultDates = { starts_on: string; ends_on: string; label: string };

export type Props = {
    mode: 'personal' | 'institution';
    classes: ClassOption[];
    selectedClass: string | null;
    code: string;
    students: StudentOption[];
    members: MemberOption[];
    canCreateStudent: boolean;
    /** Conta pessoal com alunos seus (com ou sem turma), na organização atual. */
    hasOwnStudents?: boolean;
    responsibilities: ResponsibilityOption[];
    today: string;
    defaultDates?: DefaultDates | null;
    area: { organization: boolean };
};

const props = defineProps<Props>();

const institutional = computed(() => props.mode === 'institution');

const form = useForm({
    // Sem turmas e sem alunos seus (uma conta nova), o ponto de partida é o aluno novo, sem turma:
    // a outra opção abriria vazia. Com alunos sem turma (o caso típico da EE), a pesquisa fica à vista.
    mode: (props.classes.length === 0 && !props.hasOwnStudents && props.canCreateStudent ? 'new' : 'existing') as 'existing' | 'new',
    student: '',
    identification_kind: 'pseudonym' as 'pseudonym' | 'initials' | 'name',
    identification_text: '',
    professional_id: '' as number | '',
    // Uma ou mais: nenhuma vem escolhida, para que nenhuma seja atribuída por engano.
    responsibilities: [] as string[],
    // Do primeiro ao último dia do ano letivo (0.283.0); editáveis, e o fim pode ficar vazio.
    starts_on: props.defaultDates?.starts_on ?? props.today,
    ends_on: props.defaultDates?.ends_on ?? '',
    purpose: '',
    shared_note: '',
});

const classUlid = ref(props.selectedClass ?? '');

/**
 * Escolher uma turma de outro ano letivo atualiza as datas propostas — mas só se o professor
 * ainda não as mudou: o que ele escreveu nunca é substituído.
 */
watch(
    () => props.defaultDates,
    (now, before) => {
        if (!now || !before) {
            return;
        }

        if (form.starts_on === before.starts_on && form.ends_on === before.ends_on) {
            form.starts_on = now.starts_on;
            form.ends_on = now.ends_on;
        }
    },
);
const codeTerm = ref(props.code);

/**
 * Navegar por turmas: escolher a turma recarrega a lista dos seus alunos no
 * servidor — o profissional nunca recebe uma pesquisa da organização, e o
 * responsável só lê, ao atribuir, a turma e a identificação do aluno.
 */
function chooseClass(): void {
    form.student = '';
    router.get('/acompanhamento/novo', { turma: classUlid.value || undefined }, { preserveState: true, preserveScroll: true, replace: true, only: ['students', 'selectedClass', 'code', 'defaultDates'] });
}

function lookUp(): void {
    classUlid.value = '';
    form.student = '';
    router.get('/acompanhamento/novo', { codigo: codeTerm.value || undefined }, { preserveState: true, preserveScroll: true, replace: true, only: ['students', 'selectedClass', 'code'] });
}

/** O acompanhamento que já existe (devolvido pela recusa de um segundo), para o ligar. */
const existingAccompaniment = computed(() => (form.errors as Record<string, string | undefined>).existing_accompaniment ?? null);

/**
 * Numa conta pessoal: procurar entre TODOS os alunos da própria conta, com e sem turma. Só ao
 * submeter, por POST (o nome nunca vai no endereço). Escolher um resultado é o mesmo gesto de
 * escolher um aluno da turma. Numa instituição não existe: navega-se por turmas.
 */
const searchTerm = ref('');
const searchResults = ref<PossibleStudent[] | null>(null);
const searching = ref(false);

async function searchStudents(): Promise<void> {
    const term = searchTerm.value.trim();

    if (term.length < 2) {
        searchResults.value = null;

        return;
    }

    searching.value = true;
    searchResults.value = await postSearch(term);
    searching.value = false;
}

async function postSearch(term: string): Promise<PossibleStudent[]> {
    const found = await findPossibleStudents('/acompanhamento/pesquisa-alunos', { q: term });

    return found ?? [];
}

// UM ALUNO TEM UMA IDENTIDADE ÚNICA. Antes de criar um aluno novo com nome ou iniciais, pergunta-se
// se já existe um parecido na conta: o professor escolhe «usar este aluno» (acompanha-se o que já
// existe) ou «é outro aluno». O servidor também protege (`possible_duplicates`).
const possibleStudents = ref<PossibleStudent[]>([]);
const possibleDialogOpen = ref(false);

async function showPossibleStudents(): Promise<boolean> {
    const found = await findPossibleStudents('/acompanhamento/alunos-parecidos', {
        name: form.identification_text,
    });

    if (found === null || found.length === 0) {
        return false;
    }

    possibleStudents.value = found;
    possibleDialogOpen.value = true;

    return true;
}

async function submit(): Promise<void> {
    if (
        form.mode === 'new' &&
        form.identification_kind !== 'pseudonym' &&
        form.identification_text.trim() !== '' &&
        (await showPossibleStudents())
    ) {
        return;
    }

    post({});
}

function post(extra: Record<string, unknown>): void {
    form.transform((data) => ({ ...data, ...extra })).post('/acompanhamento', {
        preserveScroll: true,
        onSuccess: () => {
            possibleDialogOpen.value = false;
        },
        onError: (errors) => {
            if (errors.possible_duplicates) {
                void showPossibleStudents();
            }
        },
    });
}

// O formulário passa a «aluno existente»: se o servidor recusar (já o acompanha nesse período), a
// recusa e a ligação ao acompanhamento que existe ficam à vista, na página.
function useExistingStudent(student: PossibleStudent): void {
    form.mode = 'existing';
    form.student = student.ulid;
    searchTerm.value = student.name;
    searchResults.value = [student];
    possibleDialogOpen.value = false;
    post({});
}

const canSubmit = computed(() => {
    if (form.responsibilities.length === 0) {
        return false;
    }

    if (form.mode === 'new') {
        return form.identification_kind === 'pseudonym' || form.identification_text.trim() !== '';
    }

    return form.student !== '' && (!institutional.value || form.professional_id !== '');
});

// ALTERAÇÕES POR GUARDAR: sair desta página com o formulário mexido pergunta primeiro
// (a guarda única da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Novo acompanhamento', submit });
</script>

<template>
    <Head title="Novo acompanhamento" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader
            title="Novo acompanhamento"
            :description="institutional ? 'Atribua um aluno da organização a um profissional.' : 'Escolha o aluno que vai acompanhar.'"
        />

        <AccompanimentTabs current="students" :area="area" />

        <form class="space-y-6" @submit.prevent="submit">
            <!-- 1. O ALUNO -->
            <fieldset class="space-y-4">
                <legend class="text-sm font-semibold">Aluno</legend>

                <div v-if="canCreateStudent" class="flex flex-wrap gap-4" role="radiogroup" aria-label="Que aluno">
                    <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                        <input v-model="form.mode" type="radio" value="existing" class="size-4" />
                        <!-- Sem turmas, os alunos que já tem não são «de uma das minhas turmas». -->
                        {{ classes.length === 0 && hasOwnStudents ? 'Aluno que já acompanho ou tenho' : 'Aluno de uma das minhas turmas' }}
                    </label>
                    <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                        <input v-model="form.mode" type="radio" value="new" class="size-4" />
                        Aluno novo, sem turma
                    </label>
                </div>

                <template v-if="form.mode === 'existing'">
                    <div class="grid gap-2">
                        <Label for="class-picker">Turma</Label>
                        <select
                            id="class-picker"
                            v-model="classUlid"
                            class="h-11 w-full rounded-md border border-border bg-transparent px-3 text-sm"
                            @change="chooseClass"
                        >
                            <option value="">Escolha uma turma…</option>
                            <option v-for="option in classes" :key="option.ulid" :value="option.ulid">
                                {{ option.label }} · {{ option.subject }} · {{ option.academic_year }}
                            </option>
                        </select>
                    </div>

                    <div v-if="institutional" class="grid gap-2">
                        <Label for="code-lookup">Ou o pseudónimo exato do aluno</Label>
                        <div class="flex gap-2">
                            <Input id="code-lookup" v-model="codeTerm" placeholder="ALU-…" class="h-11" @keydown.enter.prevent="lookUp" />
                            <Button type="button" variant="outline" class="min-h-11" @click="lookUp">Procurar</Button>
                        </div>
                    </div>

                    <p v-if="(selectedClass || code) && students.length === 0" class="text-sm text-muted-foreground">
                        Não há alunos para mostrar.
                    </p>

                    <ul v-if="students.length > 0" class="divide-y divide-border rounded-xl border border-border" role="radiogroup" aria-label="Alunos">
                        <li v-for="student in students" :key="student.ulid">
                            <label class="flex min-h-11 cursor-pointer items-center gap-3 px-3 py-2 text-sm">
                                <input v-model="form.student" type="radio" :value="student.ulid" class="size-4" />
                                <span class="font-medium">{{ student.identification }}</span>
                                <span v-if="student.identification !== student.pseudonym" class="font-mono text-xs text-muted-foreground">{{ student.pseudonym }}</span>
                                <span v-if="student.class_number" class="text-xs text-muted-foreground">n.º {{ student.class_number }}</span>
                            </label>
                        </li>
                    </ul>
                    <!-- Conta pessoal: pesquisa entre todos os alunos da conta, com e sem turma. -->
                    <div v-if="!institutional" class="grid gap-2" data-test="own-students-search">
                        <Label for="own-students-search">Ou procure entre os alunos da sua conta</Label>
                        <div class="flex gap-2">
                            <Input
                                id="own-students-search"
                                v-model="searchTerm"
                                placeholder="Nome ou pseudónimo"
                                class="min-h-11"
                                autocomplete="off"
                                @keydown.enter.prevent="searchStudents"
                            />
                            <Button type="button" variant="outline" class="min-h-11" :disabled="searching" @click="searchStudents">Procurar</Button>
                        </div>
                        <p v-if="searchResults !== null && searchResults.length === 0" class="text-sm text-muted-foreground">
                            Nenhum aluno encontrado.
                        </p>
                        <ul v-if="searchResults !== null && searchResults.length > 0" class="divide-y divide-border rounded-xl border border-border" role="radiogroup" aria-label="Alunos encontrados">
                            <li v-for="student in searchResults" :key="student.ulid">
                                <label class="flex min-h-11 cursor-pointer items-center gap-3 px-3 py-2 text-sm">
                                    <input v-model="form.student" type="radio" :value="student.ulid" class="size-4" />
                                    <span class="font-medium">{{ student.name }}</span>
                                    <span v-if="student.name !== student.pseudonym" class="font-mono text-xs text-muted-foreground">{{ student.pseudonym }}</span>
                                    <span class="text-xs text-muted-foreground">{{ student.origins.length ? describeOrigins(student) : 'sem turma' }}</span>
                                </label>
                            </li>
                        </ul>
                    </div>
                    <InputError :message="form.errors.student" />
                    <!-- Já existe um acompanhamento deste profissional a este aluno: em vez de
                         um segundo, acrescenta-se a responsabilidade ao que existe. -->
                    <p v-if="existingAccompaniment" class="text-sm" data-testid="existing-accompaniment">
                        <Link :href="`/acompanhamento/${existingAccompaniment}/condicoes`" class="inline-flex min-h-11 items-center font-medium text-primary underline underline-offset-4">
                            Acrescentar a responsabilidade ao acompanhamento existente
                        </Link>
                    </p>
                </template>

                <template v-else>
                    <div class="grid gap-2" role="radiogroup" aria-label="Como identificar o aluno">
                        <p class="text-sm text-muted-foreground">
                            Escolha como identificar o aluno. O nome nunca é obrigatório: o pseudónimo basta.
                        </p>
                        <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                            <input v-model="form.identification_kind" type="radio" value="pseudonym" class="size-4" />
                            Só o pseudónimo
                        </label>
                        <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                            <input v-model="form.identification_kind" type="radio" value="initials" class="size-4" />
                            Iniciais
                        </label>
                        <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                            <input v-model="form.identification_kind" type="radio" value="name" class="size-4" />
                            Nome
                        </label>
                    </div>
                    <div v-if="form.identification_kind !== 'pseudonym'" class="grid gap-2">
                        <Label for="identification-text">{{ form.identification_kind === 'initials' ? 'Iniciais' : 'Nome' }}</Label>
                        <Input id="identification-text" v-model="form.identification_text" class="h-11" maxlength="120" />
                        <InputError :message="form.errors.identification_text ?? (form.errors as Record<string, string | undefined>).possible_duplicates" />
                    </div>
                </template>
            </fieldset>

            <!-- 2. QUEM ACOMPANHA (só numa instituição) -->
            <fieldset v-if="institutional" class="space-y-2">
                <legend class="text-sm font-semibold">Profissional</legend>
                <select v-model="form.professional_id" class="h-11 w-full rounded-md border border-border bg-transparent px-3 text-sm" aria-label="Profissional">
                    <option value="">Escolha um membro da organização…</option>
                    <option v-for="member in members" :key="member.id" :value="member.id">{{ member.name }}</option>
                </select>
                <InputError :message="form.errors.professional_id" />
            </fieldset>

            <!-- 3. A RESPONSABILIDADE E A VIGÊNCIA -->
            <fieldset class="space-y-4">
                <legend class="text-sm font-semibold">Responsabilidades e datas</legend>
                <ResponsibilityChecklist v-model="form.responsibilities" :options="responsibilities" :error="form.errors.responsibilities" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="starts-on">Início</Label>
                        <Input id="starts-on" v-model="form.starts_on" type="date" class="h-11" />
                        <InputError :message="form.errors.starts_on" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="ends-on">Fim (opcional)</Label>
                        <div class="flex gap-2">
                            <Input id="ends-on" v-model="form.ends_on" type="date" class="h-11" />
                            <Button v-if="form.ends_on" type="button" variant="outline" class="h-11" @click="form.ends_on = ''">Limpar</Button>
                        </div>
                        <InputError :message="form.errors.ends_on" />
                    </div>
                </div>
                <p v-if="defaultDates" class="text-sm text-muted-foreground">
                    Datas propostas pelo calendário do ano letivo {{ defaultDates.label }}. Pode alterá-las; sem data de fim, o acompanhamento fica em curso até ser terminado.
                </p>
            </fieldset>

            <!-- 4. O TEXTO — de quem acompanha, nunca de quem atribui -->
            <fieldset v-if="!institutional" class="space-y-4">
                <legend class="text-sm font-semibold">Texto (opcional)</legend>
                <SensitiveTextHint />
                <div class="grid gap-2">
                    <Label for="purpose">Finalidade da intervenção</Label>
                    <textarea id="purpose" v-model="form.purpose" rows="3" maxlength="1000" class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm" />
                    <InputError :message="form.errors.purpose" />
                </div>
                <ClassGuidanceField v-model="form.shared_note" :rows="3" :error="form.errors.shared_note" />
            </fieldset>

            <PossibleStudentsDialog
                v-model:open="possibleDialogOpen"
                :candidates="possibleStudents"
                :busy="form.processing"
                use-label="Acompanhar este aluno"
                @use="useExistingStudent"
                @create-new="post({ confirm_new: true })"
            />

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing || !canSubmit">Criar acompanhamento</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link href="/acompanhamento/alunos">Cancelar</Link></Button>
            </div>
        </form>
    </div>
</template>

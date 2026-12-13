<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed, ref } from 'vue';
import CollaborationRequestNotice from '@/components/accompaniment/CollaborationRequestNotice.vue';
import SensitiveTextHint from '@/components/accompaniment/SensitiveTextHint.vue';
import CollaborationSections from '@/components/collaboration/CollaborationSections.vue';
import PersonalCollaborationDataNotice from '@/components/collaboration/PersonalCollaborationDataNotice.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { shortDate } from '@/lib/collaborationRequests';

/**
 * Um PEDIDO DIRETO a um colega com quem tem uma relação de colaboração (conta pessoal; docs/
 * colaboracao-entre-contas-pessoais.md, secções 3 e 4).
 *
 * O ALUNO É OPCIONAL. Um pedido de consultoria ou sobre um material não leva identificação
 * nenhuma. Quando é sobre um aluno, viaja só a IDENTIFICAÇÃO MÍNIMA que escrever aqui: a
 * aplicação propõe as iniciais e a turma de um aluno seu, e o texto é seu — reduza-o, troque-o
 * por uma referência combinada, ou retire-o. Nada mais do aluno: nem a ficha, nem a turma,
 * nem registos.
 *
 * ANTES DE ENVIAR, a pré-visualização mostra exatamente o que a outra pessoa vai ler.
 *
 * PREFERÊNCIA INSTITUCIONAL: se os dois são membros da mesma instituição, a página propõe o
 * pedido da instituição — sem o impor.
 */
type Option = { value: string; label: string };
type Relationship = {
    ulid: string;
    name: string;
    since: string;
    closed_account: boolean;
    shared_institutions: { ulid: string; name: string }[];
};

export type Props = {
    relationships: Relationship[];
    selected: string;
    kinds: Option[];
    today: string;
    studentLabelMax: number;
    studentProposals: { label: string; proposal: string }[];
    institution: { name: string } | null;
    /** A frase de minimização (`PersonalCollaboration::DATA_NOTICE`). */
    dataNotice: string;
};

const props = defineProps<Props>();

const initial =
    props.relationships.find(
        (relationship) => relationship.ulid === props.selected,
    )?.ulid ??
    (props.relationships.length === 1 ? props.relationships[0].ulid : '');

const form = useForm({
    relationship: initial,
    kind: '',
    about_student: false,
    student_label: '',
    purpose: '',
    observations: '',
    strategies_tried: '',
    due_on: '',
});

const proposal = ref('');

const colleague = computed(
    () =>
        props.relationships.find(
            (relationship) => relationship.ulid === form.relationship,
        ) ?? null,
);
const kindLabel = computed(
    () => props.kinds.find((kind) => kind.value === form.kind)?.label ?? '—',
);

function propose(value: string): void {
    proposal.value = value;

    if (value !== '') {
        form.student_label = value.slice(0, props.studentLabelMax);
    }
}

function submit(): void {
    form.transform((data) => ({
        relationship: data.relationship,
        kind: data.kind,
        student_label:
            data.about_student && data.student_label.trim() !== ''
                ? data.student_label.trim()
                : null,
        purpose: data.purpose,
        observations: data.observations === '' ? null : data.observations,
        strategies_tried:
            data.strategies_tried === '' ? null : data.strategies_tried,
        due_on: data.due_on === '' ? null : data.due_on,
    })).post('/colaboracao/diretos');
}

/** Muda para a instituição e abre o pedido interno (a preferência institucional). */
function institutional(ulid: string): void {
    router.post(
        '/organizations/switch',
        { organization: ulid },
        { onSuccess: () => router.visit('/colaboracao/pedidos/novo') },
    );
}

useUnsavedForm(form, {
    label: 'Pedido de colaboração direto',
    isDirty: () =>
        form.purpose.trim() !== '' ||
        form.observations.trim() !== '' ||
        form.strategies_tried.trim() !== '' ||
        form.student_label.trim() !== '',
    submit,
    discard: () => {
        form.reset();
        form.clearErrors();
    },
});
</script>

<template>
    <Head title="Novo pedido de colaboração" />

    <div class="mx-auto w-full max-w-2xl space-y-4 p-4">
        <PageHeader
            title="Novo pedido direto"
            description="A um colega com quem colabora, de conta pessoal para conta pessoal."
        />

        <CollaborationSections current="requests" />

        <p
            v-if="institution"
            class="rounded-md border border-blue-300 bg-blue-50 px-3 py-2 text-sm text-blue-950 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-100"
            role="note"
        >
            Está a trabalhar em «{{ institution.name }}». Para o trabalho dessa
            escola, prefira os pedidos da instituição.
        </p>

        <p
            v-if="relationships.length === 0"
            class="rounded-md border border-border bg-muted/40 px-3 py-2 text-sm"
            data-testid="no-relationships"
        >
            Ainda não colabora diretamente com ninguém. Convide um colega em
            <Link
                href="/colaboracao/colegas"
                class="underline underline-offset-4"
                >«Colegas»</Link
            >.
        </p>

        <form
            v-else
            class="space-y-4"
            data-testid="direct-request-form"
            @submit.prevent="submit"
        >
            <div class="grid gap-2">
                <Label for="direct-relationship">Para quem</Label>
                <NativeSelect
                    id="direct-relationship"
                    v-model="form.relationship"
                    class="h-11"
                    required
                    data-testid="direct-relationship"
                >
                    <option value="" disabled>Escolha um colega</option>
                    <option
                        v-for="relationship in relationships"
                        :key="relationship.ulid"
                        :value="relationship.ulid"
                    >
                        {{ relationship.name }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.relationship" />
            </div>

            <div
                v-if="colleague && colleague.shared_institutions.length > 0"
                class="space-y-2 rounded-md border border-blue-300 bg-blue-50 px-3 py-2 text-sm text-blue-950 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-100"
                role="note"
                data-testid="institutional-preference"
            >
                <p>
                    Você e {{ colleague.name }} são membros de
                    {{
                        colleague.shared_institutions
                            .map((organization) => `«${organization.name}»`)
                            .join(', ')
                    }}. Se o pedido é sobre o trabalho dessa escola, prefira o
                    pedido da instituição: tem equipas, responsabilidades e o
                    enquadramento da escola.
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="organization in colleague.shared_institutions"
                        :key="organization.ulid"
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        data-testid="go-institutional"
                        @click="institutional(organization.ulid)"
                    >
                        Fazer o pedido em «{{ organization.name }}»
                    </Button>
                </div>
                <p class="text-xs">
                    Se é sobre o trabalho que tem na sua conta pessoal, pode
                    continuar aqui.
                </p>
            </div>

            <fieldset class="grid gap-2">
                <legend class="text-sm font-medium">Tipo de pedido</legend>
                <NativeSelect
                    id="direct-kind"
                    v-model="form.kind"
                    class="h-11"
                    required
                    aria-label="Tipo de pedido"
                    data-testid="direct-kind"
                >
                    <option value="" disabled>Escolha</option>
                    <option
                        v-for="kind in kinds"
                        :key="kind.value"
                        :value="kind.value"
                    >
                        {{ kind.label }}
                    </option>
                </NativeSelect>
                <InputError :message="form.errors.kind" />
            </fieldset>

            <fieldset class="space-y-2" data-testid="direct-student">
                <legend class="text-sm font-medium">Aluno</legend>
                <div class="grid gap-2 sm:grid-cols-2">
                    <label
                        class="flex min-h-11 items-center gap-3 rounded-md border border-border px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary/5"
                    >
                        <input
                            v-model="form.about_student"
                            type="radio"
                            :value="false"
                            name="about_student"
                            class="size-5"
                            data-testid="direct-no-student"
                        />
                        Sem aluno associado
                    </label>
                    <label
                        class="flex min-h-11 items-center gap-3 rounded-md border border-border px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary/5"
                    >
                        <input
                            v-model="form.about_student"
                            type="radio"
                            :value="true"
                            name="about_student"
                            class="size-5"
                            data-testid="direct-with-student"
                        />
                        Sobre um aluno
                    </label>
                </div>
                <div v-if="form.about_student" class="space-y-2">
                    <div v-if="studentProposals.length > 0" class="grid gap-1">
                        <Label for="direct-proposal"
                            >Propor a partir de um aluno seu (opcional)</Label
                        >
                        <NativeSelect
                            id="direct-proposal"
                            :model-value="proposal"
                            class="h-11"
                            data-testid="direct-proposal"
                            @update:model-value="propose(String($event ?? ''))"
                        >
                            <option value="">Nenhum</option>
                            <option
                                v-for="option in studentProposals"
                                :key="option.label"
                                :value="option.proposal"
                            >
                                {{ option.label }}
                            </option>
                        </NativeSelect>
                    </div>
                    <div class="grid gap-1">
                        <Label for="direct-student-label"
                            >Identificação que a outra pessoa vai ler</Label
                        >
                        <input
                            id="direct-student-label"
                            v-model="form.student_label"
                            type="text"
                            :maxlength="studentLabelMax"
                            placeholder="Por exemplo: A. B. · 7.º B"
                            class="h-11 rounded-md border border-border bg-transparent px-3 text-sm"
                            data-testid="direct-student-label"
                        />
                        <p class="text-xs text-muted-foreground">
                            Use só o mínimo: as iniciais ou uma referência
                            combinada entre os dois, e o ano e a turma se
                            precisar. Nunca o nome completo, o número de
                            processo, a data de nascimento ou contactos. Pode
                            alterá-la depois de enviar.
                        </p>
                        <InputError :message="form.errors.student_label" />
                    </div>
                </div>
            </fieldset>

            <div class="grid gap-2">
                <Label for="direct-purpose">Finalidade</Label>
                <textarea
                    id="direct-purpose"
                    v-model="form.purpose"
                    rows="3"
                    maxlength="2000"
                    required
                    class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm"
                    placeholder="O que pede e para quê."
                    data-testid="direct-purpose"
                />
                <SensitiveTextHint />
                <InputError :message="form.errors.purpose" />
            </div>

            <details
                class="group rounded-lg border border-border"
                :open="
                    form.observations !== '' ||
                    form.strategies_tried !== '' ||
                    form.due_on !== ''
                "
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center justify-between px-3 text-sm font-medium"
                >
                    Mais (opcional): observações, estratégias já tentadas, prazo
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                        aria-hidden="true"
                    />
                </summary>
                <div class="space-y-4 px-3 pb-3">
                    <div class="grid gap-2">
                        <Label for="direct-observations"
                            >Observações relevantes</Label
                        >
                        <textarea
                            id="direct-observations"
                            v-model="form.observations"
                            rows="3"
                            maxlength="2000"
                            class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm"
                        />
                        <InputError :message="form.errors.observations" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="direct-strategies"
                            >Estratégias já tentadas</Label
                        >
                        <textarea
                            id="direct-strategies"
                            v-model="form.strategies_tried"
                            rows="3"
                            maxlength="2000"
                            class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm"
                        />
                        <InputError :message="form.errors.strategies_tried" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="direct-due">Prazo pretendido</Label>
                        <input
                            id="direct-due"
                            v-model="form.due_on"
                            type="date"
                            :min="today"
                            class="h-11 w-48 rounded-md border border-border bg-transparent px-3 text-sm"
                        />
                        <InputError :message="form.errors.due_on" />
                    </div>
                </div>
            </details>

            <section
                class="space-y-2 rounded-lg border border-dashed border-border p-3"
                data-testid="direct-preview"
            >
                <h2 class="text-sm font-medium">
                    O que {{ colleague?.name ?? 'a outra pessoa' }} vai ler
                </h2>
                <dl
                    class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[10rem_1fr]"
                >
                    <dt class="text-muted-foreground">Tipo</dt>
                    <dd>{{ kindLabel }}</dd>
                    <dt class="text-muted-foreground">Aluno</dt>
                    <dd data-testid="preview-student">
                        {{
                            form.about_student &&
                            form.student_label.trim() !== ''
                                ? form.student_label.trim()
                                : 'Sem aluno associado'
                        }}
                    </dd>
                    <dt class="text-muted-foreground">Finalidade</dt>
                    <dd class="whitespace-pre-line">
                        {{ form.purpose.trim() || '—' }}
                    </dd>
                    <template v-if="form.observations.trim() !== ''">
                        <dt class="text-muted-foreground">Observações</dt>
                        <dd class="whitespace-pre-line">
                            {{ form.observations.trim() }}
                        </dd>
                    </template>
                    <template v-if="form.strategies_tried.trim() !== ''">
                        <dt class="text-muted-foreground">
                            Estratégias já tentadas
                        </dt>
                        <dd class="whitespace-pre-line">
                            {{ form.strategies_tried.trim() }}
                        </dd>
                    </template>
                    <template v-if="form.due_on !== ''">
                        <dt class="text-muted-foreground">Prazo</dt>
                        <dd>{{ shortDate(form.due_on) }}</dd>
                    </template>
                </dl>
                <p class="text-xs text-muted-foreground">
                    É só isto. Nenhuma ficha, turma, avaliação ou registo seu
                    chega à outra conta. O aviso por email que a pessoa recebe
                    não leva nada deste texto.
                </p>
            </section>

            <PersonalCollaborationDataNotice :text="dataNotice" />

            <CollaborationRequestNotice />

            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    class="min-h-11"
                    :disabled="form.processing"
                    data-testid="direct-submit"
                    >Enviar pedido</Button
                >
                <Button as-child variant="ghost" class="min-h-11"
                    ><Link href="/colaboracao/colegas">Cancelar</Link></Button
                >
            </div>
        </form>
    </div>
</template>

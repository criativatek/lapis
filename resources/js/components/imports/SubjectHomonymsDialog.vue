<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * Disciplinas com o mesmo nome numa cópia antiga (sem a referência estável nas linhas): para cada
 * conjunto que o restauro não consegue atribuir com segurança — uma turma, ou um perfil com os seus
 * domínios —, o professor indica a disciplina, ou que não o quer restaurar. Só aparece quando há
 * mesmo uma decisão a tomar.
 */
export type SubjectCandidate = {
    key: string;
    ulid: string;
    code: string | null;
    origin: 'file' | 'destination';
    in_destination: boolean;
    destination_classes: string[];
};

export type SubjectSet = {
    key: string;
    automatic: 'existing' | 'elimination' | null;
    choice: string | null;
    classes: {
        label: string;
        academic_year: string | null;
        students: number;
        profile?: string | null;
        profile_key?: string | null;
    }[];
    profiles: {
        key?: string;
        name: string;
        academic_year: string | null;
        classes?: string[];
    }[];
    domains: string[];
    /** Domínios sem o seu perfil: de que perfil e versão são. */
    context?: string[];
    /** A escolha que uma junção impossível desfez (para não a apagar). */
    previous_choice?: string | null;
    /** Um conjunto só de domínios de uma versão anterior não pode ficar de fora. */
    can_skip?: boolean;
};

export type SubjectAmbiguityGroup = {
    key: string;
    name: string;
    candidates: SubjectCandidate[];
    components: SubjectSet[];
    problems?: string[];
    needs_decision: boolean;
};

const SKIP = 'skip';

const props = defineProps<{
    importUlid: string;
    groups: SubjectAmbiguityGroup[];
}>();

const open = defineModel<boolean>('open', { default: false });

const decisionGroups = computed(() =>
    props.groups.filter((group) => group.needs_decision),
);

function initialChoices(): Record<string, Record<string, string>> {
    const choices: Record<string, Record<string, string>> = {};

    for (const group of decisionGroups.value) {
        choices[group.key] = {};

        for (const set of group.components) {
            const known = set.choice ?? set.previous_choice ?? null;

            if (set.automatic === null && known !== null) {
                choices[group.key][set.key] = known;
            }
        }
    }

    return choices;
}

const choices = ref(initialChoices());

// As turmas cuja disciplina foi sugerida pelo perfil e que a professora ainda não mexeu.
const suggested = ref<Record<string, true>>({});

watch(
    () => props.groups,
    () => {
        choices.value = initialChoices();
        // O que veio do servidor já é uma escolha guardada, não uma sugestão.
        suggested.value = {};
    },
);

const pendingCount = computed(
    () =>
        decisionGroups.value.flatMap((group) =>
            group.components.filter(
                (set) =>
                    set.automatic === null &&
                    !choices.value[group.key]?.[set.key],
            ),
        ).length,
);

function candidateLabel(
    group: SubjectAmbiguityGroup,
    candidate: SubjectCandidate,
): string {
    const code = candidate.code
        ? ` (código ${candidate.code})`
        : ' (sem código)';

    return `${group.name}${code}`;
}

function candidateHint(candidate: SubjectCandidate): string {
    if (!candidate.in_destination) {
        return 'Vem nesta cópia; ainda não existe nesta conta.';
    }

    const classes = candidate.destination_classes;
    const where =
        classes.length > 0
            ? ` — turmas ${classes.join(', ')}`
            : ', sem turmas suas';

    return candidate.origin === 'file'
        ? `Vem nesta cópia e já existe nesta conta${where}.`
        : `Já existe nesta conta${where}.`;
}

function studentsLabel(count: number): string {
    return count === 1 ? '1 aluno' : `${count} alunos`;
}

function setTitle(set: SubjectSet): string {
    if (set.classes.length > 0) {
        const labels = set.classes.map((item) => item.label);

        return labels.length === 1
            ? `Turma ${labels[0]}`
            : `Turmas ${labels.join(', ')}`;
    }

    if (set.profiles.length > 0) {
        return `Perfil de avaliação «${set.profiles[0].name}»`;
    }

    if ((set.context ?? []).length > 0) {
        return `Domínios — ${(set.context ?? []).join('; ')}`;
    }

    return `Domínios ${set.domains.join(', ')}`;
}

/**
 * Escolher a disciplina de um perfil sugere a mesma às turmas que o usam e ainda não têm escolha —
 * a professora pode sempre mudá-la (nada se junta por dedução no servidor).
 */

function suggestForClasses(
    group: SubjectAmbiguityGroup,
    set: SubjectSet,
): void {
    const profileKeys = set.profiles
        .map((item) => item.key)
        .filter((key): key is string => Boolean(key));
    const chosen = choices.value[group.key]?.[set.key];

    if (profileKeys.length === 0 || !chosen) {
        return;
    }

    // O perfil fica de fora: as turmas só com a sugestão dele voltam a ficar por escolher.
    if (chosen === SKIP) {
        for (const other of group.components) {
            const usesProfile = other.classes.some(
                (item) =>
                    item.profile_key && profileKeys.includes(item.profile_key),
            );

            if (usesProfile && suggested.value[`${group.key}/${other.key}`]) {
                delete choices.value[group.key][other.key];
                delete suggested.value[`${group.key}/${other.key}`];
            }
        }

        return;
    }

    for (const other of group.components) {
        const usesProfile = other.classes.some(
            (item) =>
                item.profile_key && profileKeys.includes(item.profile_key),
        );
        const untouched =
            !choices.value[group.key][other.key] ||
            suggested.value[`${group.key}/${other.key}`];

        if (other.automatic === null && usesProfile && untouched) {
            choices.value[group.key][other.key] = chosen;
            suggested.value[`${group.key}/${other.key}`] = true;
        }
    }
}

function touched(group: SubjectAmbiguityGroup, set: SubjectSet): void {
    delete suggested.value[`${group.key}/${set.key}`];
}

const form = useForm<{ choices: Record<string, Record<string, string>> }>({
    choices: {},
});

const saveError = computed(
    () =>
        (form.errors as Record<string, string | undefined>).subject_choices ??
        'Não foi possível guardar a correspondência. Reveja as escolhas e tente de novo.',
);

function save(): void {
    form.choices = JSON.parse(JSON.stringify(choices.value));
    form.post(`/data-imports/${props.importUlid}/subject-choices`, {
        preserveScroll: true,
        onSuccess: () => {
            // Uma junção impossível volta com o motivo: a janela fica aberta para o mostrar.
            const hasProblems = decisionGroups.value.some(
                (group) => (group.problems ?? []).length > 0,
            );

            if (!hasProblems) {
                open.value = false;
            }
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[90vh] overflow-y-auto pb-0 sm:max-w-2xl"
            data-test="subject-homonyms-dialog"
        >
            <DialogHeader>
                <DialogTitle>Disciplinas com o mesmo nome</DialogTitle>
                <DialogDescription>
                    Esta cópia foi feita por uma versão anterior e tem mais do
                    que uma disciplina com o mesmo nome. Indique a que
                    disciplina pertence cada turma e cada perfil. Nada é
                    restaurado até decidir, e pode sempre cancelar o restauro.
                </DialogDescription>
            </DialogHeader>

            <section
                v-for="group in decisionGroups"
                :key="group.key"
                class="space-y-4"
                :data-test="`subject-group-${group.key}`"
            >
                <p class="text-sm font-medium">
                    «{{ group.name }}»:
                    {{ group.candidates.length }}
                    {{
                        group.candidates.length === 1
                            ? 'disciplina possível'
                            : 'disciplinas possíveis'
                    }}. Se escolher a mesma disciplina para duas turmas ou
                    perfis, ficam ambos nessa disciplina.
                </p>

                <ul
                    v-if="(group.problems ?? []).length > 0"
                    role="alert"
                    class="space-y-1 rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm"
                    data-test="subject-group-problems"
                >
                    <li v-for="problem in group.problems" :key="problem">
                        {{ problem }}
                    </li>
                </ul>

                <fieldset
                    v-for="set in group.components"
                    :key="set.key"
                    class="space-y-2 rounded-md border p-3"
                    :data-test="`subject-set-${set.key}`"
                >
                    <legend class="px-1 text-sm font-medium">
                        {{ setTitle(set) }}
                    </legend>
                    <p
                        v-if="suggested[`${group.key}/${set.key}`]"
                        class="text-xs text-muted-foreground"
                        data-test="subject-suggested"
                    >
                        Disciplina sugerida pelo perfil que a turma usa; pode
                        mudá-la.
                    </p>
                    <ul class="text-sm text-muted-foreground">
                        <li
                            v-for="item in set.classes"
                            :key="`c-${item.label}`"
                        >
                            <template v-if="set.classes.length > 1"
                                >Turma {{ item.label }}, </template
                            ><template v-if="item.academic_year"
                                >{{ item.academic_year }}, </template
                            >{{ studentsLabel(item.students)
                            }}<template v-if="item.profile"
                                >; usa o perfil «{{ item.profile }}»</template
                            >
                        </li>
                        <li
                            v-for="item in set.profiles"
                            :key="`p-${item.name}`"
                        >
                            <template v-if="set.profiles.length > 1"
                                >Perfil «{{ item.name }}», </template
                            ><template v-if="item.academic_year">{{
                                item.academic_year
                            }}</template
                            ><template v-if="(item.classes ?? []).length > 0"
                                >; usado por
                                {{ (item.classes ?? []).join(', ') }}</template
                            >
                        </li>
                        <li
                            v-if="
                                (set.context ?? []).length > 0 &&
                                set.automatic === null
                            "
                        >
                            Estes domínios são de uma versão deste perfil que
                            usava outra disciplina. Indique qual; não podem
                            ficar de fora.
                        </li>
                        <li v-if="set.domains.length > 0">
                            Domínios: {{ set.domains.join(', ') }}
                        </li>
                    </ul>

                    <p v-if="set.automatic !== null" class="text-sm">
                        Resolvido sem precisar de si:
                        {{
                            set.automatic === 'existing'
                                ? 'estes elementos já existem nesta conta, com a sua disciplina.'
                                : 'é a única disciplina da cópia que só estes elementos podem usar.'
                        }}
                    </p>

                    <div v-else class="space-y-1">
                        <label
                            v-for="candidate in group.candidates"
                            :key="candidate.key"
                            class="flex min-h-11 cursor-pointer items-start gap-2 rounded-md px-2 py-2 hover:bg-muted/60"
                        >
                            <input
                                v-model="choices[group.key][set.key]"
                                type="radio"
                                class="mt-1 size-4 shrink-0"
                                :name="`${group.key}-${set.key}`"
                                :value="candidate.key"
                                @change="
                                    touched(group, set);
                                    suggestForClasses(group, set);
                                "
                                :data-test="`subject-choice-${set.key}-${candidate.key}`"
                            />
                            <span class="text-sm">
                                {{ candidateLabel(group, candidate) }}
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ candidateHint(candidate) }}</span
                                >
                            </span>
                        </label>
                        <label
                            v-if="set.can_skip !== false"
                            class="flex min-h-11 cursor-pointer items-start gap-2 rounded-md px-2 py-2 hover:bg-muted/60"
                        >
                            <input
                                v-model="choices[group.key][set.key]"
                                type="radio"
                                class="mt-1 size-4 shrink-0"
                                :name="`${group.key}-${set.key}`"
                                :value="SKIP"
                                :data-test="`subject-choice-${set.key}-skip`"
                                @change="
                                    touched(group, set);
                                    suggestForClasses(group, set);
                                "
                            />
                            <span class="text-sm">
                                Não restaurar estes elementos
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >Ficam de fora deste restauro; o resto
                                    restaura-se.
                                    <template v-if="set.classes.length > 0"
                                        >Os alunos da turma continuam a ser
                                        restaurados, sem esta turma.</template
                                    ></span
                                >
                            </span>
                        </label>
                    </div>
                </fieldset>
            </section>

            <div
                class="sticky bottom-0 -mx-6 space-y-3 border-t bg-background px-6 py-4"
            >
                <p
                    v-if="form.errors && Object.keys(form.errors).length > 0"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{ saveError }}
                </p>
                <p
                    class="text-sm text-muted-foreground"
                    aria-live="polite"
                    data-test="subject-homonyms-remaining"
                >
                    {{
                        pendingCount === 0
                            ? 'Tudo indicado.'
                            : pendingCount === 1
                              ? 'Falta 1 escolha.'
                              : `Faltam ${pendingCount} escolhas.`
                    }}
                </p>
                <DialogFooter class="gap-2">
                    <Button
                        variant="outline"
                        type="button"
                        @click="open = false"
                        >Fechar</Button
                    >
                    <Button
                        type="button"
                        :disabled="form.processing || pendingCount > 0"
                        data-test="subject-homonyms-save"
                        @click="save"
                    >
                        Guardar a correspondência
                    </Button>
                </DialogFooter>
            </div>
        </DialogContent>
    </Dialog>
</template>

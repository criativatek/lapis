<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { Button } from '@/components/ui/button';
import { withoutYearWord } from '@/lib/gradeLevel';
import {
    currentPath,
    forgetPendingTask,
    rememberPendingTask,
    storageOwner,
} from '@/lib/profileRequirement';
import type { ProfileRequirement } from '@/lib/profileRequirement';
import { SURFACE } from '@/lib/surfaces';

/**
 * «Esta turma ainda não tem perfil de avaliação» — dito onde o professor
 * tropeça nisso, com o porquê e a forma de resolver ali mesmo (F1).
 *
 * Dois modos:
 * - `requirement` vem da página (o formulário do elemento: o servidor já o
 *   descreveu ao abrir a página);
 * - só `classUlid` (as faixas da Pauta, dos Resultados e das Classificações):
 *   pede a mesma descrição a `GET /classes/{ulid}/profile-requirement`.
 *
 * Nunca decide nada sozinho: associar é o `PUT /classes/{ulid}/profile` de
 * sempre, com a policy de sempre, e só se oferece quando a policy o permite.
 * Quem não pode vê quem pode — sem botões que o servidor recusaria.
 */
const props = withDefaults(
    defineProps<{
        requirement?: ProfileRequirement | null;
        classUlid?: string;
        classLabel?: string;
        // O que a falta do perfil impede AQUI: «por isso não há pauta a mostrar».
        consequence: string;
        // O texto da faixa de regresso: «Voltar a criar o elemento de avaliação de 7.º B».
        returnLabel: string;
        // O formulário guarda o que já foi escrito antes de sair para o perfil.
        preservesInput?: boolean;
        // Guarda o que foi escrito antes de sair; devolve se ficou mesmo guardado.
        stash?: (() => boolean) | null;
        // Antes de sair: o formulário pode precisar de uma decisão primeiro
        // (há um texto oferecido que o que está no ecrã substituiria). Devolve
        // true se ficou a perguntar; chama `proceed` quando o professor decidir.
        confirmLeave?: ((proceed: () => void) => boolean) | null;
    }>(),
    {
        requirement: undefined,
        classUlid: undefined,
        classLabel: undefined,
        preservesInput: false,
        stash: null,
        confirmLeave: null,
    },
);

const emit = defineEmits<{
    // A visita para o perfil arrancou mesmo (o «sair sem guardar?» deixou-a
    // passar): o rascunho passa a ser o de uma tarefa em espera.
    (event: 'leave-started'): void;
    // A visita para o perfil acabou. `arrived` false: ficou-se aqui (erro,
    // 403, cancelada) — quem guardou o rascunho volta a proteger o formulário
    // e o rascunho deixa de ser recuperado sozinho (só se oferece).
    (event: 'leave-ended', arrived: boolean): void;
}>();

const page = usePage();
const owner = computed(() =>
    storageOwner(
        (page.props as { auth?: Parameters<typeof storageOwner>[0] }).auth,
    ),
);

const fetched = ref<ProfileRequirement | null>(null);
const loading = ref(false);
const failed = ref(false);
let controller: AbortController | null = null;

// A descrição relida depois de uma recusa: vale até a página trazer outra.
const refreshed = ref<ProfileRequirement | null>(null);
const current = computed<ProfileRequirement | null>(
    () => refreshed.value ?? props.requirement ?? fetched.value,
);
const label = computed(
    () => current.value?.class.label ?? props.classLabel ?? 'Esta turma',
);

async function load(): Promise<void> {
    if (props.requirement !== undefined || !props.classUlid) {
        return;
    }

    controller?.abort();
    controller = new AbortController();
    loading.value = true;
    failed.value = false;

    try {
        const response = await fetch(
            `/classes/${props.classUlid}/profile-requirement`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            },
        );

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        fetched.value = (await response.json()) as ProfileRequirement;
    } catch (error) {
        if ((error as { name?: string }).name !== 'AbortError') {
            failed.value = true;
        }
    } finally {
        loading.value = false;
    }
}

onMounted(load);
watch(() => props.classUlid, load);
watch(
    () => [props.requirement, props.classUlid],
    () => {
        refreshed.value = null;
    },
);

// Depois de o servidor recusar (turma ou versão arquivada entretanto), o que
// está no ecrã já não vale. Lê-se por fora do Inertia: recarregar a página
// daria 403 numa turma arquivada, e o que foi escrito fica como está.
async function refreshAfterRefusal(): Promise<void> {
    const requirement = current.value;

    if (!requirement) {
        return;
    }

    refreshing.value = true;

    try {
        const response = await fetch(
            `/classes/${requirement.class.ulid}/profile-requirement`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );

        if (response.ok) {
            refreshed.value = {
                ...((await response.json()) as ProfileRequirement),
                return_url: requirement.return_url,
            };
        }
    } catch {
        // Sem resposta, fica a mensagem da recusa.
    } finally {
        refreshing.value = false;
    }
}
onBeforeUnmount(() => controller?.abort());

const chosenVersionId = ref<number | null>(null);

watch(
    current,
    (requirement) => {
        if (
            requirement &&
            !requirement.profiles.some(
                (profile) => profile.version_id === chosenVersionId.value,
            )
        ) {
            chosenVersionId.value =
                requirement.sole_profile?.version_id ??
                requirement.profiles[0]?.version_id ??
                null;
        }
    },
    { immediate: true },
);

const chosenProfile = computed(() =>
    current.value?.profiles.find(
        (profile) => profile.version_id === chosenVersionId.value,
    ),
);
const chosenName = computed(() => chosenProfile.value?.name ?? '');

const associating = ref(false);
// Depois de uma recusa, até a turma ser relida: um segundo clique repetia-a.
const refreshing = ref(false);
const associateError = ref<string | null>(null);

// B2: um perfil de outro ano de escolaridade (não ano letivo) pode servir —
// pede-se só uma escolha explícita antes de associar.
const confirmingGradeLevel = ref(false);
const gradeLevelPanel = ref<HTMLElement | null>(null);
const gradeLevelMessage = computed(() => {
    const profile = chosenProfile.value;
    const gradeLevel = withoutYearWord(current.value?.class.grade_level ?? '');

    return profile
        ? `O perfil «${profile.name}» está definido para o ${profile.grade_levels_label ?? ''} ano de escolaridade, e esta turma é do ${gradeLevel} ano. Pode usá-lo na mesma, se for essa a intenção.`
        : '';
});

watch(chosenVersionId, () => {
    confirmingGradeLevel.value = false;
});

// B3: entretanto, outro separador (ou outra pessoa) associou um perfil. Nada
// mudou no servidor; o professor fica a saber e decide.
const conflict = ref<string | null>(null);
const conflictPanel = ref<HTMLElement | null>(null);

function associate(): void {
    if (!current.value || chosenVersionId.value === null || associating.value) {
        return;
    }

    if (chosenProfile.value?.grade_level_mismatch) {
        confirmingGradeLevel.value = true;
        void nextTick(() => gradeLevelPanel.value?.focus());

        return;
    }

    send(false);
}

function send(gradeLevelConfirmed: boolean): void {
    const requirement = current.value;

    if (!requirement || chosenVersionId.value === null || associating.value) {
        return;
    }

    associating.value = true;
    associateError.value = null;

    // preserveState: o formulário do elemento continua tal como está.
    // only: ['errors']: se o servidor recusar (perfil associado entretanto),
    // a página fica como estava — com este aviso e o que já foi escrito —
    // em vez de recarregar já com o outro perfil. Só depois de associar se
    // recarrega tudo, e os domínios (que agora existem) chegam.
    router.put(
        requirement.associate_url,
        {
            assessment_profile_version_id: chosenVersionId.value,
            expected_profile_version:
                requirement.current_profile?.version_ulid ?? null,
            grade_level_confirmed: gradeLevelConfirmed,
        },
        {
            preserveState: true,
            preserveScroll: true,
            only: ['errors'],
            onSuccess: (page) => {
                confirmingGradeLevel.value = false;

                // Uma turma com classificações vai para a migração auditável.
                if (page.url.includes('/profile-migration')) {
                    return;
                }

                router.reload();
            },
            onError: (errors) => {
                const received = errors as Record<string, string | undefined>;

                if (received.expected_profile_version) {
                    confirmingGradeLevel.value = false;
                    conflict.value = received.expected_profile_version;
                    void nextTick(() => conflictPanel.value?.focus());

                    return;
                }

                if (received.grade_level_confirmed) {
                    confirmingGradeLevel.value = true;

                    return;
                }

                confirmingGradeLevel.value = false;
                associateError.value =
                    received.assessment_profile_version_id ??
                    'Não foi possível associar o perfil. Tente de novo.';

                if (received.assessment_profile_version_id) {
                    void refreshAfterRefusal();
                }
            },
            onFinish: () => {
                associating.value = false;
            },
        },
    );
}

// Manter o perfil que a turma já tem: a página recarrega com ele, e o
// formulário (preserveState) fica com o que já foi escrito.
function keepCurrentProfile(): void {
    router.reload({
        onSuccess: () => {
            conflict.value = null;
        },
    });
}

// O rascunho não pôde ser guardado (sessionStorage cheio ou bloqueado): diz-se,
// e o «sair sem guardar?» do formulário continua de guarda.
const draftNotSaved = ref(false);

function leaveFor(url: string, decided = false): void {
    const requirement = current.value;

    if (!requirement) {
        return;
    }

    if (!decided && props.confirmLeave?.(() => leaveFor(url, true))) {
        return;
    }

    const saved = props.preservesInput && props.stash ? props.stash() : false;
    draftNotSaved.value = props.preservesInput && !saved;

    const task = {
        class_ulid: requirement.class.ulid,
        class_label: requirement.class.label,
        return_label: props.returnLabel,
        return_url: requirement.return_url ?? currentPath(),
        has_draft: saved,
    };
    // A tarefa só fica em espera se o professor sair MESMO daqui: grava-se
    // quando a visita arranca (depois de o «sair sem guardar?» a deixar
    // passar) e esquece-se se a visita acabar sem chegar ao destino (403,
    // erro de rede, cancelada).
    let arrived = false;

    router.visit(url, {
        onStart: () => {
            rememberPendingTask(task, owner.value);
            emit('leave-started');
        },
        onSuccess: () => {
            arrived = true;
        },
        onFinish: () => {
            if (!arrived) {
                forgetPendingTask();
            }

            emit('leave-ended', arrived);
        },
    });
}

// Só se promete guardar o que foi escrito quando há uma ação que leva daqui.
const hasAction = computed(() => {
    const requirement = current.value;

    if (!requirement || requirement.has_profile || requirement.archived) {
        return false;
    }

    return requirement.state === 'compatible'
        ? requirement.can_associate
        : requirement.can_manage_profiles;
});

const draftName = computed(() => current.value?.drafts[0]?.name ?? '');
</script>

<template>
    <section
        role="region"
        aria-labelledby="profile-requirement-title"
        data-test="profile-requirement"
        class="space-y-3 rounded-xl border px-4 py-3"
        :class="SURFACE.sky"
    >
        <div class="space-y-1">
            <h2 id="profile-requirement-title" class="text-sm font-semibold">
                {{
                    conflict
                        ? `${label} já tem perfil de avaliação`
                        : `${label} ainda não tem perfil de avaliação`
                }}
            </h2>
            <p v-if="!conflict" class="text-sm text-muted-foreground">
                Os domínios vêm do perfil de avaliação: é ele que diz o que
                conta e quanto pesa cada domínio. Sem perfil, {{ consequence }}.
                <template v-if="preservesInput && hasAction">
                    O que já escreveu aqui fica guardado.</template
                >
            </p>
        </div>

        <p v-if="loading" class="text-sm text-muted-foreground" role="status">
            A ver como se resolve…
        </p>

        <p
            v-else-if="failed"
            class="text-sm text-muted-foreground"
            role="status"
        >
            Não foi possível ver agora as opções.
            <Link
                v-if="classUlid"
                :href="`/classes/${classUlid}`"
                class="font-medium text-primary underline-offset-4 hover:underline"
            >
                Abrir a turma para associar um perfil
            </Link>
        </p>

        <!-- B3: associado entretanto noutro separador. Nada mudou aqui. -->
        <div
            v-else-if="conflict && current"
            ref="conflictPanel"
            tabindex="-1"
            data-test="profile-requirement-conflict"
            class="space-y-2 focus:outline-none"
        >
            <p role="alert" class="text-sm font-medium">
                {{ conflict }}
                <template v-if="preservesInput">
                    O que já escreveu aqui continua igual.</template
                >
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    data-test="profile-requirement-keep"
                    @click="keepCurrentProfile"
                >
                    Manter o perfil atual e continuar
                </Button>
                <Button
                    v-if="current.can_associate"
                    type="button"
                    variant="outline"
                    data-test="profile-requirement-replace"
                    @click="leaveFor(`/classes/${current.class.ulid}`)"
                >
                    Substituir o perfil na página da turma
                </Button>
            </div>
        </div>

        <p
            v-else-if="current?.archived"
            data-test="profile-requirement-who"
            class="text-sm"
        >
            {{ current.who_can_associate }}
        </p>

        <template v-else-if="current && !current.has_profile">
            <!-- a) Há perfil disponível do mesmo ano e disciplina. -->
            <template v-if="current.state === 'compatible'">
                <template v-if="current.can_associate">
                    <div
                        v-if="current.profiles.length > 1"
                        class="grid gap-1.5"
                    >
                        <label
                            for="profile-requirement-choice"
                            class="text-sm font-medium"
                            >Perfil a associar</label
                        >
                        <select
                            id="profile-requirement-choice"
                            v-model="chosenVersionId"
                            class="h-10 rounded-md border border-input bg-background px-3 text-sm"
                        >
                            <option
                                v-for="profile in current.profiles"
                                :key="profile.version_id"
                                :value="profile.version_id"
                            >
                                {{ profile.name }}
                            </option>
                        </select>
                    </div>
                    <div
                        v-if="confirmingGradeLevel"
                        ref="gradeLevelPanel"
                        tabindex="-1"
                        data-test="profile-requirement-grade-level"
                        class="space-y-2 focus:outline-none"
                    >
                        <p role="alert" class="text-sm font-medium">
                            {{ gradeLevelMessage }}
                        </p>
                        <div class="flex flex-wrap items-center gap-2">
                            <Button
                                type="button"
                                data-test="profile-requirement-grade-level-confirm"
                                :disabled="associating || refreshing"
                                @click="send(true)"
                            >
                                {{ associating ? 'A associar…' : 'Associar na mesma' }}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                data-test="profile-requirement-grade-level-cancel"
                                :disabled="associating || refreshing"
                                @click="confirmingGradeLevel = false"
                            >
                                Não associar
                            </Button>
                        </div>
                    </div>
                    <div v-else class="flex flex-wrap items-center gap-2">
                        <Button
                            type="button"
                            data-test="profile-requirement-associate"
                            :disabled="
                                associating ||
                                refreshing ||
                                chosenVersionId === null
                            "
                            @click="associate"
                        >
                            {{
                                associating
                                    ? 'A associar…'
                                    : `Associar «${chosenName}» a esta turma e continuar`
                            }}
                        </Button>
                    </div>
                </template>
                <p v-else data-test="profile-requirement-who" class="text-sm">
                    {{
                        current.profiles.length === 1
                            ? `Já existe o perfil «${current.profiles[0].name}» para esta turma.`
                            : 'Já existem perfis para esta turma.'
                    }}
                    {{ current.who_can_associate }}
                </p>
            </template>

            <!-- b) Só há perfis em preparação. -->
            <template v-else-if="current.state === 'in_preparation'">
                <p class="text-sm">
                    {{
                        current.drafts.length === 1
                            ? `O perfil «${draftName}» ainda está em preparação.`
                            : `Há ${current.drafts.length} perfis ainda em preparação.`
                    }}
                    Só um perfil disponível pode ser usado por uma turma.
                </p>
                <template v-if="current.can_manage_profiles">
                    <p class="text-sm text-muted-foreground">
                        Em Perfis de avaliação, use «Tornar disponível». Depois
                        voltamos aqui{{
                            preservesInput ? ', com o que já escreveu' : ''
                        }}.
                    </p>
                    <Button
                        type="button"
                        data-test="profile-requirement-drafts"
                        @click="leaveFor(current.profiles_url)"
                    >
                        {{
                            current.drafts.length === 1
                                ? `Tornar «${draftName}» disponível`
                                : 'Tornar um perfil disponível'
                        }}
                    </Button>
                </template>
                <p v-else data-test="profile-requirement-who" class="text-sm">
                    {{ current.who_can_manage }}
                </p>
            </template>

            <!-- c) Não há perfil nenhum. -->
            <template v-else>
                <template v-if="current.can_manage_profiles">
                    <p class="text-sm text-muted-foreground">
                        Crie o perfil para o ano letivo e a disciplina desta
                        turma. Quando o tornar disponível, voltamos aqui{{
                            preservesInput ? ', com o que já escreveu' : ''
                        }}.
                    </p>
                    <Button
                        type="button"
                        data-test="profile-requirement-create"
                        @click="leaveFor(current.create_profile_url)"
                    >
                        Criar o perfil de avaliação
                    </Button>
                </template>
                <p v-else data-test="profile-requirement-who" class="text-sm">
                    {{ current.who_can_manage }}
                </p>
            </template>
        </template>
        <p
            v-if="associateError"
            class="text-sm text-destructive"
            role="alert"
        >
            {{ associateError }}
        </p>
        <p
            v-if="draftNotSaved"
            role="alert"
            data-test="profile-requirement-draft-not-saved"
            class="text-sm font-medium text-destructive"
        >
            Não foi possível guardar neste separador o que já escreveu. Se sair
            agora, perde-o: use primeiro «Guardar e continuar depois».
        </p>
    </section>
</template>

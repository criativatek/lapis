<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import {
    cancelPendingTask,
    currentPath,
    forgetPendingTask,
    pendingTask,
    samePath,
} from '@/lib/profileRequirement';
import type { PendingTask, ProfileRequirement } from '@/lib/profileRequirement';

/**
 * A faixa de regresso (F1): o professor saiu do elemento de avaliação (ou da
 * Pauta, dos Resultados…) para criar ou tornar disponível o perfil da turma, e
 * esta faixa lembra-lhe para onde volta e que o que escreveu está guardado.
 *
 * Quando o perfil já está disponível e é o único compatível, oferece associá-lo
 * e voltar num só gesto — o mesmo `PUT /classes/{ulid}/profile` de sempre, e só
 * se a policy o permitir (o servidor diz `can_associate`). Nada acontece sem o
 * clique do professor.
 *
 * Vive na pilha de faixas do topo (AppBanners). Sem tarefa pendente no
 * separador, não pergunta nada ao servidor nem mostra nada.
 */
const task = ref<PendingTask | null>(null);
const requirement = ref<ProfileRequirement | null>(null);
const working = ref(false);
const error = ref<string | null>(null);
let controller: AbortController | null = null;

async function refresh(): Promise<void> {
    task.value = pendingTask();
    error.value = null;

    if (task.value === null) {
        requirement.value = null;

        return;
    }

    // De volta à tarefa: a faixa já cumpriu o seu papel.
    if (samePath(currentPath(), task.value.return_url)) {
        forgetPendingTask();
        task.value = null;
        requirement.value = null;

        return;
    }

    controller?.abort();
    controller = new AbortController();

    try {
        const response = await fetch(
            `/classes/${task.value.class_ulid}/profile-requirement`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            },
        );

        requirement.value = response.ok
            ? ((await response.json()) as ProfileRequirement)
            : null;
    } catch {
        // Sem resposta, a faixa continua a oferecer «Voltar agora».
        requirement.value = null;
    }
}

let stopListening: (() => void) | null = null;

onMounted(() => {
    void refresh();
    stopListening = router.on('navigate', () => {
        void refresh();
    });
});

onBeforeUnmount(() => {
    stopListening?.();
    controller?.abort();
});

const guarantee = computed(() =>
    task.value?.has_draft ? ' — o que escreveu está guardado' : '',
);

// Pronto a associar num gesto: perfil único, permitido pela policy.
const oneStep = computed(
    () =>
        requirement.value !== null &&
        !requirement.value.has_profile &&
        requirement.value.state === 'compatible' &&
        requirement.value.can_associate &&
        requirement.value.sole_profile !== null,
);

const ready = computed(
    () =>
        requirement.value?.has_profile === true ||
        requirement.value?.state === 'compatible',
);

function goBack(): void {
    if (task.value === null) {
        return;
    }

    router.visit(task.value.return_url);
}

function associateAndGoBack(): void {
    const pending = task.value;
    const current = requirement.value;

    if (
        pending === null ||
        current === null ||
        current.sole_profile === null ||
        working.value
    ) {
        return;
    }

    working.value = true;
    error.value = null;

    router.put(
        current.associate_url,
        { assessment_profile_version_id: current.sole_profile.version_id },
        {
            preserveScroll: true,
            onSuccess: (page) => {
                // Uma turma com classificações não troca de perfil em silêncio:
                // o servidor manda-a para a migração auditável — fica-se lá.
                if (page.url.includes('/profile-migration')) {
                    return;
                }

                router.visit(pending.return_url);
            },
            onError: (errors) => {
                error.value =
                    (errors as Record<string, string | undefined>)
                        .assessment_profile_version_id ??
                    'Não foi possível associar o perfil. Tente de novo.';
            },
            onFinish: () => {
                working.value = false;
            },
        },
    );
}

function cancel(): void {
    if (
        task.value?.has_draft &&
        !window.confirm(
            'Cancelar esta tarefa descarta o que tinha escrito no elemento de avaliação. Continuar?',
        )
    ) {
        return;
    }

    cancelPendingTask();
    task.value = null;
    requirement.value = null;
}
</script>

<template>
    <div
        v-if="task"
        role="region"
        aria-label="Tarefa em espera"
        data-test="profile-return-banner"
        class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1.5 bg-blue-600 px-4 py-1.5 text-center text-sm font-medium text-blue-50"
    >
        <template v-if="oneStep && requirement?.sole_profile">
            <span
                >«{{ requirement.sole_profile.name }}» já está disponível: ao
                voltar, fica associado a {{ task.class_label }}.</span
            >
            <button
                type="button"
                data-test="profile-return-associate"
                class="rounded bg-blue-50/15 px-2 py-0.5 hover:bg-blue-50/25 disabled:opacity-60"
                :disabled="working"
                @click="associateAndGoBack"
            >
                {{
                    working ? 'A associar…' : `${task.return_label}${guarantee}`
                }}
            </button>
        </template>
        <template v-else-if="ready">
            <button
                type="button"
                data-test="profile-return-back"
                class="rounded bg-blue-50/15 px-2 py-0.5 hover:bg-blue-50/25"
                @click="goBack"
            >
                {{ task.return_label }}{{ guarantee }}
            </button>
        </template>
        <template v-else>
            <span>
                Depois de tornar o perfil disponível, voltamos a
                {{ task.class_label }}.<template v-if="task.has_draft">
                    O que escreveu está guardado.</template
                >
            </span>
            <button
                type="button"
                data-test="profile-return-back"
                class="rounded bg-blue-50/15 px-2 py-0.5 hover:bg-blue-50/25"
                @click="goBack"
            >
                Voltar agora
            </button>
        </template>
        <button
            type="button"
            data-test="profile-return-cancel"
            class="underline-offset-4 hover:underline"
            @click="cancel"
        >
            Cancelar
        </button>
        <span v-if="error" role="alert" class="w-full">{{ error }}</span>
    </div>
</template>

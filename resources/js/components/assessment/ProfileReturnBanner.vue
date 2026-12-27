<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    cancelPendingTask,
    currentPath,
    destinationOf,
    forgetPendingTask,
    pendingTask,
    samePath,
    storageOwner,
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
 * separador, não pergunta nada ao servidor nem mostra nada. Volta a perguntar
 * a cada navegação E a cada visita bem-sucedida: «Tornar disponível» é um POST
 * que redireciona para a mesma lista, e sem `success` a faixa ficava parada
 * até ao F5.
 */
const page = usePage();
const owner = computed(() =>
    storageOwner(
        (page.props as { auth?: Parameters<typeof storageOwner>[0] }).auth,
    ),
);
const task = ref<PendingTask | null>(null);
const requirement = ref<ProfileRequirement | null>(null);
const working = ref(false);
const error = ref<string | null>(null);
// B2 recebido no clique: o ano de escolaridade da turma mudou entre a descrição
// e o clique. Esta versão deixa de se associar num gesto (repetir dava o mesmo
// erro); volta-se ao formulário, onde se pede a escolha explícita.
const gradeLevelRefusedFor = ref<number | null>(null);
let controller: AbortController | null = null;

async function refresh(): Promise<void> {
    task.value = pendingTask(owner.value);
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

const stopListening: Array<() => void> = [];

onMounted(() => {
    void refresh();
    // `navigate` e `success` chegam os dois na mesma visita, com a mesma
    // página: pergunta-se uma vez por página (um POST que volta ao mesmo URL
    // traz uma página nova, e por isso volta a perguntar).
    let lastPage: unknown = null;
    const onVisit = (event: { detail: { page: unknown } }): void => {
        if (event.detail.page === lastPage) {
            return;
        }

        lastPage = event.detail.page;
        void refresh();
    };

    stopListening.push(
        router.on('navigate', onVisit),
        router.on('success', onVisit),
    );
});

onBeforeUnmount(() => {
    stopListening.forEach((stop) => stop());
    stopListening.length = 0;
    controller?.abort();
});

const guarantee = computed(() =>
    task.value?.has_draft ? ' — o que escreveu está guardado' : '',
);

// Pronto a associar num gesto: perfil único, permitido pela policy. Um perfil
// de outro ano de escolaridade (B2) não se associa num gesto: volta-se ao
// formulário, onde se pede a escolha explícita.
const oneStep = computed(
    () =>
        requirement.value !== null &&
        !requirement.value.has_profile &&
        requirement.value.state === 'compatible' &&
        requirement.value.can_associate &&
        requirement.value.sole_profile !== null &&
        requirement.value.sole_profile.grade_level_mismatch !== true &&
        requirement.value.sole_profile.version_id !==
            gradeLevelRefusedFor.value,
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
        {
            assessment_profile_version_id: current.sole_profile.version_id,
            // B3: o que esta faixa viu; se entretanto mudou, nada muda.
            expected_profile_version:
                current.current_profile?.version_ulid ?? null,
        },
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
                const received = errors as Record<string, string | undefined>;

                if (received.grade_level_confirmed !== undefined) {
                    gradeLevelRefusedFor.value =
                        current.sole_profile?.version_id ?? null;
                    error.value = received.grade_level_confirmed;

                    return;
                }

                const refusal =
                    received.expected_profile_version ??
                    received.assessment_profile_version_id;

                // O que a faixa oferecia já não vale: volta a perguntar ao
                // servidor, para não repetir o mesmo pedido recusado.
                if (refusal !== undefined) {
                    void refresh();
                }

                // Depois do `refresh`, que limpa o erro anterior.
                error.value =
                    refusal ??
                    'Não foi possível associar o perfil. Tente de novo.';
            },
            onFinish: () => {
                working.value = false;
            },
        },
    );
}

const destination = computed(() =>
    task.value ? destinationOf(task.value.return_label) : '',
);

// Cancelar com um rascunho guardado pede confirmação no diálogo da aplicação.
const confirmOpen = ref(false);

function cancel(): void {
    if (task.value?.has_draft) {
        confirmOpen.value = true;

        return;
    }

    confirmCancel();
}

function confirmCancel(): void {
    confirmOpen.value = false;
    cancelPendingTask(owner.value);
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
                class="rounded bg-white px-2 py-0.5 font-semibold text-blue-700 hover:bg-blue-50 focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-blue-600 focus-visible:outline-none disabled:opacity-80"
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
                class="rounded bg-white px-2 py-0.5 font-semibold text-blue-700 hover:bg-blue-50 focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-blue-600 focus-visible:outline-none"
                @click="goBack"
            >
                {{ task.return_label }}{{ guarantee }}
            </button>
        </template>
        <template v-else>
            <span>
                Depois de tornar o perfil disponível, voltamos
                {{ destination }}.<template v-if="task.has_draft">
                    O que escreveu está guardado.</template
                >
            </span>
            <button
                type="button"
                data-test="profile-return-back"
                class="rounded bg-white px-2 py-0.5 font-semibold text-blue-700 hover:bg-blue-50 focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-blue-600 focus-visible:outline-none"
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

    <Dialog v-model:open="confirmOpen">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Cancelar esta tarefa?</DialogTitle>
                <DialogDescription>
                    O que tinha escrito no elemento de avaliação de
                    {{ task?.class_label }} é descartado deste separador. O
                    perfil de avaliação não muda.
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <Button
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    variant="outline"
                    @click="confirmOpen = false"
                    >Continuar a tarefa</Button
                >
                <Button
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    data-test="profile-return-confirm-cancel"
                    @click="confirmCancel"
                    >Cancelar e descartar</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

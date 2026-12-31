<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Share2 } from '@lucide/vue';
import { computed, nextTick, ref, useId, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import ShareWithAccountForm from './ShareWithAccountForm.vue';
import type { AccountSharing } from './ShareWithAccountForm.vue';

export type InstrumentSharing = {
    colleagues: Array<{ id: number; name: string }>;
    shares: Array<{
        ulid: string;
        recipient_id: number;
        recipient_name: string;
        shared_on: string;
    }>;
};

type PageWrite = (done: () => void) => void;

const props = defineProps<{
    instrumentUlid: string;
    // Com colegas da escola: com quantos está partilhado (só quando o modo se oferece).
    summary?: { count: number } | null;
    // A lista de colegas e de partilhas, lida ao abrir o diálogo (prop opcional do servidor).
    sharing?: InstrumentSharing | null;
    // Com outros utilizadores do Lapispro: quantas partilhas contam (só quando o modo se oferece).
    // `invites_without_account` só vem com os convites a quem não tem conta ligados.
    accountSummary?: {
        count: number;
        invites_without_account?: boolean;
    } | null;
    // A lista das partilhas com outras contas, lida ao abrir esse modo (prop opcional do servidor).
    accountSharing?: AccountSharing | null;
    // A fila de gravações da grelha: partilhar, retirar e ler a lista esperam pela gravação em
    // curso, e a gravação seguinte espera por elas (nenhum pedido cancela outro).
    schedule?: (write: PageWrite) => void;
}>();

/**
 * «Partilhar»: dois modos, cada um dizendo o que o outro vê.
 *  - «Com colegas desta escola»: escolher colegas e ver/retirar as partilhas; o colega vê a VERSÃO
 *    ATUAL enquanto a partilha valer. Só numa instituição.
 *  - «Com outro utilizador do Lapispro» (ShareWithAccountForm): por email, a contas de qualquer
 *    escola; a pessoa recebe uma FOTOGRAFIA do momento do envio. Só com a funcionalidade ligada.
 * Só a estrutura viaja (o servidor nunca envia alunos nem resultados). Na escola, retirar não pede
 * confirmação: volta-se a partilhar com um gesto. Com outra conta pede (ConsequenceConfirmDialog, em
 * ShareWithAccountForm): retirar apaga a fotografia de imediato e, se ainda não foi aceite, conta na
 * regra de repetição.
 */
const hasSchool = computed(() => !!props.summary);
const hasAccount = computed(() => !!props.accountSummary);
const invitesWithoutAccount = computed(
    () => props.accountSummary?.invites_without_account === true,
);
const mode = ref<'school' | 'account'>(props.summary ? 'school' : 'account');
const open = ref(false);
const selected = ref<number[]>([]);
const filter = ref('');
const error = ref<string | null>(null);
const sending = ref(false);
const loading = ref(false);
const loadFailed = ref(false);
const revoking = ref<string | null>(null);
const removed = ref<Set<string>>(new Set());
const filterId = useId();
const errorId = useId();
const titleId = useId();

const FILTER_FROM = 8;

function enqueue(write: PageWrite): void {
    if (props.schedule) {
        props.schedule(write);

        return;
    }

    write(() => {});
}

// A última lista lida: a página recarregada depois de partilhar ou retirar não a traz, e o diálogo
// não deve piscar enquanto a volta a ler.
const cached = ref<InstrumentSharing | null>(null);
watch(
    () => props.sharing,
    (value) => {
        if (value) {
            cached.value = value;
        }
    },
    { immediate: true },
);
const panel = computed<InstrumentSharing | null>(
    () => props.sharing ?? cached.value,
);
const shares = computed(() =>
    (panel.value?.shares ?? []).filter(
        (share) => !removed.value.has(share.ulid),
    ),
);
const sharedIds = computed(
    () => new Set(shares.value.map((share) => share.recipient_id)),
);
const available = computed(() =>
    (panel.value?.colleagues ?? []).filter(
        (colleague) => !sharedIds.value.has(colleague.id),
    ),
);
const visible = computed(() => {
    const needle = filter.value.trim().toLocaleLowerCase('pt-PT');

    return needle === ''
        ? available.value
        : available.value.filter((colleague) =>
              colleague.name.toLocaleLowerCase('pt-PT').includes(needle),
          );
});

const triggerLabel = computed(() => {
    if (hasAccount.value) {
        const total = (props.summary?.count ?? 0) + (props.accountSummary?.count ?? 0);

        return total === 0
            ? 'Partilhar'
            : total === 1
              ? 'Partilhado com 1 pessoa'
              : `Partilhado com ${total} pessoas`;
    }

    const count = props.summary?.count ?? 0;

    return count === 0
        ? 'Partilhar com um colega'
        : count === 1
          ? 'Partilhado com 1 colega'
          : `Partilhado com ${count} colegas`;
});

function load(): void {
    if (mode.value === 'account') {
        loadAccount();

        return;
    }

    loading.value = true;
    loadFailed.value = false;
    enqueue((done) => {
        // Só um sucesso conta: um erro do servidor, a rede ou um pedido cancelado dão a mensagem
        // com «Tentar de novo».
        let succeeded = false;

        router.reload({
            only: ['sharing'],
            onSuccess: () => {
                succeeded = true;
                removed.value = new Set();
            },
            onFinish: () => {
                loading.value = false;
                loadFailed.value = !succeeded;
                done();
            },
        });
    });
}

// O modo «Com outro utilizador do Lapispro» lê só a sua lista; a recarga da página não a traz.
const accountLoaded = ref<AccountSharing | null>(null);
watch(
    () => props.accountSharing,
    (value) => {
        if (value) {
            accountLoaded.value = value;
        }
    },
    { immediate: true },
);

function loadAccount(): void {
    enqueue((done) => {
        router.reload({
            only: ['accountSharing'],
            onFinish: () => done(),
        });
    });
}

watch(open, (isOpen) => {
    if (isOpen) {
        selected.value = [];
        filter.value = '';
        error.value = null;
        load();
    }
});

watch(mode, () => {
    if (open.value) {
        error.value = null;
        load();
    }
});

function formatDate(iso: string): string {
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
}

function firstError(errors: Record<string, string>): string {
    return (
        errors.recipients ??
        Object.values(errors)[0] ??
        'Não foi possível partilhar. Tente novamente.'
    );
}

function share(): void {
    if (selected.value.length === 0 || sending.value) {
        return;
    }

    const recipients = [...selected.value];
    sending.value = true;
    error.value = null;
    enqueue((done) =>
        router.post(
            `/instruments/${props.instrumentUlid}/partilhas`,
            { recipients },
            {
                preserveScroll: true,
                onSuccess: () => {
                    open.value = false;
                },
                onError: (errors) => {
                    error.value = firstError(errors as Record<string, string>);
                },
                onFinish: () => {
                    sending.value = false;
                    done();
                },
            },
        ),
    );
}

function focusTitle(): void {
    void nextTick(() => document.getElementById(titleId)?.focus());
}

function revoke(shareUlid: string): void {
    if (revoking.value !== null) {
        return;
    }

    revoking.value = shareUlid;
    enqueue((done) =>
        router.delete(
            `/instruments/${props.instrumentUlid}/partilhas/${shareUlid}`,
            {
                preserveScroll: true,
                onSuccess: () => {
                    // A linha sai já, e o foco vai para o título do diálogo, que fica.
                    removed.value = new Set([...removed.value, shareUlid]);
                    focusTitle();
                },
                onFinish: () => {
                    revoking.value = null;
                    done();

                    // A lista volta a ler-se do servidor (a página recarregada não a traz).
                    if (open.value) {
                        load();
                    }
                },
            },
        ),
    );
}
</script>

<template>
    <Button
        type="button"
        variant="ghost"
        size="sm"
        class="min-h-11 px-2 text-sm font-normal text-muted-foreground sm:min-h-8"
        data-testid="share-instrument"
        @click="open = true"
    >
        <Share2 class="size-4" aria-hidden="true" />
        {{ triggerLabel }}
    </Button>

    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-lg">
            <DialogHeader class="space-y-2">
                <DialogTitle
                    :id="titleId"
                    tabindex="-1"
                    class="outline-none"
                    data-testid="share-title"
                >
                    {{ hasAccount ? 'Partilhar' : 'Partilhar com um colega' }}
                </DialogTitle>
                <fieldset
                    v-if="hasSchool && hasAccount"
                    class="flex flex-wrap gap-2"
                    data-testid="share-mode"
                >
                    <legend class="sr-only">Com quem partilhar</legend>
                    <label
                        class="flex min-h-11 cursor-pointer items-center gap-2 rounded-md border border-border px-3 text-sm"
                        :class="mode === 'school' ? 'border-blue-600 bg-blue-50 dark:bg-blue-950' : ''"
                    >
                        <input v-model="mode" type="radio" value="school" class="accent-blue-600" data-testid="share-mode-school" />
                        Com colegas desta escola
                    </label>
                    <label
                        class="flex min-h-11 cursor-pointer items-center gap-2 rounded-md border border-border px-3 text-sm"
                        :class="mode === 'account' ? 'border-blue-600 bg-blue-50 dark:bg-blue-950' : ''"
                    >
                        <input v-model="mode" type="radio" value="account" class="accent-blue-600" data-testid="share-mode-account" />
                        Com outro utilizador do Lapispro
                    </label>
                </fieldset>
                <DialogDescription v-if="mode === 'account'">
                    <strong class="font-semibold text-foreground">Só a estrutura é partilhada; nenhum dado de alunos.</strong>
                    <template v-if="invitesWithoutAccount"
                        >Com qualquer professor, de qualquer escola, com ou sem
                        conta no Lapispro.</template
                    >
                    <template v-else
                        >Com qualquer professor com conta no Lapispro, de
                        qualquer escola.</template
                    >
                </DialogDescription>
                <DialogDescription v-else>
                    <strong
                        class="font-semibold text-foreground"
                        data-testid="share-notice"
                        >Só a estrutura é partilhada; nenhum dado de
                        alunos.</strong
                    >
                    Confirme que o título, os conteúdos e os critérios não
                    referem alunos. O colega vê a versão atual deste elemento ao
                    criar um elemento numa turma sua, e copia-a quando quiser.
                </DialogDescription>
            </DialogHeader>

            <ShareWithAccountForm
                v-if="mode === 'account'"
                :instrument-ulid="instrumentUlid"
                :account-sharing="accountSharing ?? accountLoaded"
                :invites-without-account="invitesWithoutAccount"
                :schedule="schedule"
                @sent="open = false"
                @revoked="load"
            />

            <template v-if="mode === 'school'">
            <p
                v-if="loading && !panel"
                class="text-sm text-muted-foreground"
                role="status"
                data-testid="share-loading"
            >
                A carregar os colegas da escola…
            </p>
            <p
                v-if="loadFailed"
                class="text-sm"
                role="alert"
                data-testid="share-load-failed"
            >
                Não foi possível ler os colegas da escola.
                <Button
                    type="button"
                    variant="link"
                    class="h-auto p-0"
                    @click="load"
                    >Tentar de novo</Button
                >
            </p>

            <template v-if="panel">
                <fieldset
                    v-if="available.length > 0"
                    class="space-y-3"
                    data-testid="share-colleagues-group"
                >
                    <legend class="mb-3 text-sm font-medium">
                        Colegas da escola
                    </legend>
                    <div
                        v-if="available.length > FILTER_FROM"
                        class="grid gap-1.5"
                    >
                        <label
                            :for="filterId"
                            class="text-xs text-muted-foreground"
                            >Procurar colega</label
                        >
                        <Input
                            :id="filterId"
                            v-model="filter"
                            type="search"
                            autocomplete="off"
                            data-testid="share-filter"
                        />
                    </div>
                    <ul
                        class="max-h-64 space-y-1 overflow-y-auto rounded-md border border-border p-1"
                        data-testid="share-colleagues"
                    >
                        <li v-for="colleague in visible" :key="colleague.id">
                            <label
                                class="flex min-h-11 cursor-pointer items-center gap-3 rounded px-2 text-sm hover:bg-muted/60"
                            >
                                <input
                                    v-model="selected"
                                    type="checkbox"
                                    class="size-4 accent-blue-600"
                                    :value="colleague.id"
                                    :aria-describedby="
                                        error ? errorId : undefined
                                    "
                                    data-testid="share-colleague"
                                />
                                <span>{{ colleague.name }}</span>
                            </label>
                        </li>
                        <li
                            v-if="visible.length === 0"
                            class="px-2 py-3 text-sm text-muted-foreground"
                        >
                            Nenhum colega com esse nome.
                        </li>
                    </ul>
                </fieldset>
                <p
                    v-else
                    class="text-sm text-muted-foreground"
                    data-testid="share-all-done"
                >
                    Já está partilhado com todos os colegas da escola.
                </p>

                <p
                    v-if="error"
                    :id="errorId"
                    class="text-sm text-destructive"
                    role="alert"
                    data-testid="share-error"
                >
                    {{ error }}
                </p>

                <section
                    v-if="shares.length > 0"
                    class="space-y-2"
                    aria-labelledby="share-current-heading"
                >
                    <h3 id="share-current-heading" class="text-sm font-medium">
                        Partilhas
                    </h3>
                    <ul
                        class="divide-y divide-border rounded-md border border-border"
                        data-testid="share-list"
                    >
                        <li
                            v-for="item in shares"
                            :key="item.ulid"
                            class="flex flex-wrap items-center justify-between gap-2 px-3 py-1.5"
                        >
                            <span class="text-sm">
                                {{ item.recipient_name }}
                                <span class="text-xs text-muted-foreground"
                                    >· desde
                                    {{ formatDate(item.shared_on) }}</span
                                >
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="min-h-11 sm:min-h-8"
                                :disabled="revoking !== null"
                                :aria-label="`Retirar a partilha com ${item.recipient_name}`"
                                data-testid="share-revoke"
                                @click="revoke(item.ulid)"
                            >
                                Retirar
                            </Button>
                        </li>
                    </ul>
                    <p class="text-xs text-muted-foreground">
                        Retirar tira o elemento da lista do colega. As cópias
                        que já fez continuam a ser dele.
                    </p>
                </section>
            </template>
            </template>

            <DialogFooter class="gap-2">
                <Button
                    type="button"
                    variant="secondary"
                    class="min-h-11 sm:min-h-9"
                    @click="open = false"
                >
                    Fechar
                </Button>
                <Button
                    v-if="mode === 'school' && panel && available.length > 0"
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    :disabled="selected.length === 0 || sending"
                    data-testid="share-submit"
                    @click="share"
                >
                    {{
                        selected.length > 1
                            ? `Partilhar com ${selected.length} colegas`
                            : 'Partilhar'
                    }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

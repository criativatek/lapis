<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, nextTick, ref, useId, watch } from 'vue';
import ConsequenceConfirmDialog from '@/components/collaboration/ConsequenceConfirmDialog.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { revokeConsequences, sentStatusLine } from '@/lib/materialSharing';

export type AccountShareRow = {
    ulid: string;
    title: string;
    status: 'pending' | 'accepted' | 'ended';
    status_label: string;
    recipient: string | null;
    sent_on: string;
    can_revoke: boolean;
    // Até quando espera resposta, e a partir de quando se pode voltar a enviar depois de retirar.
    waiting_until?: string | null;
    revoke_repeat_from?: string | null;
};

export type AccountSharing = {
    shares: AccountShareRow[];
    message_max: number;
};

type PreviewContent = {
    title: string;
    subject_label: string | null;
    total_points: number | null;
    allow_bonus: boolean;
    items: Array<{
        code: string;
        label: string | null;
        points_possible: number | null;
        is_bonus: boolean;
        criterion_note: string | null;
        domains: Array<{ name: string; allocation_percent: number }>;
    }>;
};

type PageWrite = (done: () => void) => void;

const props = defineProps<{
    instrumentUlid: string;
    // A lista das partilhas deste elemento com outras contas (prop opcional do servidor).
    accountSharing?: AccountSharing | null;
    // Com os convites a quem não tem conta ligados: a pessoa não precisa de ter conta.
    invitesWithoutAccount?: boolean;
    schedule?: (write: PageWrite) => void;
}>();

const emit = defineEmits<{ sent: []; revoked: [] }>();

/**
 * «Com outro utilizador do Lapispro»: o endereço, uma mensagem facultativa, a PRÉ-VISUALIZAÇÃO do
 * que a pessoa vai receber (com avisos que não bloqueiam) e a confirmação. A pessoa recebe uma
 * FOTOGRAFIA do elemento tal como está agora. A resposta ao envio é sempre a mesma, exista ou não
 * uma conta com o endereço — o servidor não diz, e este formulário também não.
 */
const email = ref('');
const message = ref('');
const step = ref<'compose' | 'preview'>('compose');
type Preview = {
    content: PreviewContent;
    warnings: string[];
    // O hash da fotografia vista: o envio devolve-o, e o servidor recusa se o elemento mudou.
    snapshot_hash: string;
};

const preview = ref<Preview | null>(null);
const loadingPreview = ref(false);
const previewFailed = ref(false);
const sending = ref(false);
const errors = ref<Record<string, string>>({});
const revoking = ref<string | null>(null);
// A partilha cuja retirada se está a confirmar (retirar apaga de imediato e não tem volta).
const confirmingRevoke = ref<AccountShareRow | null>(null);
// Depois de retirar, o botão que abriu a confirmação deixa de existir. O destino do foco decide-se
// no clique, antes do pedido: a lista só volta do servidor DEPOIS do sucesso (o diálogo recarrega-a
// a seguir), e perguntar então se ela ainda existe encontraria a lista antiga. Com outras partilhas
// a ficar, o foco vai para o título da lista; se era a única, para o controlo principal do passo
// (o campo do e-mail, ou o título da pré-visualização), que continua lá depois da recarga.
const listHeading = ref<HTMLElement | null>(null);
const emailInput = ref<{ $el?: HTMLElement } | null>(null);
const previewHeading = ref<HTMLElement | null>(null);
// A caixa dos avisos fica ACIMA do título da pré-visualização: o título recebe o foco sem deslocar
// a página e a caixa é trazida à vista; o leitor de ecrã lê-a pelo `aria-describedby` do título.
const warningsBox = ref<HTMLElement | null>(null);
type RevokeFocus = 'list' | 'primary';
let revokeFocus: RevokeFocus | null = null;
let focusAfterRevoke = false;
// Retirada feita, recarga da lista por chegar: volta a aplicar o destino quando ela chegar.
let focusAfterReload = false;
// Onde o foco foi posto depois de retirar: a recarga só o repõe se ele ainda lá estiver (ou se caiu
// no corpo da página), para não o roubar a quem já passou, por exemplo, à mensagem.
let revokeFocusTarget: Element | null = null;

function focusEmail(): void {
    const field = emailInput.value?.$el;
    (field instanceof HTMLInputElement
        ? field
        : field?.querySelector('input')
    )?.focus();
}

function focusPrimary(): void {
    if (step.value === 'preview' && previewHeading.value) {
        if (warningsBox.value) {
            previewHeading.value.focus({ preventScroll: true });
            warningsBox.value.scrollIntoView?.({ block: 'start' });

            return;
        }

        previewHeading.value.focus();

        return;
    }

    focusEmail();
}

function focusAfterRevoking(): void {
    if (revokeFocus === 'list' && listHeading.value) {
        listHeading.value.focus();
    } else {
        focusPrimary();
    }

    revokeFocusTarget = document.activeElement;
}

function askRevoke(item: AccountShareRow): void {
    revokeFocus = shares.value.length <= 1 ? 'primary' : 'list';
    confirmingRevoke.value = item;
}

function onRevokeDialogClosed(event: Event): void {
    if (!focusAfterRevoke) {
        return;
    }

    focusAfterRevoke = false;
    event.preventDefault();
    void nextTick(focusAfterRevoking);
}
const emailId = useId();
const messageId = useId();
const emailErrorId = useId();
const emailHintId = useId();
const emailDescribedBy = computed(
    () =>
        [
            props.invitesWithoutAccount ? emailHintId : null,
            errors.value.email ? emailErrorId : null,
        ]
            .filter(Boolean)
            .join(' ') || undefined,
);
const warningsId = useId();

const messageMax = computed(() => props.accountSharing?.message_max ?? 500);
const shares = computed(() => props.accountSharing?.shares ?? []);
// A lista recarregada chegou depois da retirada: o destino decidido no clique aplica-se de novo
// (o título da lista pode ter saído com a última partilha).
watch(shares, () => {
    if (!focusAfterReload) {
        return;
    }

    focusAfterReload = false;
    void nextTick(() => {
        const active = document.activeElement;

        if (
            active === null ||
            active === document.body ||
            active === revokeFocusTarget ||
            !active.isConnected
        ) {
            focusAfterRevoking();
        }
    });
});

// Ao mudar de passo, o botão carregado deixa de existir: o foco segue para o passo novo.
watch(step, (current) => {
    void nextTick(current === 'preview' ? focusPrimary : focusEmail);
});

const emailLooksValid = computed(() =>
    /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim()),
);

function enqueue(write: PageWrite): void {
    if (props.schedule) {
        props.schedule(write);

        return;
    }

    write(() => {});
}

function points(value: number | null): string {
    return value === null ? '—' : String(value).replace('.', ',');
}

function domainList(
    domains: Array<{ name: string; allocation_percent: number }>,
): string {
    return domains
        .map(
            (domain) => `${domain.name} ${points(domain.allocation_percent)} %`,
        )
        .join(', ');
}

function xsrfToken(): string {
    return decodeURIComponent(
        document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
    );
}

async function showPreview(): Promise<void> {
    if (!emailLooksValid.value || loadingPreview.value) {
        errors.value = emailLooksValid.value
            ? {}
            : { email: 'Indique um endereço de e-mail válido.' };

        return;
    }

    errors.value = {};
    loadingPreview.value = true;
    previewFailed.value = false;

    // Pela fila de gravações da grelha, como o envio: a fotografia vista é a do que já está gravado.
    // Por POST: a mensagem não vai no URL.
    await new Promise<void>((resolve) =>
        enqueue((done) => {
            fetch(
                `/instruments/${props.instrumentUlid}/partilhas-externas/pre-visualizacao`,
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    credentials: 'same-origin',
                    // O endereço também: a repetição, o limite diário e o intervalo depois de
                    // retirar dizem-se já aqui, antes de rever tudo.
                    body: JSON.stringify({
                        email: email.value.trim(),
                        message:
                            message.value.trim() === '' ? null : message.value,
                    }),
                },
            )
                .then(async (reply) => {
                    if (reply.status === 422) {
                        const body = (await reply.json()) as {
                            errors?: Record<string, string[]>;
                        };
                        errors.value = Object.fromEntries(
                            Object.entries(body.errors ?? {}).map(
                                ([field, messages]) => [field, messages[0]],
                            ),
                        );

                        return;
                    }

                    if (!reply.ok) {
                        throw new Error(String(reply.status));
                    }

                    preview.value = (await reply.json()) as Preview;
                    step.value = 'preview';
                })
                .catch(() => {
                    previewFailed.value = true;
                })
                .finally(() => {
                    loadingPreview.value = false;
                    done();
                    resolve();
                });
        }),
    );
}

function send(): void {
    if (sending.value) {
        return;
    }

    sending.value = true;
    errors.value = {};
    enqueue((done) =>
        router.post(
            `/instruments/${props.instrumentUlid}/partilhas-externas`,
            {
                email: email.value.trim(),
                message: message.value.trim() === '' ? null : message.value,
                snapshot_hash: preview.value?.snapshot_hash ?? '',
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    email.value = '';
                    message.value = '';
                    preview.value = null;
                    step.value = 'compose';
                    emit('sent');
                },
                onError: (received) => {
                    errors.value = received as Record<string, string>;
                    // O elemento mudou (ou falta a pré-visualização): pré-visualiza-se de novo.
                    preview.value = null;
                    step.value = 'compose';
                },
                onFinish: () => {
                    sending.value = false;
                    done();
                },
            },
        ),
    );
}

function revoke(shareUlid: string): void {
    if (revoking.value !== null) {
        return;
    }

    revoking.value = shareUlid;
    enqueue((done) =>
        router.post(
            // Debaixo de /instruments/{ulid}/: a guarda de saída da grelha deixa-o passar, mesmo com
            // este pedido (ou outro) na fila de gravações da página.
            `/instruments/${props.instrumentUlid}/partilhas-externas/${shareUlid}/retirar`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    focusAfterRevoke = true;
                    focusAfterReload = true;
                    emit('revoked');
                },
                onFinish: () => {
                    revoking.value = null;
                    confirmingRevoke.value = null;
                    done();
                },
            },
        ),
    );
}
</script>

<template>
    <div class="space-y-4" data-testid="account-share-form">
        <p
            class="text-sm text-muted-foreground"
            data-testid="account-share-what"
        >
            A pessoa recebe uma
            <strong class="font-medium text-foreground"
                >fotografia deste elemento tal como está agora</strong
            >: título, cotação, questões, domínios e critérios de correção. As
            alterações que fizer depois não lhe chegam. Nunca vê a sua escola,
            as suas turmas nem os seus alunos.
        </p>

        <template v-if="step === 'compose'">
            <div class="grid gap-1.5">
                <Label v-if="invitesWithoutAccount" :for="emailId"
                    >E-mail da pessoa</Label
                >
                <Label v-else :for="emailId"
                    >E-mail da pessoa, com conta no Lapispro</Label
                >
                <Input
                    ref="emailInput"
                    :id="emailId"
                    v-model="email"
                    type="email"
                    autocomplete="off"
                    inputmode="email"
                    :aria-invalid="errors.email ? true : undefined"
                    :aria-describedby="emailDescribedBy"
                    data-testid="account-share-email"
                />
                <p
                    v-if="invitesWithoutAccount"
                    :id="emailHintId"
                    class="text-sm text-muted-foreground"
                    data-testid="account-share-email-hint"
                >
                    Se a pessoa ainda não tiver conta, pode receber por e-mail
                    um convite para a criar. O convite não leva a mensagem nem o
                    título.
                </p>
                <p
                    v-if="errors.email"
                    :id="emailErrorId"
                    class="text-sm text-destructive"
                    role="alert"
                    data-testid="account-share-email-error"
                >
                    {{ errors.email }}
                </p>
            </div>
            <div class="grid gap-1.5">
                <Label :for="messageId">Mensagem (facultativa)</Label>
                <textarea
                    :id="messageId"
                    v-model="message"
                    rows="3"
                    :maxlength="messageMax"
                    class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm dark:bg-input/30"
                    data-testid="account-share-message"
                />
                <p class="text-xs text-muted-foreground">
                    Sem ligações. Até {{ messageMax }} carateres.
                </p>
                <p
                    v-if="errors.message"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{ errors.message }}
                </p>
            </div>
            <p
                v-if="previewFailed"
                class="text-sm"
                role="alert"
                data-testid="account-share-preview-failed"
            >
                Não foi possível preparar a pré-visualização. Tente de novo.
            </p>
            <p
                v-if="errors.snapshot_hash"
                class="text-sm text-destructive"
                role="alert"
                data-testid="account-share-changed"
            >
                {{ errors.snapshot_hash }}
            </p>
            <div class="flex justify-end">
                <Button
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    :disabled="loadingPreview || email.trim() === ''"
                    data-testid="account-share-preview"
                    @click="showPreview"
                >
                    {{ loadingPreview ? 'A preparar…' : 'Pré-visualizar' }}
                </Button>
            </div>
        </template>

        <template v-else-if="preview">
            <div
                v-if="preview.warnings.length"
                :id="warningsId"
                ref="warningsBox"
                class="space-y-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
                data-testid="account-share-warnings"
            >
                <ul class="space-y-1">
                    <li v-for="warning in preview.warnings" :key="warning">
                        {{ warning }}
                    </li>
                </ul>
                <p
                    class="font-medium"
                    data-testid="account-share-warnings-review"
                >
                    Reveja o conteúdo antes de o partilhar.
                </p>
            </div>

            <section
                class="space-y-2 rounded-lg border border-dashed border-border p-3"
                data-testid="account-share-preview-content"
            >
                <!-- Os avisos vêm antes do título: o título, que recebe o foco, aponta-lhes. -->
                <h3
                    ref="previewHeading"
                    tabindex="-1"
                    class="text-sm font-medium"
                    :aria-describedby="
                        preview.warnings.length ? warningsId : undefined
                    "
                    data-testid="account-share-preview-heading"
                >
                    O que a pessoa vai receber
                </h3>
                <p class="text-sm">
                    <strong class="font-medium">{{
                        preview.content.title
                    }}</strong>
                    <span
                        v-if="preview.content.subject_label"
                        class="text-muted-foreground"
                    >
                        · {{ preview.content.subject_label }}</span
                    >
                    <span class="text-muted-foreground">
                        ·
                        {{ points(preview.content.total_points) }} pontos</span
                    >
                    <span
                        v-if="preview.content.allow_bonus"
                        class="text-muted-foreground"
                    >
                        · com bónus</span
                    >
                </p>
                <ol class="space-y-2 text-sm">
                    <li
                        v-for="item in preview.content.items"
                        :key="item.code"
                        class="rounded border border-border px-2 py-1.5"
                    >
                        <p>
                            <span class="font-medium">{{ item.code }}</span>
                            <span v-if="item.label"> — {{ item.label }}</span>
                            <span class="text-muted-foreground">
                                · {{ points(item.points_possible)
                                }}{{ item.is_bonus ? ' (bónus)' : '' }}</span
                            >
                        </p>
                        <p
                            v-if="item.domains.length"
                            class="text-xs text-muted-foreground"
                        >
                            {{ domainList(item.domains) }}
                        </p>
                        <p
                            v-if="item.criterion_note"
                            class="text-xs whitespace-pre-line"
                        >
                            {{ item.criterion_note }}
                        </p>
                    </li>
                </ol>
                <p class="text-sm">Para: {{ email.trim() }}</p>
                <p v-if="message.trim()" class="text-sm whitespace-pre-line">
                    Mensagem: {{ message.trim() }}
                </p>
            </section>

            <p
                class="text-sm font-medium"
                data-testid="account-share-confirm-notice"
            >
                Confirme que o título, os conteúdos e os critérios não referem
                alunos.
            </p>
            <p
                class="text-xs text-muted-foreground"
                data-testid="account-share-responsibility"
            >
                Ao enviar, é responsável pelo conteúdo: não contém dados
                pessoais de alunos nem de outras pessoas, e pode partilhá-lo. A
                pessoa fica com uma cópia que é dela; retirar a partilha não
                apaga as cópias já feitas.
            </p>

            <div class="flex flex-wrap justify-end gap-2">
                <Button
                    type="button"
                    variant="secondary"
                    class="min-h-11 sm:min-h-9"
                    :disabled="sending"
                    data-testid="account-share-back"
                    @click="step = 'compose'"
                >
                    Voltar
                </Button>
                <Button
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    :disabled="sending"
                    data-testid="account-share-send"
                    @click="send"
                >
                    {{ sending ? 'A enviar…' : 'Confirmar e enviar' }}
                </Button>
            </div>
        </template>

        <section
            v-if="shares.length"
            class="space-y-2"
            aria-labelledby="account-share-list-heading"
        >
            <h3
                id="account-share-list-heading"
                ref="listHeading"
                tabindex="-1"
                class="text-sm font-medium"
                data-testid="account-share-list-heading"
            >
                Partilhado com outras contas
            </h3>
            <ul
                class="divide-y divide-border rounded-md border border-border"
                data-testid="account-share-list"
            >
                <li
                    v-for="item in shares"
                    :key="item.ulid"
                    class="flex flex-wrap items-center justify-between gap-2 px-3 py-1.5"
                >
                    <span class="text-sm">
                        {{ item.recipient }}
                        <span class="text-xs text-muted-foreground"
                            >· {{ sentStatusLine(item) }}</span
                        >
                    </span>
                    <Button
                        v-if="item.can_revoke"
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="min-h-11 sm:min-h-8"
                        :disabled="revoking !== null"
                        :aria-label="`Retirar a partilha com ${item.recipient}`"
                        data-testid="account-share-revoke"
                        @click="askRevoke(item)"
                    >
                        Retirar
                    </Button>
                </li>
            </ul>
            <p class="text-xs text-muted-foreground">
                Retirar tira o material da lista da pessoa. As cópias que já fez
                continuam a ser dela.
            </p>
        </section>

        <!-- Fora da lista: se a última partilha sair, a confirmação fecha-se na mesma e devolve o foco. -->
        <ConsequenceConfirmDialog
            :open="confirmingRevoke !== null"
            :title="`Retirar a partilha com ${confirmingRevoke?.recipient ?? ''}?`"
            :consequences="
                revokeConsequences(confirmingRevoke?.revoke_repeat_from)
            "
            confirm-label="Retirar"
            :processing="revoking !== null"
            testid="account-share-revoke-confirm"
            @close-auto-focus="onRevokeDialogClosed"
            @cancel="confirmingRevoke = null"
            @confirm="confirmingRevoke && revoke(confirmingRevoke.ulid)"
        />
    </div>
</template>

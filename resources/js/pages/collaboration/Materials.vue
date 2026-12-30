<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import CollaborationSections from '@/components/collaboration/CollaborationSections.vue';
import ConsequenceConfirmDialog from '@/components/collaboration/ConsequenceConfirmDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { revokeConsequences, sentStatusLine } from '@/lib/materialSharing';

/**
 * «Materiais» — a partilha de materiais pedagógicos entre contas
 * (docs/partilha-de-materiais-entre-contas.md). Três listas:
 *  - Convites: o que outros utilizadores do Lapispro partilharam consigo e espera resposta.
 *  - Partilhados comigo: o que aceitou; copia-se para uma turma a partir da página de cada um.
 *  - Partilhados por mim: o que enviou, com o estado e «Retirar». Quem enviou nunca sabe se a outra
 *    pessoa copiou, nem quantas vezes; e uma recusa lê-se como «à espera de resposta».
 * Partilhar faz-se na página do elemento de avaliação, em «Partilhar».
 */
type ReceivedRow = {
    ulid: string;
    title: string;
    subject_label: string | null;
    items_count: number;
    shared_by_name: string;
    sent_on: string;
    accepted_on: string | null;
};

type SentRow = {
    ulid: string;
    title: string;
    status: 'pending' | 'accepted' | 'ended';
    status_label: string;
    recipient: string | null;
    sent_on: string;
    can_revoke: boolean;
    // Ainda há conteúdo para ver (a página da partilha existe).
    can_open?: boolean;
    // Até quando espera resposta, e a partir de quando se pode voltar a enviar depois de retirar.
    waiting_until?: string | null;
    revoke_repeat_from?: string | null;
};

export type Props = {
    tab: 'convites' | 'comigo' | 'por-mim';
    invitations: ReceivedRow[];
    received: ReceivedRow[];
    sent: SentRow[];
    canInitiate: boolean;
    // Porque não pode partilhar (só quando não pode): o plano, a data dos textos legais ou o email.
    initiateBlocked?: 'plan' | 'legal' | 'unverified' | null;
    // «Partilhados por mim» aparece a quem pode partilhar ou já partilhou (não a uma conta Base vazia).
    sentTab?: boolean;
    // Numa conta pessoal com a colaboração direta: o separador «Colegas» aparece.
    colleagues?: boolean;
    // A funcionalidade não está disponível para quem lê, mas já tem partilhas: só vê o que pode recusar e retirar.
    limited?: true;
};

// `sentTab` por omissão verdadeiro: um booleano em falta seria lido como `false` e esconderia o separador.
const props = withDefaults(defineProps<Props>(), { sentTab: true });

const revoking = ref<string | null>(null);
// A partilha cuja retirada se está a confirmar.
const confirmingRevoke = ref<SentRow | null>(null);
// Depois de retirar, o botão que abriu a confirmação deixa de existir: o foco vai para o separador
// atual (um controlo visível), em vez de cair no `body`. Também quando o separador «Partilhados por
// mim» desaparece (uma conta Base que retirou a última): vai para o separador que ficou atual.
const tabsNav = ref<HTMLElement | null>(null);
let focusTabAfterClose = false;

function focusCurrentTab(): void {
    tabsNav.value
        ?.querySelector<HTMLElement>('a[aria-current="page"]')
        ?.focus();
}

function onRevokeDialogClosed(event: Event): void {
    if (!focusTabAfterClose) {
        return;
    }

    focusTabAfterClose = false;
    event.preventDefault();
    void nextTick(focusCurrentTab);
}

const blockedMessage = computed(() => {
    switch (props.initiateBlocked) {
        case 'legal':
            return 'Partilhar com outras contas ainda não está disponível; pode ver, aceitar e copiar o que lhe partilharem.';
        case 'unverified':
            return 'Para partilhar com outras contas, confirme primeiro o seu endereço de e-mail.';
        case 'plan':
            return 'Partilhar com outras contas faz parte do plano Pro; pode continuar a ver e a retirar o que já partilhou.';
        default:
            return '';
    }
});

const tabs = computed(() =>
    props.limited
        ? [
              {
                  key: 'convites',
                  label: 'Convites',
                  count: props.invitations.length,
              },
              {
                  key: 'por-mim',
                  label: 'Partilhados por mim',
                  count: props.sent.length,
              },
          ]
        : [
              {
                  key: 'convites',
                  label: 'Convites',
                  count: props.invitations.length,
              },
              {
                  key: 'comigo',
                  label: 'Partilhados comigo',
                  count: props.received.length,
              },
              ...(props.sentTab === false
                  ? []
                  : [
                        {
                            key: 'por-mim',
                            label: 'Partilhados por mim',
                            count: props.sent.length,
                        },
                    ]),
          ],
);

function formatDate(iso: string): string {
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
}

function questions(count: number): string {
    return count === 1 ? '1 questão' : `${count} questões`;
}

function revoke(ulid: string): void {
    if (revoking.value !== null) {
        return;
    }

    revoking.value = ulid;
    router.post(
        `/colaboracao/materiais/${ulid}/retirar`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                focusTabAfterClose = true;
            },
            onFinish: () => {
                revoking.value = null;
                confirmingRevoke.value = null;
            },
        },
    );
}
</script>

<template>
    <Head title="Materiais partilhados" />

    <div class="mx-auto w-full max-w-3xl space-y-4 p-4">
        <PageHeader
            title="Colaboração"
            description="Materiais pedagógicos partilhados entre professores do Lapispro, de qualquer escola. Só a estrutura; nenhum dado de alunos."
        />

        <CollaborationSections
            v-if="!limited"
            current="materials"
            :colleagues="!!colleagues"
            :materials="invitations.length"
        />

        <nav
            ref="tabsNav"
            aria-label="Materiais"
            class="flex flex-wrap gap-2 border-b border-border"
            data-testid="materials-tabs"
        >
            <Link
                v-for="item in tabs"
                :key="item.key"
                :href="`/colaboracao/materiais?separador=${item.key}`"
                :aria-current="item.key === tab ? 'page' : undefined"
                class="-mb-px inline-flex min-h-11 items-center gap-1.5 border-b-2 px-2 text-sm"
                :class="
                    item.key === tab
                        ? 'border-blue-600 font-medium text-foreground'
                        : 'border-transparent text-muted-foreground hover:text-foreground'
                "
                preserve-scroll
            >
                {{ item.label }}
                <span
                    v-if="item.count > 0"
                    class="text-xs text-muted-foreground"
                    >({{ item.count }})</span
                >
            </Link>
        </nav>

        <template v-if="tab === 'convites'">
            <EmptyState
                v-if="invitations.length === 0"
                title="Sem convites"
                description="Quando outro professor partilhar consigo um elemento de avaliação, aparece aqui para o ver e aceitar."
            />
            <ul
                v-else
                class="divide-y divide-border rounded-lg border border-border"
                data-testid="materials-invitations"
            >
                <li
                    v-for="item in invitations"
                    :key="item.ulid"
                    class="flex flex-wrap items-center justify-between gap-2 p-3"
                >
                    <div class="min-w-0">
                        <p class="font-medium">{{ item.title }}</p>
                        <p class="text-sm text-muted-foreground">
                            De {{ item.shared_by_name }} ·
                            {{ questions(item.items_count)
                            }}<template v-if="item.subject_label">
                                · {{ item.subject_label }}</template
                            >
                            · {{ formatDate(item.sent_on) }}
                        </p>
                    </div>
                    <Button as-child class="min-h-11 sm:min-h-9">
                        <Link
                            :href="`/colaboracao/materiais/${item.ulid}`"
                            data-testid="materials-open-invitation"
                            >Ver e responder</Link
                        >
                    </Button>
                </li>
            </ul>
        </template>

        <template v-else-if="tab === 'comigo'">
            <EmptyState
                v-if="received.length === 0"
                title="Ainda não aceitou nenhum material"
                description="Os materiais que aceitar ficam aqui. Pode copiá-los para uma turma sua quando quiser; a cópia passa a ser sua."
            />
            <ul
                v-else
                class="divide-y divide-border rounded-lg border border-border"
                data-testid="materials-received"
            >
                <li
                    v-for="item in received"
                    :key="item.ulid"
                    class="flex flex-wrap items-center justify-between gap-2 p-3"
                >
                    <div class="min-w-0">
                        <p class="font-medium">{{ item.title }}</p>
                        <p class="text-sm text-muted-foreground">
                            De {{ item.shared_by_name }} ·
                            {{ questions(item.items_count)
                            }}<template v-if="item.subject_label">
                                · {{ item.subject_label }}</template
                            >
                        </p>
                    </div>
                    <Button
                        as-child
                        variant="outline"
                        class="min-h-11 sm:min-h-9"
                    >
                        <Link
                            :href="`/colaboracao/materiais/${item.ulid}`"
                            data-testid="materials-open-received"
                            >Ver e copiar</Link
                        >
                    </Button>
                </li>
            </ul>
        </template>

        <template v-else>
            <p
                v-if="limited"
                class="text-sm text-muted-foreground"
                data-testid="materials-only-sent"
            >
                A partilha de materiais com outras contas não está disponível de
                momento. Pode continuar a ver e a retirar o que já partilhou, e
                a recusar o que lhe partilharam.
            </p>
            <!-- Quem não pode partilhar lê só porquê, sem a instrução que não pode seguir. -->
            <p
                v-else-if="!canInitiate && initiateBlocked"
                class="text-sm text-muted-foreground"
                data-testid="materials-initiate-blocked"
            >
                {{ blockedMessage }}
            </p>
            <p
                v-else
                class="text-sm text-muted-foreground"
                data-testid="materials-how-to-share"
            >
                Para partilhar, abra um elemento de avaliação e escolha
                «Partilhar».
            </p>
            <EmptyState
                v-if="sent.length === 0"
                title="Ainda não partilhou nenhum material"
                description="O que partilhar com outros professores aparece aqui, com o estado de cada partilha."
            />
            <ul
                v-else
                class="divide-y divide-border rounded-lg border border-border"
                data-testid="materials-sent"
            >
                <li
                    v-for="item in sent"
                    :key="item.ulid"
                    class="flex flex-wrap items-center justify-between gap-2 p-3"
                >
                    <div class="min-w-0">
                        <Link
                            v-if="item.can_open"
                            :href="`/colaboracao/materiais/${item.ulid}`"
                            class="font-medium hover:underline"
                            data-testid="materials-open-sent"
                            >{{ item.title }}</Link
                        >
                        <p v-else class="font-medium">{{ item.title }}</p>
                        <p class="text-sm text-muted-foreground">
                            Para {{ item.recipient }} ·
                            {{ sentStatusLine(item) }}
                        </p>
                    </div>
                    <Button
                        v-if="item.can_revoke"
                        type="button"
                        variant="ghost"
                        class="min-h-11 sm:min-h-9"
                        :disabled="revoking !== null"
                        :aria-label="`Retirar a partilha de ${item.title}`"
                        data-testid="materials-revoke"
                        @click="confirmingRevoke = item"
                    >
                        Retirar
                    </Button>
                </li>
            </ul>
            <p v-if="sent.length" class="text-xs text-muted-foreground">
                Retirar tira o material da lista da outra pessoa. As cópias que
                já fez continuam a ser dela.
            </p>
        </template>

        <!-- Fora do separador: se «Partilhados por mim» desaparecer depois de retirar, a confirmação
             fecha-se na mesma e o foco vai para o separador que ficou atual. -->
        <ConsequenceConfirmDialog
            :open="confirmingRevoke !== null"
            :title="`Retirar a partilha com ${confirmingRevoke?.recipient ?? ''}?`"
            :consequences="
                revokeConsequences(confirmingRevoke?.revoke_repeat_from)
            "
            confirm-label="Retirar"
            :processing="revoking !== null"
            testid="materials-revoke-confirm"
            @close-auto-focus="onRevokeDialogClosed"
            @cancel="confirmingRevoke = null"
            @confirm="confirmingRevoke && revoke(confirmingRevoke.ulid)"
        />
    </div>
</template>

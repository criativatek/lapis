<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, useId } from 'vue';
import CollaborationAbuseReport from '@/components/collaboration/CollaborationAbuseReport.vue';
import ConsequenceConfirmDialog from '@/components/collaboration/ConsequenceConfirmDialog.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    declineConsequences,
    revokeConsequences,
    sentStatusLine,
} from '@/lib/materialSharing';

/**
 * Uma partilha de material entre contas (docs/partilha-de-materiais-entre-contas.md): a FOTOGRAFIA
 * que quem enviou partilhou, tal como estava no envio, o nome da conta e a mensagem — nunca a
 * escola, a turma ou os alunos de quem enviou.
 *
 * Para quem RECEBE: à espera de resposta, aceitar ou recusar (com a opção de bloquear); depois de
 * aceite, copiar para uma turma sua ou tirar da lista. Para quem ENVIOU: o que a pessoa recebeu, o
 * estado e «Retirar».
 */
type Content = {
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

export type Props = {
    share: {
        ulid: string;
        role: 'recipient' | 'sender';
        state: 'pending' | 'accepted' | 'ended';
        status_label: string | null;
        shared_by_name: string | null;
        recipient: string | null;
        sent_on: string;
        expires_on: string | null;
        // Quem enviou: até quando espera resposta e, se retirar, a partir de quando pode voltar a enviar.
        waiting_until?: string | null;
        revoke_repeat_from?: string | null;
        // Quem recebe: se recusar, a partir de quando quem enviou lhe pode voltar a enviar este elemento.
        decline_repeat_from?: string | null;
        message: string | null;
        content: Content;
        // Sem a funcionalidade disponível, uma partilha à espera só se recusa.
        can_accept: boolean;
    };
    classes: Array<{ ulid: string; label: string }>;
};

const props = defineProps<Props>();

const block = ref(false);
const busy = ref(false);
// A confirmação aberta: retirar e recusar não têm volta (docs/usabilidade.md §7).
const confirming = ref<'revoke' | 'decline' | null>(null);
// A turma escolhida; por omissão a primeira. Calculada (não fixada ao abrir): depois de aceitar, a
// mesma página volta com as turmas que antes não vinham.
const chosenClass = ref<string | null>(null);
const classUlid = computed<string | null>({
    get: () => chosenClass.value ?? props.classes[0]?.ulid ?? null,
    set: (value) => {
        chosenClass.value = value;
    },
});
const classId = useId();

const copyHref = computed(() =>
    classUlid.value === null
        ? null
        : `/classes/${classUlid.value}/instruments/create?partilha=${props.share.ulid}`,
);

function formatDate(iso: string): string {
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
}

function points(value: number | null): string {
    return value === null ? '—' : String(value).replace('.', ',');
}

function post(url: string, data: Record<string, string | boolean> = {}): void {
    if (busy.value) {
        return;
    }

    busy.value = true;
    router.post(url, data, {
        preserveScroll: true,
        onFinish: () => {
            busy.value = false;
            confirming.value = null;
        },
    });
}

// O valor da caixa «bloquear» antes de «Recusar e bloquear» a ligar: ao cancelar, volta a ele.
const blockBeforeShortcut = ref<boolean | null>(null);

/** «Recusar e bloquear», junto à denúncia: a mesma confirmação, já com o bloqueio escolhido. */
function declineAndBlock(): void {
    blockBeforeShortcut.value = block.value;
    block.value = true;
    confirming.value = 'decline';
}

/** Cancelar a recusa: nada muda, nem a caixa «bloquear» que o atalho ligou. */
function cancelDecline(): void {
    if (blockBeforeShortcut.value !== null) {
        block.value = blockBeforeShortcut.value;
        blockBeforeShortcut.value = null;
    }

    confirming.value = null;
}

function confirmDecline(): void {
    post(`/colaboracao/materiais/${props.share.ulid}/resposta`, {
        decision: 'decline',
        block: block.value,
    });
}

function confirmRevoke(): void {
    post(`/colaboracao/materiais/${props.share.ulid}/retirar`, {
        to_list: true,
    });
}
</script>

<template>
    <Head title="Material partilhado" />

    <div class="mx-auto w-full max-w-3xl space-y-4 p-4">
        <PageHeader
            :title="share.content.title"
            :description="
                share.role === 'recipient'
                    ? `Partilhado por ${share.shared_by_name} a ${formatDate(share.sent_on)}`
                    : `Partilhado com ${share.recipient} · ${sentStatusLine({ status_label: share.status_label ?? '', sent_on: share.sent_on, waiting_until: share.waiting_until })}`
            "
        >
            <template #actions>
                <Button as-child variant="ghost" class="min-h-11">
                    <Link
                        :href="`/colaboracao/materiais?separador=${share.role === 'sender' ? 'por-mim' : share.state === 'pending' ? 'convites' : 'comigo'}`"
                        >Voltar a Materiais</Link
                    >
                </Button>
            </template>
        </PageHeader>

        <p class="text-sm text-muted-foreground" data-testid="material-what">
            É uma fotografia do elemento de avaliação no momento do envio: só a
            estrutura, sem nenhum dado de alunos.
            <template v-if="share.role === 'recipient'">
                Se o copiar para uma turma sua, a cópia passa a ser sua: o que a
                outra pessoa fizer depois não lhe toca.</template
            >
        </p>

        <blockquote
            v-if="share.message"
            class="border-l-4 border-border pl-3 text-sm whitespace-pre-line"
            data-testid="material-message"
        >
            {{ share.message }}
        </blockquote>

        <section
            class="space-y-2 rounded-lg border border-border p-3"
            data-testid="material-content"
        >
            <p class="text-sm">
                <template v-if="share.content.subject_label"
                    >{{ share.content.subject_label }} · </template
                >{{ points(share.content.total_points) }} pontos
                <template v-if="share.content.allow_bonus">
                    · com bónus</template
                >
            </p>
            <ol class="space-y-2 text-sm">
                <li
                    v-for="item in share.content.items"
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
                        Domínios:
                        {{
                            item.domains
                                .map(
                                    (domain) =>
                                        `${domain.name} ${points(domain.allocation_percent)} %`,
                                )
                                .join(', ')
                        }}
                    </p>
                    <p
                        v-if="item.criterion_note"
                        class="text-xs whitespace-pre-line"
                    >
                        {{ item.criterion_note }}
                    </p>
                </li>
            </ol>
        </section>

        <section
            v-if="share.role === 'recipient' && share.state === 'pending'"
            class="space-y-3"
            data-testid="material-respond"
        >
            <p v-if="share.expires_on" class="text-xs text-muted-foreground">
                Pode responder até {{ formatDate(share.expires_on) }}.
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-if="share.can_accept"
                    type="button"
                    class="min-h-11"
                    :disabled="busy"
                    data-testid="material-accept"
                    @click="
                        post(`/colaboracao/materiais/${share.ulid}/resposta`, {
                            decision: 'accept',
                        })
                    "
                >
                    Aceitar
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11"
                    :disabled="busy"
                    data-testid="material-decline"
                    @click="confirming = 'decline'"
                >
                    Recusar
                </Button>
                <label class="flex min-h-11 items-center gap-2 text-sm">
                    <input
                        v-model="block"
                        type="checkbox"
                        class="size-4 accent-blue-600"
                        data-testid="material-block"
                    />
                    e não voltar a receber nada desta pessoa
                </label>
            </div>
            <p class="text-xs text-muted-foreground">
                A outra pessoa não é avisada se recusar.
            </p>
        </section>

        <section
            v-if="share.role === 'recipient' && share.state === 'accepted'"
            class="space-y-3"
            data-testid="material-copy"
        >
            <h2 class="text-sm font-medium">Copiar para uma turma</h2>
            <template v-if="classes.length">
                <div class="flex flex-wrap items-end gap-2">
                    <div class="grid gap-1.5">
                        <Label :for="classId" class="text-xs">Turma</Label>
                        <select
                            :id="classId"
                            v-model="classUlid"
                            class="h-11 rounded-md border border-input bg-transparent px-3 text-sm sm:h-9 dark:bg-input/30"
                            data-testid="material-class"
                        >
                            <option
                                v-for="option in classes"
                                :key="option.ulid"
                                :value="option.ulid"
                            >
                                {{ option.label }}
                            </option>
                        </select>
                    </div>
                    <Button
                        v-if="copyHref"
                        as-child
                        class="min-h-11 sm:min-h-9"
                    >
                        <Link :href="copyHref" data-testid="material-copy-link"
                            >Copiar para esta turma</Link
                        >
                    </Button>
                </div>
                <p class="text-xs text-muted-foreground">
                    Abre a criação de um elemento novo com esta estrutura. Tipo,
                    data e período escolhem-se lá, e tudo continua editável.
                </p>
            </template>
            <div
                v-else
                class="space-y-2 text-sm text-muted-foreground"
                data-testid="material-no-classes"
            >
                <p>
                    Ainda não tem nesta conta nenhuma turma onde possa criar
                    elementos de avaliação. A partilha fica guardada em
                    «Partilhados comigo»: quando tiver uma turma, copie-a daí.
                </p>
                <Link
                    href="/classes/create"
                    class="inline-flex min-h-11 items-center font-medium text-blue-700 underline underline-offset-4 dark:text-blue-400"
                    data-testid="material-create-class"
                    >Criar o ano letivo e a primeira turma</Link
                >
            </div>
            <Button
                type="button"
                variant="ghost"
                class="min-h-11 text-muted-foreground"
                :disabled="busy"
                data-testid="material-dismiss"
                @click="post(`/colaboracao/materiais/${share.ulid}/remover`)"
            >
                Tirar da minha lista
            </Button>
        </section>

        <section
            v-if="share.role === 'sender'"
            class="space-y-2"
            data-testid="material-sender"
        >
            <Button
                type="button"
                variant="outline"
                class="min-h-11"
                :disabled="busy"
                data-testid="material-revoke"
                @click="confirming = 'revoke'"
            >
                Retirar a partilha
            </Button>
            <p class="text-xs text-muted-foreground">
                Retirar tira o material da lista da outra pessoa. As cópias que
                já fez continuam a ser dela.
            </p>
        </section>

        <CollaborationAbuseReport
            v-if="share.role === 'recipient'"
            :endpoint="`/colaboracao/materiais/${share.ulid}/denunciar`"
            subject="material"
        />
        <!-- Quem denuncia quase sempre quer também deixar de receber: o gesto fica ao lado. -->
        <p
            v-if="share.role === 'recipient' && share.state === 'pending'"
            class="text-sm"
        >
            <Button
                type="button"
                variant="outline"
                class="min-h-11"
                :disabled="busy"
                data-testid="material-decline-block"
                @click="declineAndBlock"
            >
                Recusar e bloquear esta pessoa
            </Button>
        </p>

        <ConsequenceConfirmDialog
            :open="confirming === 'decline'"
            :title="block ? 'Recusar e bloquear?' : 'Recusar este material?'"
            :consequences="
                declineConsequences(share.decline_repeat_from, block)
            "
            :confirm-label="block ? 'Recusar e bloquear' : 'Recusar'"
            :processing="busy"
            testid="material-decline-confirm"
            @cancel="cancelDecline"
            @confirm="confirmDecline"
        />
        <ConsequenceConfirmDialog
            :open="confirming === 'revoke'"
            title="Retirar a partilha?"
            :consequences="revokeConsequences(share.revoke_repeat_from)"
            confirm-label="Retirar"
            :processing="busy"
            testid="material-revoke-confirm"
            @cancel="confirming = null"
            @confirm="confirmRevoke"
        />
    </div>
</template>

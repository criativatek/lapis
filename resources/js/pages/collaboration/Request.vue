<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import CollaborationRequestNotice from '@/components/accompaniment/CollaborationRequestNotice.vue';
import SensitiveTextHint from '@/components/accompaniment/SensitiveTextHint.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { ACTIONS, DEADLINE_TONES, PHASES, composeRequestText, dateTime, shortDate } from '@/lib/collaborationRequests';
import type { RequestAction, RequestDetail } from '@/lib/collaborationRequests';

/**
 * Um pedido de colaboração (E14): o conteúdo, a fase (pedido pendente, compromisso,
 * intervenção concretizada ou encerrado), a história dos eventos e SÓ os gestos que o
 * servidor deixa fazer agora a quem lê (`actions`). Não há conversa livre: cada gesto é uma
 * transição com uma nota opcional (obrigatória no motivo, na alternativa, na resposta e na
 * nota de seguimento). Quem assumiu pode cancelar o compromisso (com o motivo); quem pede
 * pode alterar ou retirar o prazo — uma data, sem texto.
 *
 * O prazo de um pedido aberto leva uma etiqueta derivada («Prazo hoje», «Prazo em N dias»,
 * «Prazo ultrapassado»), calculada no servidor. Não há lembretes.
 *
 * Um pedido EXTERNO (conta pessoal) mostra o texto preparado para copiar ou imprimir — a
 * aplicação não o envia — e o seguimento marca-se à mão.
 *
 * O título da página é genérico: nem o nome do aluno nem o texto do pedido.
 */
export type Props = {
    request: RequestDetail;
    /** `accompaniment`: a organização tem a área «Educação Especial e Inclusão» — só então se mostram os seus separadores. */
    area: { organization: boolean; accompaniment?: boolean };
};

const props = defineProps<Props>();

const chosen = ref<RequestAction | null>(null);
const copied = ref(false);

const form = useForm({ action: '' as string, note: '', accompaniment: '', due_on: '' });

const preparedText = computed(() => (props.request.external ? composeRequestText(props.request) : ''));

function choose(action: RequestAction): void {
    form.clearErrors();
    form.note = '';
    form.accompaniment = '';
    form.due_on = action === 'change_due' ? (props.request.due_on ?? '') : '';

    if (ACTIONS[action].note === 'none') {
        submit(action);

        return;
    }

    chosen.value = action;
}

function submit(action: RequestAction): void {
    form.action = action;
    form.transform((data) => ({ ...data, accompaniment: data.accompaniment === '' ? null : data.accompaniment, due_on: data.due_on === '' ? null : data.due_on })).post(
        `/colaboracao/pedidos/${props.request.ulid}/eventos`,
        {
            preserveScroll: true,
            onSuccess: () => {
                chosen.value = null;
                form.reset();
            },
        },
    );
}

async function copy(): Promise<void> {
    try {
        await navigator.clipboard.writeText(preparedText.value);
        copied.value = true;
    } catch {
        copied.value = false;
    }
}

function print(): void {
    window.print();
}

// ALTERAÇÕES POR GUARDAR: sair com o formulário mexido pergunta primeiro (a guarda única
// da aplicação, useUnsavedForms).
// Conta o que se escreveu na nota do gesto escolhido (aceitar, recusar, responder…); escolher
// o gesto, sem escrever, não é trabalho que se perca.
useUnsavedForm(form, {
    label: 'Nota do pedido de colaboração',
    isDirty: () => chosen.value !== null && form.note.trim() !== '',
    submit: () => {
        if (chosen.value !== null) {
            submit(chosen.value);
        }
    },
    discard: () => {
        chosen.value = null;
        form.reset();
        form.clearErrors();
    },
});
</script>

<template>
    <Head title="Pedido de colaboração" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <div class="print:hidden">
            <PageHeader :title="request.kind_label" :description="`${request.student.identification} · ${request.context_label}`">
                <template #actions>
                    <Button as-child variant="outline" class="min-h-11"><Link href="/colaboracao/pedidos">Voltar</Link></Button>
                </template>
            </PageHeader>

            <AccompanimentTabs v-if="area.accompaniment" current="requests" :area="area" />
        </div>

        <section class="space-y-3 print:hidden" data-testid="request-summary">
            <p class="flex flex-wrap items-center gap-2 text-sm">
                <span class="rounded-full border px-2 py-0.5 text-xs font-medium" :class="PHASES[request.phase].tone" data-testid="request-phase">{{ PHASES[request.phase].label }}</span>
                <span class="text-muted-foreground" data-testid="request-status">{{ request.status_label }}</span>
                <span v-if="request.deadline" class="rounded-full border px-2 py-0.5 text-xs font-medium" :class="DEADLINE_TONES[request.deadline.state]" data-testid="request-deadline">{{
                    request.deadline.label
                }}</span>
            </p>

            <dl class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[10rem_1fr]">
                <dt class="text-muted-foreground">Aluno</dt>
                <dd>
                    <Link v-if="request.student.href" :href="request.student.href" class="inline-flex min-h-11 items-center underline underline-offset-4">{{ request.student.identification }}</Link>
                    <template v-else>{{ request.student.identification }}</template>
                </dd>
                <dt class="text-muted-foreground">Contexto</dt>
                <dd>{{ request.context_label }}</dd>
                <dt class="text-muted-foreground">Pedido por</dt>
                <dd>{{ request.requester }}</dd>
                <dt class="text-muted-foreground">Para</dt>
                <dd data-testid="request-recipient">{{ request.recipient_label }}</dd>
                <template v-if="request.assignee">
                    <dt class="text-muted-foreground">Assumido por</dt>
                    <dd>{{ request.assignee }}</dd>
                </template>
                <template v-if="request.due_on">
                    <dt class="text-muted-foreground">Prazo pretendido</dt>
                    <dd>{{ shortDate(request.due_on) }}</dd>
                </template>
                <template v-if="request.measure?.label">
                    <dt class="text-muted-foreground">A partir da medida</dt>
                    <dd>{{ request.measure.label }}</dd>
                </template>
                <template v-if="request.instrument">
                    <dt class="text-muted-foreground">Elemento de avaliação</dt>
                    <dd data-testid="request-instrument">
                        <Link v-if="request.instrument.href" :href="request.instrument.href" class="inline-flex min-h-11 items-center underline underline-offset-4">{{ request.instrument.label }}</Link>
                        <template v-else>{{ request.instrument.label }}</template>
                    </dd>
                </template>
                <template v-if="request.completed_with">
                    <dt class="text-muted-foreground">Concretizado no acompanhamento</dt>
                    <dd>{{ request.completed_with }}</dd>
                </template>
            </dl>

            <div class="space-y-3 rounded-lg border border-border p-3" data-testid="request-content">
                <div>
                    <h3 class="text-xs font-medium text-muted-foreground">Finalidade</h3>
                    <p class="text-sm whitespace-pre-line">{{ request.purpose ?? '—' }}</p>
                </div>
                <div v-if="request.observations">
                    <h3 class="text-xs font-medium text-muted-foreground">Observações relevantes</h3>
                    <p class="text-sm whitespace-pre-line">{{ request.observations }}</p>
                </div>
                <div v-if="request.strategies_tried">
                    <h3 class="text-xs font-medium text-muted-foreground">Estratégias já tentadas</h3>
                    <p class="text-sm whitespace-pre-line">{{ request.strategies_tried }}</p>
                </div>
            </div>

            <p v-if="request.instrument || request.kind === 'assessment_adaptations'" class="text-xs text-muted-foreground" data-testid="adaptation-independence">
                As adaptações à avaliação aplicam-se independentemente da resposta a este pedido: o pedido serve só para articular a sua aplicação com outro profissional.
            </p>

            <CollaborationRequestNotice />
        </section>

        <section v-if="request.external" class="space-y-2 rounded-lg border border-border p-3" data-testid="prepared-text">
            <div class="flex flex-wrap items-center justify-between gap-2 print:hidden">
                <h3 class="text-sm font-medium">Texto para enviar por fora</h3>
                <div class="flex flex-wrap gap-2">
                    <Button type="button" variant="outline" class="min-h-11" data-testid="copy-prepared" @click="copy">{{ copied ? 'Copiado' : 'Copiar texto' }}</Button>
                    <Button type="button" variant="outline" class="min-h-11" data-testid="print-prepared" @click="print">Imprimir</Button>
                </div>
            </div>
            <pre class="text-sm whitespace-pre-wrap font-sans">{{ preparedText }}</pre>
            <p class="text-xs text-muted-foreground print:hidden">A aplicação não envia este pedido. Reveja o texto e inclua só o necessário antes de o enviar.</p>
        </section>

        <section v-if="request.actions.length > 0" class="space-y-3 print:hidden" data-testid="request-actions">
            <h3 class="text-sm font-medium">O que pode fazer</h3>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-for="action in request.actions"
                    :key="action"
                    type="button"
                    class="min-h-11"
                    :variant="ACTIONS[action].tone === 'primary' ? 'default' : ACTIONS[action].tone === 'danger' ? 'destructive' : 'outline'"
                    :aria-pressed="chosen === action"
                    :data-testid="`action-${action}`"
                    @click="choose(action)"
                >
                    {{ ACTIONS[action].label }}
                </Button>
            </div>

            <form v-if="chosen" class="space-y-3 rounded-lg border border-border p-3" data-testid="action-form" @submit.prevent="submit(chosen)">
                <div v-if="ACTIONS[chosen].note === 'date'" class="grid gap-2">
                    <Label for="action-due">{{ ACTIONS[chosen].noteLabel }}</Label>
                    <input id="action-due" v-model="form.due_on" type="date" :min="request.today" class="h-11 w-48 rounded-md border border-border bg-transparent px-3 text-sm" data-testid="due-input" />
                    <p class="text-xs text-muted-foreground">A alteração fica no histórico, visível para as duas partes. O resto do pedido não se altera.</p>
                    <InputError :message="form.errors.due_on" />
                </div>
                <div v-else class="grid gap-2">
                    <Label for="action-note">{{ ACTIONS[chosen].noteLabel }}</Label>
                    <textarea
                        id="action-note"
                        v-model="form.note"
                        rows="3"
                        maxlength="2000"
                        :required="ACTIONS[chosen].note === 'required'"
                        class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm"
                    />
                    <SensitiveTextHint />
                    <InputError :message="form.errors.note" />
                </div>
                <div v-if="chosen === 'complete' && request.completion_accompaniments.length > 0" class="grid gap-2">
                    <Label for="action-accompaniment">Concretizado no seu acompanhamento (opcional)</Label>
                    <NativeSelect id="action-accompaniment" v-model="form.accompaniment" class="h-11">
                        <option value="">Nenhum</option>
                        <option v-for="option in request.completion_accompaniments" :key="option.ulid" :value="option.ulid">{{ option.label }}</option>
                    </NativeSelect>
                    <p class="text-xs text-muted-foreground">Só refere um acompanhamento que já tem; concluir nunca cria um.</p>
                    <InputError :message="form.errors.accompaniment" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" class="min-h-11" :disabled="form.processing" data-testid="action-confirm">Confirmar: {{ ACTIONS[chosen].label.toLowerCase() }}</Button>
                    <Button type="button" variant="ghost" class="min-h-11" @click="chosen = null">Cancelar</Button>
                </div>
            </form>
        </section>

        <p v-if="request.blocked_reason" class="rounded-md border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground print:hidden" data-testid="request-blocked">
            {{ request.blocked_reason }}
        </p>

        <section class="space-y-2 print:hidden" data-testid="request-history">
            <h3 class="text-sm font-medium">Histórico</h3>
            <ol class="space-y-2 border-l border-border pl-4">
                <li v-for="event in request.events" :key="event.ulid" class="text-sm" data-testid="request-event">
                    <p>
                        <span class="font-medium">{{ event.label }}</span>
                        <span class="text-muted-foreground"> · {{ event.actor }} · {{ dateTime(event.occurred_at) }}</span>
                    </p>
                    <p v-if="event.note" class="whitespace-pre-line text-muted-foreground">{{ event.note }}</p>
                    <p v-if="event.detail" class="text-xs text-muted-foreground" data-testid="request-event-detail">{{ event.detail }}</p>
                </li>
            </ol>
        </section>
    </div>
</template>

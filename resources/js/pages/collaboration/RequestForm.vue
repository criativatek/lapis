<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import CollaborationRequestNotice from '@/components/accompaniment/CollaborationRequestNotice.vue';
import SensitiveTextHint from '@/components/accompaniment/SensitiveTextHint.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';

/**
 * Pedir colaboração sobre um aluno (E14). Rápido no telemóvel: o tipo, a quem, a
 * finalidade — e «Mais» para as observações relevantes, as estratégias já tentadas e o
 * prazo. Só os contextos que o servidor aceita (a turma que leciona sem ser observador, ou
 * o seu acompanhamento); só os destinatários possíveis.
 *
 * Numa conta pessoal o destinatário é alguém de fora, em texto livre: a aplicação prepara o
 * texto para copiar ou imprimir, e não envia nada.
 *
 * A PARTIR DE UM ELEMENTO DE AVALIAÇÃO (o aviso de adaptações): o servidor pré-seleciona o
 * tipo, propõe o início da finalidade (texto determinístico, que quem pede edita) e o prazo
 * (a data do elemento). A adaptação aplica-se haja ou não resposta: o formulário di-lo.
 *
 * O MOMENTO (E14-3), opcional, nos «Mais»: o dia e, se quiser, o intervalo de horas. A partir
 * de um elemento de avaliação o servidor propõe o dia do elemento e as horas da aula dessa
 * turma. Quem recebe vê, só para si, se tem aula ou apoio nesse momento.
 */
type Option = { value: string; label: string };

export type Props = {
    student: { ulid: string; identification: string };
    personal: boolean;
    contexts: Option[];
    defaults: {
        context: string | null;
        kind: string | null;
        purpose: string;
        intervention_ulid: string | null;
        instrument_ulid?: string | null;
        due_on?: string | null;
        moment_on?: string | null;
        moment_starts_at?: string | null;
        moment_ends_at?: string | null;
    };
    /** O elemento de avaliação de onde o pedido parte (só o título e a data). */
    instrument?: { title: string; applied_on: string } | null;
    kinds: Option[];
    responsibilities: Option[];
    holders: { name: string; responsibilities: string[]; responsibility_label: string }[];
    members: { id: number; name: string }[];
    today: string;
    /** `accompaniment`: a organização tem a área «Educação Especial e Inclusão» — só então se mostram os seus separadores. */
    area: { organization: boolean; accompaniment?: boolean };
};

const props = defineProps<Props>();

const form = useForm({
    context: props.defaults.context ?? '',
    kind: props.defaults.kind ?? '',
    recipient_type: props.personal ? 'external' : props.holders.length > 0 ? 'accompaniers' : 'member',
    recipient_id: '' as string | number,
    recipient_responsibility: '',
    external_recipient: '',
    purpose: props.defaults.purpose,
    observations: '',
    strategies_tried: '',
    due_on: props.defaults.due_on ?? '',
    moment_on: props.defaults.moment_on ?? '',
    moment_starts_at: props.defaults.moment_starts_at ?? '',
    moment_ends_at: props.defaults.moment_ends_at ?? '',
    intervention_ulid: props.defaults.intervention_ulid ?? '',
    instrument_ulid: props.defaults.instrument_ulid ?? '',
});

function shortDate(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

/** Quem receberá um pedido à «responsabilidade competente», com a escolha feita. */
const reached = computed(() =>
    props.holders.filter((holder) => form.recipient_responsibility === '' || holder.responsibilities.includes(form.recipient_responsibility)),
);

/** Só as responsabilidades que alguém (além de quem pede) detém hoje. */
const heldResponsibilities = computed(() => props.responsibilities.filter((option) => props.holders.some((holder) => holder.responsibilities.includes(option.value))));

function submit(): void {
    form.transform((data) => ({
        ...data,
        recipient_id: data.recipient_type === 'member' ? data.recipient_id : null,
        recipient_responsibility: data.recipient_type === 'accompaniers' && data.recipient_responsibility !== '' ? data.recipient_responsibility : null,
        external_recipient: data.recipient_type === 'external' ? data.external_recipient : null,
        due_on: data.due_on === '' ? null : data.due_on,
        moment_on: data.moment_on === '' ? null : data.moment_on,
        moment_starts_at: data.moment_on === '' || data.moment_starts_at === '' ? null : data.moment_starts_at,
        moment_ends_at: data.moment_on === '' || data.moment_ends_at === '' ? null : data.moment_ends_at,
        intervention_ulid: data.intervention_ulid === '' ? null : data.intervention_ulid,
        instrument_ulid: data.instrument_ulid === '' ? null : data.instrument_ulid,
    })).post(`/colaboracao/alunos/${props.student.ulid}/pedidos`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair desta página com o formulário mexido pergunta primeiro
// (a guarda única da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Pedido de colaboração', submit });
</script>

<template>
    <Head title="Colaboração" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader title="Pedir colaboração" :description="student.identification" />

        <AccompanimentTabs v-if="area.accompaniment" current="requests" :area="area" />

        <form class="space-y-6" data-testid="request-form" @submit.prevent="submit">
            <CollaborationRequestNotice />

            <div v-if="instrument" class="space-y-1 rounded-md border border-border bg-muted/30 px-3 py-2 text-sm" data-testid="request-instrument">
                <p><span class="text-muted-foreground">Elemento de avaliação:</span> {{ instrument.title }} · {{ shortDate(instrument.applied_on) }}</p>
                <p class="text-xs text-muted-foreground">
                    As adaptações à avaliação aplicam-se independentemente da resposta a este pedido: o pedido serve só para articular a sua aplicação com outro profissional. Só você vê esta ligação ao elemento; quem recebe lê apenas o que escrever.
                </p>
            </div>

            <div v-if="contexts.length > 1" class="grid gap-2">
                <Label for="request-context">Contexto</Label>
                <NativeSelect id="request-context" v-model="form.context" class="h-11">
                    <option v-for="option in contexts" :key="option.value" :value="option.value">{{ option.label }}</option>
                </NativeSelect>
                <InputError :message="form.errors.context" />
            </div>
            <p v-else-if="contexts.length === 1" class="text-sm text-muted-foreground" data-testid="request-context-label">Contexto: {{ contexts[0].label }}</p>

            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">Tipo de pedido</legend>
                <div class="grid gap-2 sm:grid-cols-2">
                    <label v-for="option in kinds" :key="option.value" class="flex min-h-11 items-center gap-3 rounded-md border border-border px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary/5">
                        <input v-model="form.kind" type="radio" name="kind" :value="option.value" class="size-5" required />
                        {{ option.label }}
                    </label>
                </div>
                <InputError :message="form.errors.kind" />
            </fieldset>

            <fieldset v-if="personal" class="grid gap-2">
                <legend class="text-sm font-medium">Para quem</legend>
                <input
                    id="request-external"
                    v-model="form.external_recipient"
                    type="text"
                    maxlength="200"
                    required
                    aria-label="Para quem"
                    placeholder="Por exemplo: a professora de Educação Especial da escola"
                    class="h-11 rounded-md border border-border bg-transparent px-3 text-sm"
                    data-testid="request-external"
                />
                <p class="text-xs text-muted-foreground">Fica só consigo. A aplicação não envia o pedido: prepara o texto para o enviar por fora.</p>
                <InputError :message="form.errors.external_recipient ?? form.errors.recipient_type" />
            </fieldset>

            <fieldset v-else class="space-y-3">
                <legend class="text-sm font-medium">Para quem</legend>
                <div class="grid gap-2 sm:grid-cols-2">
                    <label class="flex min-h-11 items-center gap-3 rounded-md border border-border px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary/5" :class="holders.length === 0 ? 'opacity-60' : ''">
                        <input v-model="form.recipient_type" type="radio" name="recipient_type" value="accompaniers" class="size-5" :disabled="holders.length === 0" />
                        Quem acompanha o aluno
                    </label>
                    <label class="flex min-h-11 items-center gap-3 rounded-md border border-border px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary/5">
                        <input v-model="form.recipient_type" type="radio" name="recipient_type" value="member" class="size-5" />
                        Um membro da organização
                    </label>
                </div>
                <p v-if="holders.length === 0" class="text-xs text-muted-foreground">Ninguém (além de si) acompanha hoje este aluno.</p>

                <div v-if="form.recipient_type === 'accompaniers'" class="grid gap-2" data-testid="request-responsibility">
                    <Label for="request-responsibility">Com a responsabilidade</Label>
                    <NativeSelect id="request-responsibility" v-model="form.recipient_responsibility" class="h-11">
                        <option value="">Qualquer responsabilidade</option>
                        <option v-for="option in heldResponsibilities" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                    <p class="text-xs text-muted-foreground">
                        Chega a: {{ reached.map((holder) => `${holder.name} (${holder.responsibility_label})`).join('; ') || '—' }}. O primeiro a responder assume o pedido.
                    </p>
                    <InputError :message="form.errors.recipient_responsibility" />
                </div>

                <div v-if="form.recipient_type === 'member'" class="grid gap-2">
                    <Label for="request-member">Membro</Label>
                    <NativeSelect id="request-member" v-model="form.recipient_id" class="h-11" required>
                        <option value="" disabled>Escolha</option>
                        <option v-for="member in members" :key="member.id" :value="member.id">{{ member.name }}</option>
                    </NativeSelect>
                    <InputError :message="form.errors.recipient_id" />
                </div>
                <InputError :message="form.errors.recipient_type" />
            </fieldset>

            <div class="grid gap-2">
                <Label for="request-purpose">Finalidade</Label>
                <textarea
                    id="request-purpose"
                    v-model="form.purpose"
                    rows="3"
                    maxlength="2000"
                    required
                    class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm"
                    placeholder="O que pede e para quê."
                />
                <SensitiveTextHint />
                <InputError :message="form.errors.purpose" />
            </div>

            <details class="group rounded-lg border border-border" :open="form.observations !== '' || form.strategies_tried !== '' || form.due_on !== '' || form.moment_on !== ''">
                <summary class="flex min-h-11 cursor-pointer items-center justify-between px-3 text-sm font-medium">
                    Mais (opcional): observações, estratégias já tentadas, prazo, momento
                    <ChevronDown class="size-4 transition-transform group-open:rotate-180" aria-hidden="true" />
                </summary>
                <div class="space-y-4 px-3 pb-3">
                    <div class="grid gap-2">
                        <Label for="request-observations">Observações relevantes</Label>
                        <textarea id="request-observations" v-model="form.observations" rows="3" maxlength="2000" class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm" />
                        <InputError :message="form.errors.observations" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="request-strategies">Estratégias já tentadas</Label>
                        <textarea id="request-strategies" v-model="form.strategies_tried" rows="3" maxlength="2000" class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm" />
                        <InputError :message="form.errors.strategies_tried" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="request-due">Prazo pretendido</Label>
                        <input id="request-due" v-model="form.due_on" type="date" :min="today" class="h-11 w-48 rounded-md border border-border bg-transparent px-3 text-sm" />
                        <InputError :message="form.errors.due_on" />
                    </div>
                    <fieldset class="grid gap-2" data-testid="request-moment">
                        <legend class="text-sm font-medium">Momento</legend>
                        <div class="flex flex-wrap items-end gap-2">
                            <div class="grid gap-1">
                                <label for="request-moment-on" class="text-xs text-muted-foreground">Dia</label>
                                <input id="request-moment-on" v-model="form.moment_on" type="date" :min="today" class="h-11 w-44 rounded-md border border-border bg-transparent px-3 text-sm" data-testid="request-moment-on" />
                            </div>
                            <div class="grid gap-1">
                                <label for="request-moment-starts" class="text-xs text-muted-foreground">Das (opcional)</label>
                                <input id="request-moment-starts" v-model="form.moment_starts_at" type="time" class="h-11 w-32 rounded-md border border-border bg-transparent px-3 text-sm" data-testid="request-moment-starts" />
                            </div>
                            <div class="grid gap-1">
                                <label for="request-moment-ends" class="text-xs text-muted-foreground">Às</label>
                                <input id="request-moment-ends" v-model="form.moment_ends_at" type="time" class="h-11 w-32 rounded-md border border-border bg-transparent px-3 text-sm" data-testid="request-moment-ends" />
                            </div>
                        </div>
                        <p class="text-xs text-muted-foreground">Quando a colaboração deve acontecer (por exemplo, a aula do elemento de avaliação). Quem recebe vê, só para si, se tem aula ou apoio nesse momento; você não vê o horário de quem recebe.</p>
                        <InputError :message="form.errors.moment_on ?? form.errors.moment_starts_at ?? form.errors.moment_ends_at" />
                    </fieldset>
                </div>
            </details>

            <InputError :message="form.errors.intervention_ulid" />
            <InputError :message="form.errors.instrument_ulid" />

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing" data-testid="request-submit">{{ personal ? 'Preparar pedido' : 'Enviar pedido' }}</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link href="/colaboracao/pedidos">Cancelar</Link></Button>
            </div>
        </form>
    </div>
</template>

<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';

/**
 * REVER A UNIÃO de dois registos do mesmo aluno (§10.25): lado a lado, o que cada um tem (só
 * contagens, nunca conteúdo), o que fica, o que passa, o que pede atenção e o que impede. A união
 * só corre com «Unir os dois registos»; o servidor recalcula o impacto e recusa se mudou.
 */
export type ReviewCard = {
    ulid: string;
    pseudonym: string;
    name: string | null;
    process_number: string | null;
    birth_date: string | null;
    has_photo: boolean;
    classes: { label: string; status: string; enrolled_on: string }[];
    counts: Record<string, number>;
    has_profile: boolean;
};

export type MergePlan = {
    kept: ReviewCard;
    absorbed: ReviewCard;
    identity: {
        name_choice: boolean;
        process_number: string;
        birth_date: string;
        photo: string;
    };
    blockers: string[];
    attention: string[];
    notes: string[];
    /** O que passa do registo absorvido para o que fica, por tabela (só contagens). */
    moved?: Record<string, number>;
    suggestedName: 'kept' | 'absorbed';
    signature: string;
};

export type Props = { plan: MergePlan };

const props = defineProps<Props>();

const page = usePage();

const COUNTS: [string, string][] = [
    ['classes', 'Turmas'],
    ['accompaniments', 'Acompanhamentos'],
    ['measures', 'Estratégias e medidas'],
    ['goals', 'Objetivos'],
    ['supports', 'Apoios no horário'],
    ['sessions', 'Sessões de apoio'],
    ['records', 'Registos'],
    ['assessments', 'Avaliações e classificações'],
    ['reports', 'Relatórios'],
    ['attendance', 'Assiduidade'],
    ['collaborations', 'Colaborações'],
    ['handovers', 'Passagens de testemunho'],
];

const MOVED: [string, string][] = [
    ['enrollments', 'Inscrições em turmas'],
    ['accompaniments', 'Acompanhamentos'],
    ['interventions', 'Estratégias e medidas'],
    ['student_goals', 'Objetivos'],
    ['timetable_activity_participants', 'Apoios no horário'],
    ['timetable_activity_session_participants', 'Sessões de apoio'],
    ['student_notebook_entries', 'Caderno do aluno'],
    ['reports', 'Relatórios'],
    ['lesson_attendances', 'Assiduidade'],
    ['collaboration_requests', 'Pedidos de colaboração'],
    ['direct_collaboration_request_links', 'Ligações de colaboração'],
    ['support_handovers', 'Passagens de testemunho'],
];

// O que passa, por tipo de dado, só quando há alguma coisa a passar.
const movedRows = computed(() =>
    MOVED.map(([key, text]) => ({
        key,
        text,
        total: props.plan.moved?.[key] ?? 0,
    })).filter((row) => row.total > 0),
);

const form = useForm({
    keep: props.plan.kept.ulid,
    absorb: props.plan.absorbed.ulid,
    name_from: props.plan.suggestedName,
    // Só há escolha onde os dois registos têm valores diferentes; o servidor recusa sem ela.
    process_number_from: '' as '' | 'kept' | 'absorbed',
    birth_date_from: '' as '' | 'kept' | 'absorbed',
    photo_from: '' as '' | 'kept' | 'absorbed',
    signature: props.plan.signature,
    confirmed: true,
});

// Uma recusa («mudou desde a revisão») traz o impacto recalculado na mesma página: a confirmação
// seguinte tem de levar a assinatura nova, ou voltava a ser recusada.
watch(
    () => props.plan,
    (plan) => {
        form.keep = plan.kept.ulid;
        form.absorb = plan.absorbed.ulid;
        form.signature = plan.signature;
    },
);

const serverError = computed(
    () =>
        (page.props.errors as Record<string, string | undefined> | undefined)
            ?.merge ?? null,
);
const blocked = computed(() => props.plan.blockers.length > 0);

// As divergências a resolver uma a uma antes de unir.
const divergences = computed(() => {
    const { identity, kept, absorbed } = props.plan;
    const rows: {
        field: 'process_number_from' | 'birth_date_from' | 'photo_from';
        legend: string;
        keptText: string;
        absorbedText: string;
    }[] = [];

    if (identity.process_number === 'conflict') {
        rows.push({
            field: 'process_number_from',
            legend: 'Os n.os de processo são diferentes. Qual fica?',
            keptText: kept.process_number ?? '',
            absorbedText: absorbed.process_number ?? '',
        });
    }

    if (identity.birth_date === 'conflict') {
        rows.push({
            field: 'birth_date_from',
            legend: 'As datas de nascimento são diferentes. Qual fica?',
            keptText: kept.birth_date ? date(kept.birth_date) : '',
            absorbedText: absorbed.birth_date ? date(absorbed.birth_date) : '',
        });
    }

    if (identity.photo === 'both') {
        rows.push({
            field: 'photo_from',
            legend: 'Os dois têm fotografia. Qual fica? A outra é apagada depois de unir.',
            keptText: 'A fotografia do registo que se mantém',
            absorbedText: 'A fotografia do outro registo',
        });
    }

    return rows;
});
const choicesPending = computed(() =>
    divergences.value.some((row) => form[row.field] === ''),
);

function label(card: ReviewCard): string {
    return card.name ?? card.pseudonym;
}

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

const swapHref = computed(
    () =>
        `/alunos-duplicados/rever?keep=${props.plan.absorbed.ulid}&absorb=${props.plan.kept.ulid}`,
);

const identityLines = computed(() => {
    const { identity, kept, absorbed } = props.plan;
    const lines: string[] = [
        `O código do aluno que fica é ${kept.pseudonym}. O código ${absorbed.pseudonym} deixa de existir.`,
    ];

    if (identity.process_number === 'filled') {
        lines.push('O n.º de processo preenche-se com o do outro registo.');
    }

    if (identity.birth_date === 'filled') {
        lines.push('A data de nascimento preenche-se com a do outro registo.');
    }

    if (identity.photo === 'filled') {
        lines.push('A fotografia passa para o registo que se mantém.');
    }

    return lines;
});

function submit(): void {
    if (blocked.value || choicesPending.value || form.processing) {
        return;
    }

    form.post('/alunos-duplicados/unir');
}
</script>

<template>
    <Head title="Rever a união de dois alunos" />

    <div class="mx-auto w-full max-w-4xl space-y-6 p-4">
        <PageHeader
            title="Rever a união de dois alunos"
            description="Confirme a identidade nos dois registos. Consulte o histórico a preservar e os impedimentos antes de decidir. Esta página não une nada sem confirmação."
        />

        <p
            v-if="serverError"
            role="alert"
            class="rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive"
            data-testid="merge-error"
        >
            {{ serverError }}
        </p>

        <p class="text-sm" data-testid="merge-explainer">
            Escolhe-se a identidade que permanece: o código do aluno que fica e
            os dados de identificação que ainda diferem. Toda a informação
            pedagógica dos dois registos — inscrições, medidas, objetivos,
            registos, avaliações e relatórios — é reunida no aluno que fica, sem
            se perder nada.
        </p>

        <div class="grid gap-4 md:grid-cols-2">
            <section
                v-for="(card, role) in {
                    kept: plan.kept,
                    absorbed: plan.absorbed,
                }"
                :key="role"
                class="space-y-3 rounded-xl border p-4 text-sm"
                :class="role === 'kept' ? 'border-primary/50' : 'border-border'"
                :data-testid="`merge-card-${role}`"
            >
                <header class="space-y-0.5">
                    <p
                        class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                    >
                        {{
                            role === 'kept'
                                ? 'Registo que se mantém'
                                : 'Registo que se absorve'
                        }}
                    </p>
                    <p class="text-base font-medium">{{ label(card) }}</p>
                    <p class="text-xs text-muted-foreground">
                        Código {{ card.pseudonym }}
                    </p>
                    <p
                        v-if="card.process_number"
                        class="text-xs text-muted-foreground"
                    >
                        N.º de processo {{ card.process_number }}
                    </p>
                    <p
                        v-if="card.birth_date"
                        class="text-xs text-muted-foreground"
                    >
                        Nascimento {{ date(card.birth_date) }}
                    </p>
                    <p
                        v-if="card.has_photo"
                        class="text-xs text-muted-foreground"
                    >
                        Tem fotografia
                    </p>
                </header>

                <div>
                    <p class="text-xs font-medium">Turmas</p>
                    <p
                        v-if="card.classes.length === 0"
                        class="text-xs text-muted-foreground"
                    >
                        Sem turmas
                    </p>
                    <ul v-else class="text-xs text-muted-foreground">
                        <li v-for="(item, index) in card.classes" :key="index">
                            {{ item.label }} · desde {{ date(item.enrolled_on)
                            }}<template v-if="item.status !== 'active'">
                                ({{
                                    item.status === 'left'
                                        ? 'saiu'
                                        : item.status === 'transferred_out'
                                          ? 'transferido'
                                          : 'concluído'
                                }})</template
                            >
                        </li>
                    </ul>
                </div>

                <dl class="grid grid-cols-[1fr_auto] gap-x-3 gap-y-0.5 text-xs">
                    <template v-for="[key, text] in COUNTS" :key="key">
                        <dt class="text-muted-foreground">{{ text }}</dt>
                        <dd
                            class="text-right tabular-nums"
                            :data-testid="`merge-count-${role}-${key}`"
                        >
                            {{ card.counts[key] ?? 0 }}
                        </dd>
                    </template>
                    <dt class="text-muted-foreground">Perfil pedagógico</dt>
                    <dd class="text-right">
                        {{ card.has_profile ? 'Sim' : 'Não' }}
                    </dd>
                </dl>
            </section>
        </div>

        <p class="text-sm">
            <Link
                :href="swapHref"
                class="inline-flex min-h-11 items-center underline underline-offset-4"
                data-testid="merge-swap"
                >Manter o outro registo em vez deste</Link
            >
        </p>

        <section
            class="space-y-2 rounded-xl border border-border p-4 text-sm"
            data-testid="merge-identity"
        >
            <h3 class="text-base font-medium">O que fica</h3>
            <fieldset v-if="plan.identity.name_choice" class="space-y-2">
                <legend class="text-sm">Os dois têm nome. Qual fica?</legend>
                <label
                    class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-border px-3 py-2"
                >
                    <input
                        v-model="form.name_from"
                        type="radio"
                        value="kept"
                        class="size-5 shrink-0"
                        data-testid="merge-name-kept"
                    />
                    <span
                        >{{ plan.kept.name
                        }}<span
                            v-if="plan.suggestedName === 'kept'"
                            class="text-xs text-muted-foreground"
                        >
                            · o mais completo</span
                        ></span
                    >
                </label>
                <label
                    class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-border px-3 py-2"
                >
                    <input
                        v-model="form.name_from"
                        type="radio"
                        value="absorbed"
                        class="size-5 shrink-0"
                        data-testid="merge-name-absorbed"
                    />
                    <span
                        >{{ plan.absorbed.name
                        }}<span
                            v-if="plan.suggestedName === 'absorbed'"
                            class="text-xs text-muted-foreground"
                        >
                            · o mais completo</span
                        ></span
                    >
                </label>
            </fieldset>
            <fieldset
                v-for="row in divergences"
                :key="row.field"
                class="space-y-2"
                :data-testid="`merge-choice-${row.field}`"
            >
                <legend class="text-sm">{{ row.legend }}</legend>
                <label
                    class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-border px-3 py-2"
                >
                    <input
                        v-model="form[row.field]"
                        type="radio"
                        value="kept"
                        class="size-5 shrink-0"
                        :data-testid="`merge-choice-${row.field}-kept`"
                    />
                    <span>{{ row.keptText }}</span>
                </label>
                <label
                    class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-border px-3 py-2"
                >
                    <input
                        v-model="form[row.field]"
                        type="radio"
                        value="absorbed"
                        class="size-5 shrink-0"
                        :data-testid="`merge-choice-${row.field}-absorbed`"
                    />
                    <span>{{ row.absorbedText }}</span>
                </label>
            </fieldset>
            <p
                v-if="divergences.length > 0"
                class="text-xs text-muted-foreground"
            >
                O valor que não ficar continua guardado, cifrado, no registo da
                união.
            </p>
            <p v-for="line in identityLines" :key="line">{{ line }}</p>
        </section>

        <section
            class="space-y-2 rounded-xl border border-border p-4 text-sm"
            data-testid="merge-moved"
        >
            <h3 class="text-base font-medium">
                O que passa para o registo que se mantém
            </h3>
            <ul
                v-if="movedRows.length > 0"
                class="grid grid-cols-[1fr_auto] gap-x-3 gap-y-0.5 text-xs"
            >
                <template v-for="row in movedRows" :key="row.key">
                    <li class="contents">
                        <span class="text-muted-foreground">{{
                            row.text
                        }}</span>
                        <span
                            class="text-right tabular-nums"
                            :data-testid="`merge-moved-${row.key}`"
                            >{{ row.total }}</span
                        >
                    </li>
                </template>
            </ul>
            <p v-else class="text-xs text-muted-foreground">
                O registo que se absorve não tem dados associados: não há nada a
                transferir.
            </p>
            <p class="text-xs text-muted-foreground">
                Nada se perde: cada linha mantém o seu código, as suas datas e a
                sua autoria. As únicas linhas que deixam de existir são as que
                ficariam repetidas (por exemplo, uma inscrição vazia na mesma
                turma), e vêm indicadas abaixo.
            </p>
        </section>

        <section
            v-if="plan.notes.length > 0"
            class="space-y-2 rounded-xl border border-border p-4 text-sm"
            data-testid="merge-notes"
        >
            <h3 class="text-base font-medium">O que acontece</h3>
            <p>
                Passam para o registo que se mantém, com as mesmas datas e
                autoria: inscrições, acompanhamentos, medidas, objetivos,
                apoios, sessões, registos, avaliações e relatórios.
            </p>
            <ul class="list-disc space-y-1 pl-5">
                <li v-for="note in plan.notes" :key="note">{{ note }}</li>
            </ul>
        </section>
        <p v-else class="text-sm text-muted-foreground">
            Passam para o registo que se mantém, com as mesmas datas e autoria:
            inscrições, acompanhamentos, medidas, objetivos, apoios, sessões,
            registos, avaliações e relatórios.
        </p>

        <section
            v-if="plan.attention.length > 0"
            class="space-y-2 rounded-xl border border-amber-500/50 bg-amber-500/5 p-4 text-sm"
            data-testid="merge-attention"
        >
            <h3 class="text-base font-medium">Atenção</h3>
            <ul class="list-disc space-y-1 pl-5">
                <li v-for="item in plan.attention" :key="item">{{ item }}</li>
            </ul>
        </section>

        <section
            v-if="blocked"
            class="space-y-2 rounded-xl border border-destructive/40 bg-destructive/5 p-4 text-sm"
            data-testid="merge-blockers"
        >
            <h3 class="text-base font-medium">Não é possível unir ainda</h3>
            <ul class="list-disc space-y-1 pl-5">
                <li v-for="item in plan.blockers" :key="item">{{ item }}</li>
            </ul>
        </section>

        <form class="space-y-3" @submit.prevent="submit">
            <p
                class="text-sm text-muted-foreground"
                data-testid="merge-irreversible"
            >
                Unir não pode ser desfeito neste ecrã. Se se enganar, é preciso
                pedir ajuda ao suporte.
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    class="min-h-11"
                    :disabled="blocked || choicesPending || form.processing"
                    data-testid="merge-submit"
                    >Unir os dois registos</Button
                >
                <Button as-child variant="ghost" class="min-h-11"
                    ><Link href="/alunos-duplicados">Voltar</Link></Button
                >
            </div>
        </form>
    </div>
</template>

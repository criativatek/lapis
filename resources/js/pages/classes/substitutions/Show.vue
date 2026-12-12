<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { historyLine, kindLabel, shortDate, UNNAMED_TEACHER } from '@/lib/classSubstitutions';
import type { ClassSubstitution, HistoryPeriod } from '@/lib/classSubstitutions';

type Member = { id: number; name: string; in_class: boolean; titular: boolean };

type SchoolClass = {
    ulid: string;
    label: string;
    subject: string | null;
    academic_year: string;
    titulars: (string | null)[];
    /** Falso numa turma arquivada ou encerrada: consulta-se o histórico, não se altera nada. */
    open: boolean;
    teachers: { name: string | null; role: string }[];
    substitutions: ClassSubstitution[];
};

// Só o responsável da organização chega aqui. Vê quem está ligado à turma, com que papel e
// até quando — nunca o que a turma contém.
const props = defineProps<{ schoolClass: SchoolClass; members: Member[]; today: string; history: HistoryPeriod[] }>();

const base = computed(() => `/classes/substitutions/${props.schoolClass.ulid}`);
const hasTitular = computed(() => props.schoolClass.titulars.length > 0);
const candidates = computed(() => props.members.filter((member) => !member.in_class));
const transferCandidates = computed(() => props.members.filter((member) => !member.titular));

const startForm = useForm<{ member: number | null; expected_end_on: string; ends_on: string }>({
    member: null,
    expected_end_on: '',
    ends_on: '',
});

function start(): void {
    startForm
        .transform((data) => ({ member: data.member, expected_end_on: data.expected_end_on || null, ends_on: data.ends_on || null }))
        .post(base.value, { preserveScroll: true, onSuccess: () => startForm.reset() });
}

// Uma linha de datas por substituição em vigor, editada no sítio.
const dates = reactive<Record<string, { expected_end_on: string; ends_on: string }>>(
    Object.fromEntries(
        props.schoolClass.substitutions.map((item) => [item.ulid, { expected_end_on: item.expected_end_on ?? '', ends_on: item.ends_on ?? '' }]),
    ),
);

const datesForm = useForm<{ expected_end_on: string | null; ends_on: string | null }>({ expected_end_on: null, ends_on: null });

function saveDates(item: ClassSubstitution): void {
    const row = dates[item.ulid] ?? { expected_end_on: '', ends_on: '' };

    datesForm
        .transform(() => ({ expected_end_on: row.expected_end_on || null, ends_on: row.ends_on || null }))
        .put(`${base.value}/${item.ulid}`, { preserveScroll: true });
}

function end(item: ClassSubstitution): void {
    const who = item.name ?? UNNAMED_TEACHER;

    if (!confirm(`Terminar já? ${who} deixa de ter acesso a ${props.schoolClass.label} de imediato. O que escreveu fica na turma, com a autoria.`)) {
        return;
    }

    useForm({}).delete(`${base.value}/${item.ulid}`, { preserveScroll: true });
}

const transferForm = useForm<{ member: number | null; handover: boolean; handover_ends_on: string }>({
    member: null,
    handover: false,
    handover_ends_on: '',
});

function transfer(): void {
    const target = props.members.find((member) => member.id === transferForm.member);

    if (!target) {
        return;
    }

    const previous = transferForm.handover
        ? 'O titular atual fica só com consulta, até à data indicada.'
        : 'O titular atual deixa de ter acesso à turma.';

    if (!confirm(`Passar a titularidade de ${props.schoolClass.label} a ${target.name}? ${previous}`)) {
        return;
    }

    transferForm
        .transform((data) => ({
            member: data.member,
            handover: data.handover,
            handover_ends_on: data.handover ? data.handover_ends_on || null : null,
        }))
        .post(`${base.value}/transfer`, { preserveScroll: true, onSuccess: () => transferForm.reset() });
}
</script>

<template>
    <Head :title="`Substituições — ${schoolClass.label}`" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading
            :title="`Substituições — ${schoolClass.label}`"
            :description="`${schoolClass.subject ?? '—'} · ${schoolClass.academic_year}`"
        />

        <Link href="/classes/substitutions" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline">
            ← Todas as turmas
        </Link>

        <p v-if="!schoolClass.open" class="rounded-lg border border-border p-4 text-sm text-muted-foreground" data-testid="substitution-closed">
            Esta turma está arquivada ou encerrada: não aceita substituições nem mudanças de titularidade. O histórico continua disponível.
        </p>

        <!-- Quem está ligado à turma -->
        <section class="space-y-2 rounded-lg border border-border p-4">
            <h2 class="text-sm font-medium">Professores da turma</h2>
            <ul class="space-y-1 text-sm" data-testid="substitution-teachers">
                <li v-for="(teacher, index) in schoolClass.teachers" :key="index">
                    {{ teacher.name ?? UNNAMED_TEACHER }} <span class="text-muted-foreground">— {{ teacher.role }}</span>
                </li>
                <li v-if="schoolClass.teachers.length === 0" class="text-muted-foreground">Sem professor.</li>
            </ul>
        </section>

        <!-- Substituições em vigor -->
        <section v-if="schoolClass.substitutions.length > 0" class="space-y-4 rounded-lg border border-border p-4">
            <h2 class="text-sm font-medium">Em vigor</h2>

            <div v-for="item in schoolClass.substitutions" :key="item.ulid" class="space-y-3 border-t border-border pt-3 first:border-t-0 first:pt-0" data-testid="substitution-current">
                <p class="text-sm">
                    <span class="font-medium">{{ item.name ?? UNNAMED_TEACHER }}</span>
                    <span class="text-muted-foreground"> — {{ kindLabel(item.kind) }}, desde {{ shortDate(item.starts_on) }}</span>
                    <Badge v-if="item.pending" class="ml-2" :variant="item.pending.tone === 'warning' ? 'destructive' : 'secondary'">
                        {{ item.pending.label }}
                    </Badge>
                </p>

                <form v-if="dates[item.ulid]" class="grid gap-3 sm:grid-cols-[1fr_1fr_auto_auto] sm:items-end" @submit.prevent="saveDates(item)">
                    <div v-if="item.kind === 'temporary'" class="space-y-1">
                        <Label :for="`expected-${item.ulid}`">Fim previsto</Label>
                        <Input :id="`expected-${item.ulid}`" v-model="dates[item.ulid].expected_end_on" type="date" :min="today" class="min-h-11" />
                    </div>
                    <div class="space-y-1">
                        <Label :for="`ends-${item.ulid}`">Último dia de acesso</Label>
                        <Input
                            :id="`ends-${item.ulid}`"
                            v-model="dates[item.ulid].ends_on"
                            type="date"
                            :min="today"
                            :required="item.kind === 'handover'"
                            class="min-h-11"
                        />
                    </div>
                    <Button type="submit" variant="outline" class="min-h-11" :disabled="datesForm.processing">Guardar datas</Button>
                    <Button type="button" variant="destructive" class="min-h-11" data-testid="substitution-end" @click="end(item)">Terminar já</Button>
                </form>
                <InputError :message="datesForm.errors.ends_on" />
            </div>

            <p class="text-xs text-muted-foreground">
                O fim previsto é só informação: gera uma pendência, não retira o acesso. O acesso termina no fim do «último dia de acesso», ou
                quando terminar já.
            </p>
        </section>

        <!-- Iniciar substituição temporária -->
        <section v-if="schoolClass.open" class="space-y-3 rounded-lg border border-border p-4">
            <h2 class="text-sm font-medium">Substituição temporária</h2>
            <p class="text-sm text-muted-foreground">
                O substituto passa a lecionar a turma a partir de hoje, com o que é da turma. O titular mantém a titularidade e o acesso. Os
                lembretes pessoais, o caderno da turma e o restante trabalho pessoal de cada professor não passam.
            </p>

            <p v-if="!hasTitular" class="text-sm text-muted-foreground" data-testid="substitution-no-titular">
                Esta turma não tem titular: passe a titularidade a um membro antes de indicar um substituto.
            </p>

            <form v-else class="grid gap-3 sm:grid-cols-2" data-testid="substitution-start-form" @submit.prevent="start">
                <div class="space-y-1 sm:col-span-2">
                    <Label for="substitute">Substituto(a)</Label>
                    <select
                        id="substitute"
                        v-model="startForm.member"
                        required
                        class="min-h-11 w-full rounded-md border border-input bg-background px-2 text-sm"
                    >
                        <option :value="null" disabled>Escolher membro…</option>
                        <option v-for="member in candidates" :key="member.id" :value="member.id">{{ member.name }}</option>
                    </select>
                    <InputError :message="startForm.errors.member" />
                </div>
                <div class="space-y-1">
                    <Label for="expected-end">Fim previsto (opcional)</Label>
                    <Input id="expected-end" v-model="startForm.expected_end_on" type="date" :min="today" class="min-h-11" />
                    <InputError :message="startForm.errors.expected_end_on" />
                </div>
                <div class="space-y-1">
                    <Label for="effective-end">Último dia de acesso (opcional)</Label>
                    <Input id="effective-end" v-model="startForm.ends_on" type="date" :min="today" class="min-h-11" />
                    <InputError :message="startForm.errors.ends_on" />
                </div>
                <div class="sm:col-span-2">
                    <Button type="submit" class="min-h-11" :disabled="startForm.processing || startForm.member === null">Iniciar substituição</Button>
                </div>
            </form>
        </section>

        <!-- Passar a titularidade -->
        <section v-if="schoolClass.open && schoolClass.teachers.length > 0" class="space-y-3 rounded-lg border border-border p-4">
            <h2 class="text-sm font-medium">Passar a titularidade</h2>
            <p class="text-sm text-muted-foreground">
                Substituição definitiva: outro membro fica titular da turma. O titular atual deixa a turma, ou fica só com consulta durante um
                período delimitado, para a passagem de testemunho. A autoria do que já foi escrito não muda.
            </p>

            <form class="grid gap-3 sm:grid-cols-2" data-testid="substitution-transfer-form" @submit.prevent="transfer">
                <div class="space-y-1 sm:col-span-2">
                    <Label for="new-titular">Novo titular</Label>
                    <select
                        id="new-titular"
                        v-model="transferForm.member"
                        required
                        class="min-h-11 w-full rounded-md border border-input bg-background px-2 text-sm"
                    >
                        <option :value="null" disabled>Escolher membro…</option>
                        <option v-for="member in transferCandidates" :key="member.id" :value="member.id">{{ member.name }}</option>
                    </select>
                    <InputError :message="transferForm.errors.member" />
                </div>
                <label v-if="hasTitular" class="flex min-h-11 items-center gap-2 text-sm sm:col-span-2">
                    <input v-model="transferForm.handover" type="checkbox" class="size-4" />
                    O titular atual fica com consulta, para a passagem de testemunho
                </label>
                <div v-if="hasTitular && transferForm.handover" class="space-y-1">
                    <Label for="handover-end">Último dia de consulta</Label>
                    <Input id="handover-end" v-model="transferForm.handover_ends_on" type="date" :min="today" required class="min-h-11" />
                    <InputError :message="transferForm.errors.handover_ends_on" />
                </div>
                <div class="sm:col-span-2">
                    <Button type="submit" variant="outline" class="min-h-11" :disabled="transferForm.processing || transferForm.member === null">
                        Passar a titularidade
                    </Button>
                </div>
            </form>
        </section>

        <!-- Histórico -->
        <section class="space-y-2 rounded-lg border border-border p-4">
            <h2 class="text-sm font-medium">Histórico da responsabilidade por esta turma</h2>
            <p v-if="history.length === 0" class="text-sm text-muted-foreground">Sem registos.</p>
            <ol v-else class="space-y-1 text-sm" data-testid="substitution-history">
                <li v-for="(period, index) in history" :key="index">{{ historyLine(period) }}</li>
            </ol>
        </section>
    </div>
</template>

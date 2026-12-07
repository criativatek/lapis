<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { auditEventLabel } from '@/lib/auditEventLabels';

/**
 * Os alunos que já não integram a turma, com as decisões excecionais sobre
 * eles (E09): autorizar ou retirar avaliações após a saída, reativar a
 * inscrição e indicar a data de saída — e o histórico dessas decisões.
 *
 * Partilhado pela página da turma e pela página do responsável da instituição
 * (classes/EnrollmentExceptions), para que as duas digam o mesmo. As ações só
 * aparecem a quem o servidor diz que pode (`canGrant`); o servidor volta a
 * perguntar à política em cada pedido. Nada aqui mostra notas, classificações,
 * registos nem notas do professor.
 */
export type FormerStudent = {
    ulid: string;
    name: string;
    class_number: number | null;
    /** «Mudou de turma» — why they left, in words. */
    state_label: string;
    status_label?: string;
    /** YYYY-MM-DD, quando alguém a registou; nunca deduzida. */
    left_on?: string | null;
    enrolled_on?: string;
    /** E09: a autorização excecional de lançar avaliações após a saída, se existir. */
    late_assessment?: { authorized_at: string; reason: string | null } | null;
};

export type ExceptionHistoryEntry = {
    ulid: string;
    at: string;
    event: string;
    label: string;
    student: string;
    by: string | null;
    reason: string | null;
    left_on?: string | null;
};

const props = withDefaults(
    defineProps<{
        classUlid: string;
        students: FormerStudent[];
        canGrant?: boolean;
        /** Numa instituição, a frase que diz quem dá as autorizações a quem não as pode dar. */
        grantedByOwnerNote?: boolean;
        /** Null quando quem olha não pode consultar o histórico. */
        history?: ExceptionHistoryEntry[] | null;
    }>(),
    { canGrant: false, grantedByOwnerNote: false, history: null },
);

/** 2026-12-01 -> 01/12/2026, sem passar por Date (sem fuso). */
function formatDay(iso: string): string {
    const [year, month, day] = iso.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}

function formatMoment(iso: string): string {
    return new Date(iso).toLocaleString('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

const todayIso = new Date().toISOString().slice(0, 10);

// ------------------------------------------------------------------
// A data de saída. Declarado ANTES do formulário das exceções: `Show.test.ts`
// lê o último `useForm()` como o das exceções.
// ------------------------------------------------------------------
const exitDateStudent = ref<FormerStudent | null>(null);

const exitDateForm = useForm<{ left_on: string }>({ left_on: '' });

const exitDateErrors = computed(() => exitDateForm.errors as Record<string, string | undefined>);

const exitDateDialogOpen = computed({
    get: () => exitDateStudent.value !== null,
    set: (open: boolean) => {
        if (!open) {
            exitDateStudent.value = null;
        }
    },
});

function openExitDate(student: FormerStudent): void {
    exitDateForm.reset();
    exitDateForm.clearErrors();
    exitDateForm.left_on = student.left_on ?? '';
    exitDateStudent.value = student;
}

function submitExitDate(): void {
    const student = exitDateStudent.value;

    if (student === null || exitDateForm.left_on === '' || exitDateForm.processing) {
        return;
    }

    exitDateForm.put(`/classes/${props.classUlid}/students/${student.ulid}/exit-date`, {
        preserveScroll: true,
        onSuccess: () => {
            exitDateStudent.value = null;
        },
    });
}

// ------------------------------------------------------------------
// As duas exceções: justificação por escrito e confirmação expressa.
// ------------------------------------------------------------------
const exceptionAction = ref<{ kind: 'late-assessment' | 'reactivation'; student: FormerStudent } | null>(null);

const exceptionForm = useForm<{ reason: string; confirmed: boolean }>({
    reason: '',
    confirmed: false,
});

// `limit` (quota do plano) e `enrollment` (estado inválido) não são campos do
// formulário: chegam do servidor como erros de validação à parte.
const exceptionErrors = computed(() => exceptionForm.errors as Record<string, string | undefined>);

const exceptionDialogOpen = computed({
    get: () => exceptionAction.value !== null,
    set: (open: boolean) => {
        if (!open) {
            exceptionAction.value = null;
        }
    },
});

const exceptionCanSubmit = computed(
    () => exceptionForm.reason.trim().length >= 10 && exceptionForm.confirmed && !exceptionForm.processing,
);

function openException(kind: 'late-assessment' | 'reactivation', student: FormerStudent): void {
    exceptionForm.reset();
    exceptionForm.clearErrors();
    exceptionAction.value = { kind, student };
}

function submitException(): void {
    const action = exceptionAction.value;

    if (action === null || !exceptionCanSubmit.value) {
        return;
    }

    exceptionForm.post(`/classes/${props.classUlid}/students/${action.student.ulid}/${action.kind}`, {
        preserveScroll: true,
        onSuccess: () => {
            exceptionAction.value = null;
        },
    });
}

function revokeLateAssessment(student: FormerStudent): void {
    if (!confirm(`Retirar a autorização de avaliações a ${student.name}? O que já foi lançado mantém-se.`)) {
        return;
    }

    router.delete(`/classes/${props.classUlid}/students/${student.ulid}/late-assessment`, {
        preserveScroll: true,
    });
}
</script>

<template>
    <div>
        <p v-if="students.length === 0" class="text-xs text-muted-foreground" data-testid="no-former-students">
            Neste momento nenhum aluno consta como tendo saído da turma.
        </p>

        <p v-if="students.length" class="mb-3 text-xs text-muted-foreground">
            Continuam no histórico da turma: os resultados, as classificações e as avaliações intercalares dos períodos
            em que estiveram inscritos mantêm-se inalterados.
        </p>

        <ul v-if="students.length" class="divide-y divide-border/60">
            <li
                v-for="student in students"
                :key="student.ulid"
                class="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-2 text-sm"
                data-testid="former-student"
            >
                <span class="w-6 shrink-0 text-xs text-muted-foreground tabular-nums">{{ student.class_number ?? '—' }}</span>
                <span class="min-w-0">{{ student.name }}</span>
                <span class="ml-auto shrink-0 rounded-full bg-muted px-2.5 py-0.5 text-xs text-muted-foreground">{{ student.state_label }}</span>
                <span
                    v-if="student.late_assessment"
                    class="shrink-0 rounded-full bg-blue-50 px-2.5 py-0.5 text-xs text-blue-800"
                    data-testid="late-assessment-badge"
                    >Avaliações autorizadas</span
                >
                <p class="w-full pl-9 text-xs text-muted-foreground" data-testid="exit-date-line">
                    <template v-if="student.left_on">Saiu a {{ formatDay(student.left_on) }}</template>
                    <template v-else>Data de saída por indicar</template>
                </p>
                <p
                    v-if="student.late_assessment?.reason"
                    class="w-full pl-9 text-xs text-muted-foreground"
                    data-testid="late-assessment-reason"
                >
                    Justificação: {{ student.late_assessment.reason }}
                </p>
                <div v-if="canGrant" class="flex w-full flex-wrap gap-2 pl-9">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        class="min-h-11 sm:min-h-8"
                        data-testid="record-exit-date"
                        @click="openExitDate(student)"
                        >{{ student.left_on ? 'Corrigir data' : 'Indicar data de saída' }}</Button
                    >
                    <Button
                        v-if="!student.late_assessment"
                        type="button"
                        variant="outline"
                        size="sm"
                        class="min-h-11 sm:min-h-8"
                        data-testid="authorize-late-assessment"
                        @click="openException('late-assessment', student)"
                        >Autorizar avaliações</Button
                    >
                    <Button
                        v-else
                        type="button"
                        variant="outline"
                        size="sm"
                        class="min-h-11 sm:min-h-8"
                        data-testid="revoke-late-assessment"
                        @click="revokeLateAssessment(student)"
                        >Retirar autorização</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        class="min-h-11 sm:min-h-8"
                        data-testid="reactivate-enrollment"
                        @click="openException('reactivation', student)"
                        >Reativar inscrição</Button
                    >
                </div>
            </li>
        </ul>

        <p v-if="grantedByOwnerNote" class="mt-3 text-xs text-muted-foreground" data-testid="exceptions-institutional-note">
            Nesta organização, as autorizações excecionais são dadas pelo responsável da organização.
        </p>

        <details v-if="history !== null" class="mt-4 rounded-md border border-border" data-testid="exceptions-history">
            <summary class="flex min-h-11 cursor-pointer items-center px-3 py-2 text-xs font-medium select-none sm:min-h-8">
                Autorizações excecionais e saídas — histórico
                <span class="ml-1 text-muted-foreground">· {{ history.length }}</span>
            </summary>
            <p v-if="history.length === 0" class="border-t border-border px-3 py-2 text-xs text-muted-foreground">
                Ainda não há autorizações nem datas de saída registadas nesta turma.
            </p>
            <ul v-else class="divide-y divide-border/60 border-t border-border">
                <li v-for="entry in history" :key="entry.ulid" class="space-y-0.5 px-3 py-2 text-xs" data-testid="exceptions-history-entry">
                    <p>
                        <span class="text-muted-foreground">{{ formatMoment(entry.at) }}</span>
                        · <strong class="font-medium">{{ auditEventLabel(entry.event) }}</strong>
                        — {{ entry.student }}
                        <span v-if="entry.left_on"> ({{ formatDay(entry.left_on) }})</span>
                        <span v-if="entry.by" class="text-muted-foreground"> · por {{ entry.by }}</span>
                    </p>
                    <p v-if="entry.reason" class="text-muted-foreground" data-testid="exceptions-history-reason">
                        Justificação: {{ entry.reason }}
                    </p>
                </li>
            </ul>
        </details>

        <Dialog v-model:open="exitDateDialogOpen">
            <DialogContent class="sm:max-w-md">
                <form v-if="exitDateStudent" @submit.prevent="submitExitDate">
                    <DialogHeader class="space-y-2">
                        <DialogTitle>Data de saída</DialogTitle>
                        <DialogDescription>
                            Indique o dia em que {{ exitDateStudent.name }} deixou a turma. Com esta data, os elementos
                            de avaliação aplicados até esse dia continuam a aceitar notas sem autorização excecional.
                            Não se presume nenhuma data: sem ela, é sempre preciso autorizar.
                        </DialogDescription>
                    </DialogHeader>

                    <div class="grid gap-2 py-4">
                        <Label for="exit-date-input">Data de saída</Label>
                        <Input
                            id="exit-date-input"
                            v-model="exitDateForm.left_on"
                            type="date"
                            :min="exitDateStudent.enrolled_on"
                            :max="todayIso"
                            class="min-h-11 sm:min-h-9"
                            required
                            data-testid="exit-date-input"
                        />
                        <InputError :message="exitDateForm.errors.left_on" />
                        <InputError :message="exitDateErrors.enrollment" />
                    </div>

                    <DialogFooter class="gap-2">
                        <Button type="button" variant="outline" class="min-h-11" @click="exitDateDialogOpen = false">Cancelar</Button>
                        <Button
                            type="submit"
                            class="min-h-11"
                            :disabled="exitDateForm.left_on === '' || exitDateForm.processing"
                            data-testid="exit-date-submit"
                        >
                            Guardar data
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="exceptionDialogOpen">
            <DialogContent class="sm:max-w-lg">
                <form v-if="exceptionAction" @submit.prevent="submitException">
                    <DialogHeader class="space-y-2">
                        <DialogTitle>{{
                            exceptionAction.kind === 'late-assessment'
                                ? 'Autorizar avaliações após a saída'
                                : 'Reativar inscrição'
                        }}</DialogTitle>
                        <DialogDescription>
                            <template v-if="exceptionAction.kind === 'late-assessment'">
                                {{ exceptionAction.student.name }} já não frequenta a turma. Com esta autorização,
                                passa a ser possível lançar novas avaliações a este aluno, que continua a constar como
                                «{{ exceptionAction.student.status_label ?? exceptionAction.student.state_label }}».
                                Fica registado quem autorizou, quando e porquê, e pode retirá-la mais tarde.
                            </template>
                            <template v-else>
                                {{ exceptionAction.student.name }} volta à lista da turma como «Inscrito»: a data e o
                                motivo de saída são apagados e o histórico fica intacto. O aluno passa a contar para o
                                limite de alunos ativos do plano.
                            </template>
                        </DialogDescription>
                    </DialogHeader>

                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="exception-reason">Justificação</Label>
                            <textarea
                                id="exception-reason"
                                v-model="exceptionForm.reason"
                                rows="3"
                                maxlength="1000"
                                required
                                class="rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                            />
                            <InputError :message="exceptionForm.errors.reason" />
                        </div>

                        <div class="flex items-start gap-2">
                            <Checkbox
                                id="exception-confirmed"
                                :model-value="exceptionForm.confirmed"
                                class="mt-0.5"
                                @update:model-value="(value) => (exceptionForm.confirmed = value === true)"
                            />
                            <Label for="exception-confirmed" class="leading-snug font-normal">
                                Confirmo que esta exceção é necessária e que sou responsável por ela.
                            </Label>
                        </div>
                        <InputError :message="exceptionForm.errors.confirmed" />
                        <InputError :message="exceptionErrors.limit" />
                        <InputError :message="exceptionErrors.enrollment" />
                    </div>

                    <DialogFooter class="gap-2">
                        <Button type="button" variant="outline" class="min-h-11" @click="exceptionDialogOpen = false">Cancelar</Button>
                        <Button type="submit" class="min-h-11" :disabled="!exceptionCanSubmit" data-testid="exception-submit">
                            {{ exceptionAction.kind === 'late-assessment' ? 'Autorizar' : 'Reativar' }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>

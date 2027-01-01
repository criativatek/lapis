<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { useClassAccess } from '@/composables/useClassAccess';

/**
 * Faixa, no topo das páginas de uma turma, quando a pessoa só a pode consultar:
 * como observador, ou porque a turma está arquivada. Só diz o que o servidor
 * disse (`classAccess`); a reativação é um ato expresso de quem tem competência
 * para ela, por isso o botão só aparece a quem pode restaurar.
 *
 * Também é aqui que uma substituição em vigor se dá a ver a quem leciona a turma:
 * os professores com o papel («Titular», «Substituto(a)»), e, a quem substitui ou
 * está em passagem de testemunho, quem substitui e até quando.
 *
 * E ao titular que volta depois de uma substituição terminar (E15-5), uma linha sobre o
 * que foi feito na sua ausência, com a ligação para o ver. Dispensa-se: a escolha fica
 * guardada neste dispositivo, por pessoa e por substituição (`returnNotice.dismiss_key`).
 */
const { access, observer, archived, canRestore } = useClassAccess();

const substitution = computed(() => access.value?.substitution ?? null);
const mine = computed(() => substitution.value?.mine ?? null);

const returnNotice = computed(() => access.value?.returnNotice ?? null);
const dismissedKeys = ref<string[]>([]);

function readDismissed(key: string): boolean {
    try {
        return window.localStorage.getItem(key) !== null;
    } catch {
        return false;
    }
}

const showReturn = computed(
    () => returnNotice.value !== null && !dismissedKeys.value.includes(returnNotice.value.dismiss_key) && !readDismissed(returnNotice.value.dismiss_key),
);

function dismissReturn(): void {
    if (returnNotice.value === null) {
        return;
    }

    try {
        window.localStorage.setItem(returnNotice.value.dismiss_key, new Date().toISOString());
    } catch {
        // Sem armazenamento local, dispensa-se só até sair da página.
    }

    dismissedKeys.value = [...dismissedKeys.value, returnNotice.value.dismiss_key];
}

const visible = computed(
    () => access.value !== null && (observer.value || archived.value || substitution.value !== null || showReturn.value),
);

/** «2027-01-12» → «12/01/2027». */
function shortDate(value: string): string {
    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}

/** A linha de quem substitui: quem, e até quando (o fim efetivo, ou o previsto). */
const substituteLine = computed(() => {
    if (mine.value === null || mine.value.kind !== 'temporary') {
        return null;
    }

    const who = mine.value.titular === null ? 'Está a lecionar esta turma em substituição' : `Está a substituir ${mine.value.titular}`;

    if (mine.value.ends_on !== null) {
        return `${who} até ${shortDate(mine.value.ends_on)}.`;
    }

    return mine.value.expected_end_on !== null ? `${who}, com fim previsto a ${shortDate(mine.value.expected_end_on)}.` : `${who}.`;
});

/** «Durante a substituição de 12/01/2027 a 30/01/2027 (Rui Teste), foram registadas 8 aulas por outros professores.» */
const returnLine = computed(() => {
    const notice = returnNotice.value;

    if (notice === null) {
        return null;
    }

    const who = notice.name === null ? '' : ` (${notice.name})`;
    const what =
        notice.lessons === 0
            ? 'não foram registadas aulas por outros professores'
            : `${notice.lessons === 1 ? 'foi registada 1 aula' : `foram registadas ${notice.lessons} aulas`} por outros professores`;

    return `Durante a substituição de ${shortDate(notice.from)} a ${shortDate(notice.to)}${who}, ${what}.`;
});

const handoverLine = computed(() =>
    mine.value !== null && mine.value.kind === 'handover' && mine.value.ends_on !== null
        ? `Tem acesso de consulta a esta turma até ${shortDate(mine.value.ends_on)}, para a passagem de testemunho.`
        : null,
);

/** Os professores da turma, com o papel: «Ana Teste (Titular) · Rui Teste (Substituto(a))». */
const teamLine = computed(() =>
    (substitution.value?.team ?? [])
        .map((teacher) => `${teacher.name ?? 'Um professor'} (${teacher.role})`)
        .join(' · '),
);

function withdraw(): void {
    if (access.value === null) {
        return;
    }

    if (!confirm('Sair desta turma? Deixa de ter acesso a ela de imediato.')) {
        return;
    }

    router.delete(`/classes/${access.value.ulid}/substitution`);
}

// O plano pode não ter lugar para a turma ou para os seus alunos: a razão fica na própria faixa.
const restoreRefusal = ref<string | null>(null);

watch(
    () => access.value?.ulid,
    () => {
        restoreRefusal.value = null;
    },
);

function restore(): void {
    if (access.value === null) {
        return;
    }

    restoreRefusal.value = null;
    router.delete(`/classes/${access.value.ulid}/archive`, {
        preserveScroll: true,
        onError: (errors) => {
            restoreRefusal.value = errors.limit ?? null;
        },
    });
}
</script>

<template>
    <div
        v-if="visible"
        role="status"
        data-test="class-access-notice"
        class="flex flex-col gap-2 border-b px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between print:hidden"
        :class="
            observer || archived
                ? 'border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200'
                : 'border-border bg-muted/40 text-muted-foreground'
        "
    >
        <div class="flex flex-col gap-1">
            <p v-if="archived" data-test="class-access-archived">Turma arquivada — disponível só para consulta.</p>
            <p v-if="archived && restoreRefusal" role="alert" class="font-medium text-destructive" data-test="restore-refusal">
                {{ restoreRefusal }}
            </p>
            <p v-if="observer" data-test="class-access-observer">
                Está a consultar esta turma como observador. Não pode alterar os dados da turma.
            </p>
            <p v-if="substituteLine" data-test="class-access-substitute">{{ substituteLine }}</p>
            <p v-if="handoverLine" data-test="class-access-handover">{{ handoverLine }}</p>
            <p v-if="substitution" data-test="class-access-team">Professores desta turma: {{ teamLine }}</p>
            <p v-if="showReturn && returnNotice" data-test="class-access-return">{{ returnLine }}</p>
        </div>
        <div v-if="showReturn && returnNotice" class="flex flex-wrap gap-2">
            <Button as-child variant="outline" size="sm" class="min-h-11 md:min-h-9">
                <Link :href="returnNotice.href" data-test="class-access-return-link">Ver o que foi feito</Link>
            </Button>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                class="min-h-11 md:min-h-9"
                data-test="class-access-return-dismiss"
                @click="dismissReturn"
            >
                Dispensar
            </Button>
        </div>
        <Button
            v-if="archived && canRestore"
            type="button"
            variant="outline"
            size="sm"
            class="min-h-11 md:min-h-9"
            data-test="class-access-restore"
            @click="restore"
        >
            Reativar turma
        </Button>
        <Button
            v-if="mine"
            type="button"
            variant="outline"
            size="sm"
            class="min-h-11 md:min-h-9"
            data-test="class-access-withdraw"
            @click="withdraw"
        >
            {{ mine.kind === 'temporary' ? 'Terminar a minha substituição' : 'Deixar de consultar' }}
        </Button>
    </div>
</template>

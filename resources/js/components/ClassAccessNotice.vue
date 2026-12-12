<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed } from 'vue';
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
 */
const { access, observer, archived, canRestore } = useClassAccess();

const substitution = computed(() => access.value?.substitution ?? null);
const mine = computed(() => substitution.value?.mine ?? null);

const visible = computed(() => access.value !== null && (observer.value || archived.value || substitution.value !== null));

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

const handoverLine = computed(() =>
    mine.value !== null && mine.value.kind === 'handover' && mine.value.ends_on !== null
        ? `Tem acesso de consulta a esta turma até ${shortDate(mine.value.ends_on)}, para a passagem de testemunho.`
        : null,
);

/** Os professores da turma, com o papel: «Ana Teste (Titular) · Rui Teste (Substituto(a))». */
const teamLine = computed(() =>
    (substitution.value?.team ?? [])
        .map((teacher) => `${teacher.self ? 'Você' : (teacher.name ?? 'Um professor')} (${teacher.role})`)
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

function restore(): void {
    if (access.value === null) {
        return;
    }

    router.delete(`/classes/${access.value.ulid}/archive`, { preserveScroll: true });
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
                ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200'
                : 'border-border bg-muted/40 text-muted-foreground'
        "
    >
        <div class="flex flex-col gap-1">
            <p v-if="archived" data-test="class-access-archived">Turma arquivada — disponível só para consulta.</p>
            <p v-if="observer" data-test="class-access-observer">
                Está a consultar esta turma como observador. Não pode alterar os dados da turma.
            </p>
            <p v-if="substituteLine" data-test="class-access-substitute">{{ substituteLine }}</p>
            <p v-if="handoverLine" data-test="class-access-handover">{{ handoverLine }}</p>
            <p v-if="substitution" data-test="class-access-team">Professores desta turma: {{ teamLine }}</p>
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

<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Check, Copy, Printer } from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import PrintableDocument from '@/components/documents/PrintableDocument.vue';
import Heading from '@/components/Heading.vue';
import { useServerCopyOnly } from '@/composables/useServerCopyOnly';
import { statusToneClasses } from '@/lib/statusTone';

type Card = { code: string; url: string; qr: string; valid_until: string };
type Row = {
    enrollment_ulid: string;
    name: string;
    class_number: number | null;
    /** `reopened`: the teacher let an answered self-assessment be seen and changed again. */
    state: 'pending' | 'answered' | 'reopened';
    access: 'none' | 'active' | 'expired' | 'revoked';
    /** Only sent to whoever may assess the class. */
    card: Card | null;
};

const props = defineProps<{
    schoolClass: { ulid: string; label: string; subject: string };
    period: { ulid: string; label: string };
    canManage: boolean;
    /** The common address students type, without the scheme. */
    entryAddress: string;
    rows: Row[];
}>();

const CARDS_PER_SHEET = 10;

// The page holds every student's code: never redrawn from the browser's history.
const stale = useServerCopyOnly();

const base = computed(() => `/classes/${props.schoolClass.ulid}/self-assessments/${props.period.ulid}`);
const cardError = computed(() => usePage().props.errors?.card as string | undefined);

const printable = computed(() => props.rows.filter((row) => row.card !== null));
const unanswered = computed(() => printable.value.filter((row) => row.state !== 'answered'));
const missing = computed(() => props.rows.filter((row) => row.card === null && row.state !== 'answered').length);

/** What the next print holds: everyone, unless a button narrowed it. */
const selection = ref<string[] | null>(null);

const sheets = computed(() => {
    const chosen = selection.value === null ? printable.value : printable.value.filter((row) => selection.value?.includes(row.enrollment_ulid));
    const pages: Row[][] = [];

    for (let start = 0; start < chosen.length; start += CARDS_PER_SHEET) {
        pages.push(chosen.slice(start, start + CARDS_PER_SHEET));
    }

    return pages;
});

async function print(rows: Row[] | null): Promise<void> {
    selection.value = rows === null ? null : rows.map((row) => row.enrollment_ulid);
    await nextTick();
    window.print();
}

function printAll(): void {
    selection.value = null;
}

onMounted(() => window.addEventListener('afterprint', printAll));
onBeforeUnmount(() => window.removeEventListener('afterprint', printAll));

const copied = ref<string | null>(null);

async function copy(row: Row): Promise<void> {
    if (row.card === null) {
        return;
    }

    await navigator.clipboard.writeText(row.card.url);
    copied.value = row.enrollment_ulid;
    setTimeout(() => {
        if (copied.value === row.enrollment_ulid) {
            copied.value = null;
        }
    }, 2000);
}

const busy = ref(false);
const options = {
    preserveScroll: true,
    onStart: () => {
        busy.value = true;
    },
    onFinish: () => {
        busy.value = false;
    },
};

function issueMissing(): void {
    router.post(`${base.value}/cards`, {}, options);
}

function reissue(row: Row): void {
    if (row.card !== null && !window.confirm(`Anular o cartão de ${row.name} e gerar outro? O código atual deixa de funcionar.`)) {
        return;
    }

    router.post(`${base.value}/cards/${row.enrollment_ulid}`, {}, options);
}

function revoke(row: Row): void {
    if (!window.confirm(`Anular o cartão de ${row.name}? O código deixa de funcionar.`)) {
        return;
    }

    router.delete(`${base.value}/cards/${row.enrollment_ulid}`, options);
}

function reopen(row: Row): void {
    if (!window.confirm(`Reabrir a autoavaliação de ${row.name}? Com o cartão novo, o aluno volta a ver e a poder alterar as respostas guardadas.`)) {
        return;
    }

    router.post(`${base.value}/cards/${row.enrollment_ulid}/reopen`, {}, options);
}

const stateLabels = { pending: 'Por responder', answered: 'Respondeu', reopened: 'Reaberta' };
const stateTones = { pending: 'pending', answered: 'submitted', reopened: 'in_progress' };
const accessLabels = { none: 'Sem cartão', revoked: 'Cartão anulado', expired: 'Código expirado', active: '' };

const button =
    'inline-flex min-h-11 items-center gap-1.5 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40 disabled:opacity-50';
</script>

<template>
    <Head :title="`Cartões de autoavaliação — ${schoolClass.label}`" />

    <div v-if="!stale" class="mx-auto w-full max-w-3xl space-y-4 p-4">
        <div>
            <Heading :title="`Cartões de autoavaliação — ${schoolClass.label}`" :description="`${schoolClass.subject} · ${period.label}`" />
            <Link :href="base" class="text-sm text-muted-foreground hover:underline">← Voltar à turma</Link>
        </div>

        <p class="text-sm text-muted-foreground">
            Cada aluno tem o seu cartão, com um código pessoal e um QR, válido durante 7 dias. Sem telemóvel, o aluno abre
            <span class="font-medium break-all text-foreground">{{ entryAddress }}</span> no computador da escola e escreve o código.
        </p>
        <p class="text-sm text-muted-foreground">
            Entregue a cada aluno apenas o seu cartão: o código e a ligação são pessoais. Depois de respondida, a autoavaliação só volta a
            abrir para o aluno se a reabrir.
        </p>

        <p v-if="!canManage" role="status" class="rounded-md border border-border bg-muted/30 px-3 py-2 text-sm" data-test="consultation-only">
            Pode consultar quem já respondeu. Gerar, imprimir ou anular cartões cabe a quem avalia a turma.
        </p>

        <p v-if="cardError" role="alert" class="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
            {{ cardError }}
        </p>

        <div v-if="canManage" class="flex flex-wrap gap-2">
            <button type="button" :class="button" :disabled="busy || missing === 0" data-test="issue-cards" @click="issueMissing">
                Gerar cartões em falta ({{ missing }})
            </button>
            <button type="button" :class="button" :disabled="printable.length === 0" data-test="print-all" @click="print(null)">
                <Printer class="size-4" />
                Imprimir todos
            </button>
            <button type="button" :class="button" :disabled="unanswered.length === 0" data-test="print-unanswered" @click="print(unanswered)">
                <Printer class="size-4" />
                Imprimir quem falta responder
            </button>
        </div>

        <ul class="divide-y divide-border overflow-hidden rounded-lg border border-border">
            <li v-for="row in rows" :key="row.enrollment_ulid" class="space-y-2 px-4 py-3" data-test="student-row">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm text-muted-foreground tabular-nums">{{ row.class_number ?? '—' }}</span>
                    <span class="font-medium">{{ row.name }}</span>
                    <span class="rounded-full px-2 py-0.5 text-xs" :class="statusToneClasses(stateTones[row.state])">{{ stateLabels[row.state] }}</span>
                    <span v-if="row.access !== 'active'" class="text-xs text-muted-foreground">{{ accessLabels[row.access] }}</span>
                </div>

                <p v-if="row.card" class="text-xs text-muted-foreground">
                    Código <span class="font-mono text-sm font-medium text-foreground">{{ row.card.code }}</span> · válido até
                    {{ row.card.valid_until }}
                </p>

                <div v-if="canManage" class="flex flex-wrap gap-2">
                    <template v-if="row.card">
                        <button type="button" :class="button" title="Ligação pessoal: envie-a apenas a este aluno" @click="copy(row)">
                            <Check v-if="copied === row.enrollment_ulid" class="size-4 text-emerald-600" />
                            <Copy v-else class="size-4" />
                            {{ copied === row.enrollment_ulid ? 'Copiada' : 'Copiar ligação pessoal' }}
                        </button>
                        <button type="button" :class="button" @click="print([row])">
                            <Printer class="size-4" />
                            Imprimir cartão
                        </button>
                    </template>
                    <button v-if="row.state !== 'answered'" type="button" :class="button" :disabled="busy" @click="reissue(row)">
                        {{ row.card ? 'Anular e reemitir' : 'Gerar cartão' }}
                    </button>
                    <button v-if="row.card" type="button" :class="button" :disabled="busy" @click="revoke(row)">Anular</button>
                    <button v-if="row.state === 'answered'" type="button" :class="button" :disabled="busy" @click="reopen(row)">Reabrir</button>
                </div>
            </li>
        </ul>
    </div>

    <!-- The sheet that is printed: A4, 2 × 5 cards with cut lines. Never on screen. -->
    <PrintableDocument v-if="!stale && canManage && sheets.length > 0" compact class="hidden print:block">
        <div v-for="(sheet, sheetIndex) in sheets" :key="sheetIndex" class="card-sheet" data-test="card-sheet">
            <article v-for="row in sheet" :key="row.enrollment_ulid" class="access-card" data-test="access-card">
                <div class="access-card-text">
                    <p class="access-card-name">{{ row.class_number === null ? '' : `N.º ${row.class_number} · ` }}{{ row.name }}</p>
                    <p class="access-card-small">{{ schoolClass.label }} · {{ schoolClass.subject }} · {{ period.label }}</p>
                    <p class="access-card-small">Autoavaliação: vai a</p>
                    <p class="access-card-address">{{ entryAddress }}</p>
                    <p class="access-card-small">e escreve o código</p>
                    <p class="access-card-code">{{ row.card?.code }}</p>
                    <p class="access-card-small">Válido até {{ row.card?.valid_until }}</p>
                    <p class="access-card-warning">Este cartão é só teu. Não o partilhes nem fotografes.</p>
                </div>
                <div class="access-card-qr">
                    <img :src="row.card?.qr" alt="Código QR pessoal" />
                    <p class="access-card-small">ou lê o QR</p>
                </div>
            </article>
        </div>
    </PrintableDocument>
</template>

<style scoped>
/* Millimetres: the sheet is paper, never a screen. 190 × 275 mm inside the 10 mm margins. */
.card-sheet {
    display: grid;
    grid-template-columns: repeat(2, 95mm);
    grid-auto-rows: 54.5mm;
    break-after: page;
    page-break-after: always;
}

.card-sheet:last-child {
    break-after: auto;
    page-break-after: auto;
}

.access-card {
    box-sizing: border-box;
    display: flex;
    gap: 2mm;
    overflow: hidden;
    padding: 3mm;
    border: 0.2mm dashed #000;
    break-inside: avoid;
}

.access-card-text {
    min-width: 0;
    flex: 1;
    overflow-wrap: anywhere;
}

.access-card-text p {
    margin: 0 0 0.6mm;
    line-height: 1.2;
}

.access-card-name {
    font-size: 10pt;
    font-weight: 700;
}

.access-card-small {
    font-size: 7.5pt;
}

.access-card-address {
    font-size: 9pt;
    font-weight: 700;
}

.access-card-code {
    font-family: ui-monospace, Consolas, monospace;
    font-size: 16pt;
    font-weight: 700;
    letter-spacing: 0.5pt;
}

.access-card-warning {
    font-size: 7pt;
    font-weight: 700;
}

.access-card-qr {
    display: flex;
    width: 32mm;
    flex: none;
    flex-direction: column;
    align-items: center;
    justify-content: center;
}

.access-card-qr img {
    width: 32mm;
    height: 32mm;
}
</style>

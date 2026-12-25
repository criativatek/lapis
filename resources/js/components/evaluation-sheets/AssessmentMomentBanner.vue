<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { AssessmentMomentBanner } from '@/types';

/**
 * A QUE MOMENTO ESTE REGISTO PERTENCE, dito em duas linhas.
 *
 * Duas apresentações do mesmo facto: a faixa de uma pauta guardada aberta
 * (diz a leitura que se vê e liga à outra) e a etiqueta discreta de uma
 * avaliação intercalar. Em ambas, uma versão substituída diz-o, mostra o
 * motivo com que foi substituída e liga à versão válida; um momento ANULADO
 * di-lo, com quem, quando e porquê, e que o conteúdo continua consultável.
 *
 * SÓ LEITURA do que o servidor enviou: nenhum controlo escreve aqui.
 */
const props = defineProps<{
    classUlid: string;
    moment: AssessmentMomentBanner;
    /** `banner`: faixa de uma pauta; `tag`: etiqueta de uma intercalar. */
    variant?: 'banner' | 'tag';
}>();

const dateTimeFormatter = new Intl.DateTimeFormat('pt-PT', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
});

const versionText = computed(() => `Versão ${props.moment.version} — ${props.moment.status_label}`);

const annulmentDate = computed(() =>
    props.moment.annulled_at ? dateTimeFormatter.format(new Date(props.moment.annulled_at)) : null,
);

const chainAnnulmentDate = computed(() =>
    props.moment.chain_annulment?.annulled_at ? dateTimeFormatter.format(new Date(props.moment.chain_annulment.annulled_at)) : null,
);

const tone = computed(() => {
    if (props.moment.is_valid) {
        return 'valid';
    }

    return props.moment.is_annulled || props.moment.chain_annulment ? 'annulled' : 'superseded';
});

const validHref = computed(() => {
    const link = props.moment.valid_version;

    if (link === null) {
        return null;
    }

    if (link.sheet_ulid !== null) {
        return `/classes/${props.classUlid}/pauta-avaliacao/historico/${link.sheet_ulid}`;
    }

    return link.interim_ulid === null ? null : `/classes/${props.classUlid}/avaliacoes-intercalares/${link.interim_ulid}`;
});
</script>

<template>
    <div
        v-if="variant === 'tag'"
        class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground"
        data-testid="moment-tag"
    >
        <span
            class="rounded-full border px-2 py-0.5 font-medium"
            :class="
                tone === 'valid'
                    ? 'border-border bg-muted/40'
                    : tone === 'annulled'
                      ? 'border-red-300 bg-red-50 text-red-900'
                      : 'border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200'
            "
        >
            Momento · {{ versionText }}
        </span>
        <span v-if="moment.is_legacy && moment.legacy_note" data-testid="moment-legacy-note">{{ moment.legacy_note }}</span>
        <span v-if="moment.is_annulled" data-testid="moment-annulled-text">
            Anulado<template v-if="moment.annulled_by"> por {{ moment.annulled_by }}</template
            ><template v-if="annulmentDate"> em {{ annulmentDate }}</template>. Motivo: {{ moment.annulment_reason }}. Continua
            consultável, mas já não conta como momento consolidado.
        </span>
        <span v-else-if="moment.chain_annulment" data-testid="moment-chain-annulled-text">
            Substituída por uma retificação, e o momento foi depois anulado. Motivo: {{ moment.chain_annulment.reason }}.
        </span>
        <template v-else-if="!moment.is_valid">
            <span v-if="moment.superseded_by?.reason">
                Substituída por uma retificação. Motivo: {{ moment.superseded_by.reason }}
            </span>
            <span v-else>Substituída por uma retificação.</span>
            <Link v-if="validHref" :href="validHref" class="font-medium text-foreground hover:underline">
                Ver a versão {{ moment.valid_version?.version }} (válida)
            </Link>
        </template>
    </div>

    <div
        v-else
        class="rounded-lg border px-4 py-3 text-sm"
        :class="
            tone === 'valid'
                ? 'border-border bg-muted/20'
                : tone === 'annulled'
                  ? 'border-red-300 bg-red-50 text-red-900'
                  : 'border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200'
        "
        data-testid="moment-banner"
    >
        <p class="font-medium">
            Momento: {{ moment.title }} · {{ moment.kind_label }} · {{ versionText }}
        </p>
        <p v-if="moment.is_legacy && moment.legacy_note" class="mt-1" data-testid="moment-legacy-note">
            {{ moment.legacy_note }}
        </p>
        <p v-if="moment.has_custom_interval" class="mt-1" data-testid="moment-interval">
            Intervalo personalizado: <strong>{{ moment.interval_label }}</strong>
        </p>
        <p v-if="moment.reading_label" class="mt-1">
            Está a ver a <strong>{{ moment.reading_label.toLowerCase() }}</strong>.
            <Link
                v-if="moment.other_reading"
                :href="`/classes/${classUlid}/pauta-avaliacao/historico/${moment.other_reading.ulid}`"
                class="font-medium underline-offset-2 hover:underline"
            >
                Ver a {{ (moment.other_reading.reading_label ?? `leitura ${moment.other_reading.scope_label}`).toLowerCase() }}
            </Link>
        </p>
        <p v-if="moment.rectification_reason" class="mt-1">
            Motivo da retificação que criou esta versão: {{ moment.rectification_reason }}
        </p>
        <p v-if="moment.is_annulled" class="mt-1" data-testid="moment-annulled-text">
            Este momento foi anulado<template v-if="moment.annulled_by"> por {{ moment.annulled_by }}</template
            ><template v-if="annulmentDate"> em {{ annulmentDate }}</template>. Motivo: {{ moment.annulment_reason }}. Nada
            foi apagado e o conteúdo continua consultável, mas já não conta como momento consolidado.
        </p>
        <p v-else-if="moment.chain_annulment" class="mt-1" data-testid="moment-chain-annulled-text">
            Esta versão foi substituída por uma retificação e o momento foi depois anulado<template v-if="chainAnnulmentDate">
                em {{ chainAnnulmentDate }}</template
            >. Motivo: {{ moment.chain_annulment.reason }}. Preserva-se como estava e já não conta como momento consolidado.
        </p>
        <template v-else-if="!moment.is_valid">
            <p class="mt-1">
                Esta versão foi substituída
                <template v-if="moment.superseded_by">
                    em {{ dateTimeFormatter.format(new Date(moment.superseded_by.confirmed_at)) }}
                </template>
                e preserva-se como estava.
                <template v-if="moment.superseded_by?.reason">Motivo: {{ moment.superseded_by.reason }}</template>
            </p>
            <p v-if="validHref" class="mt-1">
                <Link :href="validHref" class="font-medium underline-offset-2 hover:underline">
                    Ver a versão {{ moment.valid_version?.version }} (válida)
                </Link>
            </p>
        </template>
    </div>
</template>

<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import RequestAccessButton from '@/components/experimental-areas/RequestAccessButton.vue';
import LandingFooter from '@/components/landing/LandingFooter.vue';
import LandingHeader from '@/components/landing/LandingHeader.vue';
import { useLightThemeLock } from '@/composables/useLightThemeLock';

/**
 * Uma página legal — Termos ou Privacidade, o mesmo componente para as duas.
 *
 * O TEXTO NÃO ESTÁ AQUI, e é deliberado: com o SSR do Inertia desligado, texto
 * escrito num `.vue` não chega à resposta e nenhum teste de servidor lhe pode
 * tocar. Vem de `App\Support\Legal\LegalDocuments`, viaja no payload, e é lá
 * que está afirmado por testes. Este ficheiro só decide como se lê.
 *
 * UMA COLUNA ESTREITA, sem cartões nem caixas. Um documento legal legível é um
 * documento legal que alguém chega ao fim de ler — `max-w-3xl` é a medida que
 * o resto da página já usa para prosa longa (ver LandingFinalCta).
 *
 * O cabeçalho e o rodapé são os da landing: quem chega aqui a partir de uma
 * pesquisa deve reconhecer o mesmo sítio, e deve conseguir sair para o produto.
 */

/** `id`: a âncora permanente de uma secção (p. ex. `/termos#declaracao-de-responsabilidade`). */
type Section = { heading: string; body: string[]; id?: string };

type Related = { label: string; href: string };

type LegalDocument = {
    title: string;
    /** `null` só nas condições de uma área experimental sem data de vigência configurada. */
    effective_from: string | null;
    intro: string;
    sections: Section[];
    related: Related[];
    /** Uma versão nova já anunciada, com a data em que entra em vigor e onde a ler. */
    upcoming?: { effective_from: string; href: string } | null;
    /** Esta página É a versão anunciada (ainda não em vigor). */
    preview?: boolean;
    /** Esta página é uma versão anterior, lida por data: `until` é o último dia em que vigorou. */
    superseded?: { until: string } | null;
    /** A cópia que a pessoa aceitou (condições de uma área experimental): `effective_from` é o dia da aceitação. */
    accepted_copy?: boolean;
    /**
     * As condições de uma área experimental: as datas escrevem-se em DD/MM/AAAA, como no resto da
     * área. Os textos legais gerais ficam por extenso.
     */
    experimental_area?: boolean;
};

type Controller = {
    name: string | null;
    vat: string | null;
    address: string | null;
    privacy_email: string | null;
    complete: boolean;
};

/**
 * Uma versão do documento, lida por data (`?versao=AAAA-MM-DD`): a anterior, a em vigor ou uma
 * que ainda não entrou em vigor. `viewing` é a que esta página mostra.
 */
type VersionLink = {
    effective_from: string;
    href: string;
    kind: 'previous' | 'current' | 'next';
    viewing: boolean;
};

const props = defineProps<{
    document: LegalDocument;
    controller: Controller;
    /** As versões do documento, quando há mais do que uma (Termos, Política, Acordo, subcontratantes). */
    versions?: VersionLink[];
    /** Só nas condições de uma área experimental com os pedidos abertos: o botão do pedido. */
    requestAccess?: {
        area: string;
        label: string;
        /** Como se adere: pedir (`request`) ou ativar (`self_service`). */
        activation?: 'request' | 'self_service';
    } | null;
}>();

const page = usePage();
const authenticated = computed(() => page.props.auth.user !== null);

/** A página deste documento sem `?versao=…`: a versão em vigor. */
const currentPath = computed(() => page.url.split('?')[0]);

useLightThemeLock();

/** Consultar, guardar e imprimir: o navegador imprime ou guarda em PDF a página tal como está. */
function printDocument(): void {
    window.print();
}

/** «27 de agosto de 2026», a partir de «2026-08-27». */
function longDate(iso: string): string {
    const parsed = new Date(`${iso}T00:00:00`);

    return Number.isNaN(parsed.getTime())
        ? iso
        : new Intl.DateTimeFormat('pt-PT', {
              day: 'numeric',
              month: 'long',
              year: 'numeric',
          }).format(parsed);
}

const versionKind: Record<VersionLink['kind'], string> = {
    previous: 'anterior',
    current: 'em vigor',
    next: 'por entrar em vigor',
};

const supersededUntil = computed(() =>
    props.document.superseded
        ? longDate(props.document.superseded.until)
        : null,
);

const upcomingFrom = computed(() =>
    props.document.upcoming
        ? longDate(props.document.upcoming.effective_from)
        : null,
);

/** «04/01/2027», a partir de «2027-01-04» (as condições de uma área experimental). */
function shortDate(iso: string): string {
    const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);

    return parts ? `${parts[3]}/${parts[2]}/${parts[1]}` : iso;
}

const effectiveFrom = computed(() => {
    if (props.document.effective_from === null) {
        return null;
    }

    if (props.document.experimental_area) {
        return shortDate(props.document.effective_from);
    }

    const parsed = new Date(`${props.document.effective_from}T00:00:00`);

    return Number.isNaN(parsed.getTime())
        ? props.document.effective_from
        : new Intl.DateTimeFormat('pt-PT', {
              day: 'numeric',
              month: 'long',
              year: 'numeric',
          }).format(parsed);
});

/**
 * O que falta da identidade do responsável, dito por extenso.
 *
 * Um valor por definir aparece como «por definir» — nunca como um nome
 * plausível. Uma página que existe para ser verdadeira não pode abrir com uma
 * morada inventada.
 */
const identity = computed(() =>
    [
        { label: 'Entidade', value: props.controller.name },
        { label: 'NIF', value: props.controller.vat },
        { label: 'Morada', value: props.controller.address },
        {
            label: 'Contacto para privacidade',
            value: props.controller.privacy_email,
        },
    ].map((row) => ({ ...row, missing: row.value === null })),
);
</script>

<template>
    <Head :title="`${document.title} — Lapispro`" />

    <div class="min-h-screen bg-background text-foreground">
        <a
            href="#documento"
            class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-[60] focus:rounded-md focus:bg-primary focus:px-4 focus:py-2 focus:text-sm focus:font-medium focus:text-primary-foreground"
        >
            Saltar para o conteúdo
        </a>

        <LandingHeader class="print:hidden" :authenticated="authenticated" />

        <main
            id="documento"
            class="mx-auto w-full max-w-3xl px-6 py-16 sm:px-8 sm:py-24"
        >
            <article>
                <h1
                    class="text-3xl font-semibold tracking-tight text-balance sm:text-4xl"
                >
                    {{ document.title }}
                </h1>

                <p
                    v-if="effectiveFrom"
                    class="mt-3 text-sm text-muted-foreground"
                >
                    <template v-if="document.preview">
                        Versão que entra em vigor em {{ effectiveFrom }}. Até
                        lá, vale a
                        <a
                            :href="currentPath"
                            class="underline underline-offset-4"
                            >versão atual</a
                        >.
                    </template>
                    <template v-else-if="supersededUntil">
                        Versão anterior, em vigor de {{ effectiveFrom }} a
                        {{ supersededUntil }}. Hoje vale a
                        <a
                            :href="currentPath"
                            class="underline underline-offset-4"
                            >versão atual</a
                        >.
                    </template>
                    <template v-else-if="document.accepted_copy"
                        >Aceite em {{ effectiveFrom }}</template
                    >
                    <template v-else
                        >Em vigor desde {{ effectiveFrom }}</template
                    >
                </p>

                <!-- A versão nova anunciada com antecedência: diz-se aqui, na página em vigor, e dá-se a ler. -->
                <p
                    v-if="document.upcoming"
                    class="mt-3 rounded-md border border-border bg-muted/40 px-4 py-3 text-sm"
                    role="status"
                    data-test="legal-upcoming"
                >
                    Uma nova versão entra em vigor em
                    <strong>{{ upcomingFrom }}</strong
                    >:
                    <a
                        :href="document.upcoming.href"
                        class="font-medium underline underline-offset-4"
                        >ler a nova versão</a
                    >.
                </p>

                <p
                    v-if="document.related.length"
                    class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground"
                >
                    <span>Ver também:</span>
                    <template
                        v-for="(item, index) in document.related"
                        :key="item.href"
                    >
                        <span v-if="index > 0" aria-hidden="true">·</span>
                        <a
                            :href="item.href"
                            class="rounded underline underline-offset-4 transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >{{ item.label }}</a
                        >
                    </template>
                </p>

                <!-- As versões do documento: a anterior continua a ler-se depois de uma versão nova, e a
                     que vem lê-se antes de entrar em vigor. -->
                <p
                    v-if="versions && versions.length > 1"
                    class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground print:hidden"
                    data-test="legal-versions"
                >
                    <span>Versões:</span>
                    <template
                        v-for="(version, index) in versions"
                        :key="version.effective_from"
                    >
                        <span v-if="index > 0" aria-hidden="true">·</span>
                        <span
                            v-if="version.viewing"
                            aria-current="page"
                            class="font-medium text-foreground"
                            >{{ longDate(version.effective_from) }} ({{
                                versionKind[version.kind]
                            }})</span
                        >
                        <a
                            v-else
                            :href="version.href"
                            class="rounded underline underline-offset-4 transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >{{ longDate(version.effective_from) }} ({{
                                versionKind[version.kind]
                            }})</a
                        >
                    </template>
                </p>

                <p class="mt-2 text-sm text-muted-foreground print:hidden">
                    <button
                        type="button"
                        class="inline-flex min-h-11 items-center rounded underline underline-offset-4 transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-0"
                        data-test="legal-print"
                        @click="printDocument"
                    >
                        Imprimir ou guardar em PDF
                    </button>
                </p>

                <p
                    class="mt-6 text-lg leading-relaxed text-pretty text-foreground"
                >
                    {{ document.intro }}
                </p>

                <section
                    v-for="section in document.sections"
                    :id="section.id"
                    :key="section.heading"
                    class="mt-12 scroll-mt-24 border-t border-border/70 pt-8"
                    :data-test="
                        section.id ? `legal-section-${section.id}` : undefined
                    "
                >
                    <h2
                        class="text-xl font-semibold tracking-tight text-balance"
                    >
                        {{ section.heading }}
                    </h2>

                    <p
                        v-for="(paragraph, index) in section.body"
                        :key="index"
                        class="mt-4 leading-relaxed text-pretty text-muted-foreground"
                    >
                        {{ paragraph }}
                    </p>
                </section>

                <!-- Condições de uma área experimental com os pedidos abertos: o pedido logo a seguir. -->
                <section
                    v-if="requestAccess"
                    class="mt-12 border-t border-border/70 pt-8"
                    data-test="legal-request-access"
                >
                    <p class="mb-4 text-sm text-muted-foreground">
                        <template
                            v-if="requestAccess.activation === 'self_service'"
                        >
                            Para aderir, ative o acesso: no passo seguinte
                            aceita estas condições e a área fica disponível de
                            imediato.
                        </template>
                        <template v-else>
                            Para aderir, peça o acesso: no passo seguinte aceita
                            estas condições e envia o pedido. A resposta aparece
                            na aplicação.
                        </template>
                    </p>
                    <RequestAccessButton
                        :area="requestAccess.area"
                        :label="requestAccess.label"
                    />
                </section>

                <!-- A identidade fecha o documento, com o que falta dito por
                     extenso em vez de preenchido com um exemplo. -->
                <section class="mt-12 border-t border-border/70 pt-8">
                    <h2 class="text-xl font-semibold tracking-tight">
                        Quem é o responsável
                    </h2>

                    <dl class="mt-4 space-y-2.5 text-sm">
                        <div
                            v-for="row in identity"
                            :key="row.label"
                            class="flex flex-col gap-0.5 sm:flex-row sm:gap-3"
                        >
                            <dt
                                class="shrink-0 font-medium text-foreground sm:w-56"
                            >
                                {{ row.label }}
                            </dt>
                            <dd
                                class="min-w-0 text-pretty"
                                :class="
                                    row.missing
                                        ? 'text-muted-foreground/70 italic'
                                        : 'text-muted-foreground'
                                "
                            >
                                <template v-if="row.missing"
                                    >Por definir</template
                                >
                                <template v-else>{{ row.value }}</template>
                            </dd>
                        </div>
                    </dl>

                    <p
                        v-if="!controller.complete"
                        class="mt-5 rounded-lg border border-border/70 bg-muted/40 p-4 text-sm leading-relaxed text-pretty text-muted-foreground dark:bg-muted/15"
                    >
                        Alguns destes elementos ainda não estão publicados.
                        Serão acrescentados a esta página assim que estiverem
                        definidos.
                    </p>
                </section>
            </article>
        </main>

        <LandingFooter class="print:hidden" :authenticated="authenticated" />
    </div>
</template>

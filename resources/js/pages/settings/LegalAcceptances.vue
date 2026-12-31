<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { edit } from '@/routes/profile';

/**
 * Configurações › Perfil › «Condições aceites»: o que esta pessoa aceitou, quando e em que versões,
 * com o texto exato de cada documento para consultar, guardar e imprimir. A aceitação do registo
 * anterior a este modelo aparece como era — só a versão dos Termos e a data —, sem lhe atribuir
 * versões que não foram aceites.
 */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Definições de perfil', href: edit() },
            { title: 'Condições aceites', href: '/settings/condicoes-aceites' },
        ],
    },
});

type Acceptance = {
    ulid: string;
    context: 'registration' | 'reconfirmation';
    context_label: string;
    accepted_at: string;
    terms_version: string;
    processing_version: string;
    privacy_version: string;
    declaration_version: string;
    text_hash: string;
    organization: string | null;
    documents: { key: string; label: string; href: string }[];
};

defineProps<{
    required: boolean;
    current: boolean;
    declaration_version: string | null;
    registration: { terms_version: string; accepted_at: string | null } | null;
    acceptances: Acceptance[];
}>();

/** «2027-01-08» → «08/01/2027». */
function shortDate(iso: string): string {
    const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);

    return parts ? `${parts[3]}/${parts[2]}/${parts[1]}` : iso;
}
</script>

<template>
    <Head title="Condições aceites" />

    <h1 class="sr-only">Condições aceites</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Condições aceites"
            description="As versões dos documentos que aceitou, quando, e o texto exato de cada uma."
        />

        <p
            v-if="required && !current"
            role="status"
            class="rounded-lg border border-amber-500/50 bg-amber-500/10 px-3 py-2 text-sm"
            data-test="legal-acceptance-pending"
        >
            Tem as condições de utilização atualizadas por aceitar.
            <Link
                href="/condicoes-de-utilizacao/atualizacao"
                class="font-medium underline underline-offset-4"
                >Rever e aceitar</Link
            >
        </p>

        <ol
            v-if="acceptances.length"
            class="space-y-4"
            data-test="legal-acceptances"
        >
            <li
                v-for="acceptance in acceptances"
                :key="acceptance.ulid"
                class="rounded-lg border border-border p-4 text-sm"
            >
                <p class="font-medium">
                    {{ acceptance.context_label }} —
                    {{ acceptance.accepted_at }}
                </p>
                <dl
                    class="mt-2 grid gap-x-4 gap-y-1 text-muted-foreground sm:grid-cols-2"
                >
                    <div>
                        <dt class="inline">Termos de Utilização:</dt>
                        <dd class="inline">
                            versão {{ shortDate(acceptance.terms_version) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="inline">Declaração de Responsabilidade:</dt>
                        <dd class="inline">
                            versão
                            {{ shortDate(acceptance.declaration_version) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="inline">Acordo de Tratamento de Dados:</dt>
                        <dd class="inline">
                            versão
                            {{ shortDate(acceptance.processing_version) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="inline">Política de Privacidade:</dt>
                        <dd class="inline">
                            versão {{ shortDate(acceptance.privacy_version) }}
                        </dd>
                    </div>
                    <div v-if="acceptance.organization">
                        <dt class="inline">Contexto:</dt>
                        <dd class="ms-1 inline">
                            {{ acceptance.organization }}
                        </dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="inline">Impressão digital do texto:</dt>
                        <dd class="ms-1 inline font-mono text-xs break-all">
                            {{ acceptance.text_hash }}
                        </dd>
                    </div>
                </dl>
                <ul class="mt-3 flex flex-wrap gap-x-4 gap-y-1">
                    <li
                        v-for="document in acceptance.documents"
                        :key="document.key"
                    >
                        <a
                            :href="document.href"
                            target="_blank"
                            rel="noopener"
                            class="inline-flex min-h-11 items-center font-medium text-primary underline-offset-4 hover:underline sm:min-h-0"
                            >{{ document.label
                            }}<span class="sr-only">
                                (abre num separador novo)</span
                            ></a
                        >
                    </li>
                </ul>
            </li>
        </ol>

        <p
            v-if="registration"
            class="text-sm text-muted-foreground"
            data-test="legal-acceptance-registration"
        >
            Ao criar a conta, aceitou os Termos de Utilização na versão de
            {{ shortDate(registration.terms_version)
            }}<template v-if="registration.accepted_at">
                ({{ registration.accepted_at }})</template
            >.
        </p>

        <p
            v-if="!acceptances.length && !registration"
            class="text-sm text-muted-foreground"
        >
            Ainda não há aceitações registadas nesta conta.
        </p>
    </div>
</template>

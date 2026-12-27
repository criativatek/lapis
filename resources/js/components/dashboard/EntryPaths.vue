<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { CirclePlay, Compass, ListChecks } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import { useDemoEntry } from '@/composables/useDemoEntry';
import type { EntryFirstSteps, EntryReadiness } from '@/lib/demoEntry';
import { DEMO_ENTRY_HREF, demoAvailable, demoEntryKey, isNewAccount, startCta } from '@/lib/demoEntry';

/**
 * «Como quer começar?» — os três percursos de entrada, SÓ para uma conta nova,
 * no topo do Painel. Nunca um modal, nunca um bloqueio: o resto do Painel e o
 * menu continuam lá, e «Explorar livremente» limita-se a tirar o cartão.
 * Uma conta que já trabalha não o vê; tem a ligação discreta (`DemoLink`).
 */
const props = defineProps<{
    readiness: EntryReadiness;
    firstSteps: EntryFirstSteps;
}>();

const page = usePage();
const storageKey = computed(() => demoEntryKey(page.props.auth.user?.id, page.props.auth.organization?.ulid));
const preference = useDemoEntry(storageKey);

const eligible = computed(() => demoAvailable(page.props.demoClassEnabled, page.props.modules, page.props.higherEducation) && isNewAccount(props.readiness));
const visible = computed(() => eligible.value && !preference.explored.value && !preference.hidden.value);
const start = computed(() => startCta(props.readiness, props.firstSteps));

// Depois de «Explorar livremente» o foco não pode cair no vazio (o botão
// desaparece): vai para a frase que confirma a escolha, no mesmo sítio.
const justExplored = ref(false);
const confirmation = ref<HTMLElement | null>(null);

async function explore(): Promise<void> {
    preference.explore();
    justExplored.value = true;
    await nextTick();
    confirmation.value?.focus();
}

const optionClass =
    'group flex h-full min-h-11 w-full items-start gap-3 rounded-lg border border-border bg-card p-4 text-left transition-colors hover:border-primary/60 hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none';
</script>

<template>
    <section v-if="visible" aria-labelledby="entry-paths-title" class="mx-auto w-full max-w-3xl rounded-xl border border-border p-4 sm:p-5" data-testid="entry-paths">
        <h2 id="entry-paths-title" tabindex="-1" class="text-base font-semibold focus-visible:outline-none">Como quer começar?</h2>
        <p class="mt-1 text-sm text-muted-foreground">Pode mudar de percurso quando quiser. Nada disto é obrigatório.</p>

        <ul class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3" aria-label="Percursos de entrada">
            <li>
                <Link :href="DEMO_ENTRY_HREF" :class="optionClass" data-testid="entry-path-try">
                    <CirclePlay class="mt-0.5 size-5 shrink-0 text-primary" aria-hidden="true" />
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold">Experimentar com uma turma de exemplo</span>
                        <span class="mt-1 block text-sm text-muted-foreground">Alunos e dados fictícios, separados das suas turmas. Nada do que experimentar altera o seu trabalho.</span>
                    </span>
                </Link>
            </li>
            <li>
                <Link v-if="start.cta" :href="start.cta.href" :class="optionClass" data-testid="entry-path-start">
                    <ListChecks class="mt-0.5 size-5 shrink-0 text-primary" aria-hidden="true" />
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold">Começar com as minhas turmas</span>
                        <span class="mt-1 block text-sm text-muted-foreground">Passo a passo, do ano letivo à primeira turma. A seguir: {{ start.cta.label.toLowerCase() }}.</span>
                    </span>
                </Link>
                <!-- O passo seguinte é do responsável da organização: sem botão que acabe num 403, só a quem pedir. -->
                <div v-else :class="optionClass" class="hover:border-border hover:bg-card" data-testid="entry-path-start">
                    <ListChecks class="mt-0.5 size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold">Começar com as minhas turmas</span>
                        <span class="mt-1 block text-sm text-muted-foreground">{{ start.waitingFor ?? 'A preparação do ano letivo continua mais abaixo.' }}</span>
                    </span>
                </div>
            </li>
            <li>
                <button type="button" :class="optionClass" data-testid="entry-path-explore" @click="explore">
                    <Compass class="mt-0.5 size-5 shrink-0 text-primary" aria-hidden="true" />
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold">Explorar livremente</span>
                        <span class="mt-1 block text-sm text-muted-foreground">O Painel e o menu ficam à disposição, sem passos obrigatórios.</span>
                    </span>
                </button>
            </li>
        </ul>
    </section>

    <p
        v-else-if="justExplored"
        ref="confirmation"
        tabindex="-1"
        role="status"
        class="mx-auto w-full max-w-3xl rounded-md text-sm text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
        data-testid="entry-paths-explored"
    >
        Pode explorar livremente. A turma de demonstração continua disponível no fim do Painel.
    </p>
</template>

<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ArrowRight, University } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * No topo do Painel da escola, para quem tem o Ensino Superior e ainda não tem turmas da escola:
 * as unidades curriculares não se criam aqui como «disciplinas», ficam no Ensino Superior. Quem
 * também leciona no básico ou secundário dispensa o cartão (até ao fim da sessão) e vê o resto do
 * Painel como sempre. É o servidor que decide se o cartão existe (`higherEducationEntry`).
 */
export type HigherEducationEntry = { href: string; units: number };

const props = defineProps<{ entry: HigherEducationEntry }>();

const description = computed(() => {
    if (props.entry.units === 0) {
        return 'Este Painel é o do ensino básico e secundário. Para o ensino superior não precisa de disciplinas nem de turmas: o ano letivo e as unidades curriculares criam-se lá.';
    }

    return props.entry.units === 1
        ? 'Este Painel é o do ensino básico e secundário. A sua unidade curricular está no Ensino Superior.'
        : `Este Painel é o do ensino básico e secundário. As suas ${props.entry.units} unidades curriculares estão no Ensino Superior.`;
});

const leaving = ref(false);

/** O cartão sai; o foco passa para a saudação do Painel, para não se perder no fim da página. */
function alsoTeachAtSchool(): void {
    router.post(
        '/dashboard/higher-education-entry-dismissal',
        {},
        {
            preserveScroll: true,
            onStart: () => {
                leaving.value = true;
            },
            onFinish: () => {
                leaving.value = false;
            },
            onSuccess: () => {
                void nextTick(() => {
                    const greeting = document.getElementById('dash-greeting');

                    if (greeting) {
                        greeting.setAttribute('tabindex', '-1');
                        greeting.focus();
                    }
                });
            },
        },
    );
}
</script>

<template>
    <section
        aria-labelledby="higher-education-entry-title"
        class="mx-auto flex w-full max-w-3xl flex-col gap-4 rounded-2xl border border-primary/30 bg-primary/5 p-4 sm:flex-row sm:items-start sm:p-5 dark:bg-primary/10"
        data-test="higher-education-entry"
    >
        <span
            class="flex size-11 shrink-0 items-center justify-center rounded-full bg-background text-primary ring-1 ring-primary/20"
            aria-hidden="true"
        >
            <University class="size-5" />
        </span>
        <div class="min-w-0 flex-1">
            <h2
                id="higher-education-entry-title"
                class="text-base font-semibold"
            >
                As suas unidades curriculares ficam no Ensino Superior
            </h2>
            <p
                class="mt-1 text-sm text-muted-foreground"
                data-test="higher-education-entry-description"
            >
                {{ description }}
            </p>
            <div class="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center">
                <Button class="min-h-11" as-child>
                    <Link
                        :href="entry.href"
                        data-test="higher-education-entry-open"
                    >
                        Abrir o Ensino Superior
                        <ArrowRight class="size-4" aria-hidden="true" />
                    </Link>
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    class="min-h-11 text-muted-foreground"
                    :disabled="leaving"
                    aria-describedby="higher-education-entry-session-hint"
                    data-test="higher-education-entry-also-school"
                    @click="alsoTeachAtSchool"
                >
                    Também leciono no básico ou secundário
                </Button>
            </div>
            <p
                id="higher-education-entry-session-hint"
                class="mt-2 text-xs text-muted-foreground"
            >
                Com «Também leciono no básico ou secundário», este cartão fica
                oculto até terminar a sessão.
            </p>
        </div>
    </section>
</template>

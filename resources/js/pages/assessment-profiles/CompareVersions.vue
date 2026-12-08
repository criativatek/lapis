<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

type VersionOption = { ulid: string; number: number; status_label: string };
type Summary = {
    version: number;
    scale: { name: string; kind: string } | null;
};
type Comparison = {
    from: Summary;
    to: Summary;
    scale_changes: boolean;
    domains_same: boolean;
    weights_same: boolean;
    rules_same: boolean;
    domains: {
        name: string;
        from_weight: string | null;
        to_weight: string | null;
        changed: boolean;
    }[];
    rules: {
        field: string;
        label: string;
        from: string | null;
        to: string;
        changed: boolean;
    }[];
};

const props = defineProps<{
    profile: {
        ulid: string;
        name: string;
        subject: string;
        academic_year: string;
        grade_levels_label: string;
    };
    versions: VersionOption[];
    fromUlid: string | null;
    toUlid: string | null;
    comparison: Comparison | null;
}>();

const from = ref(props.fromUlid ?? '');
const to = ref(props.toUlid ?? '');

function go(): void {
    router.get(
        `/assessment-profiles/${props.profile.ulid}/versions/compare`,
        { from: from.value, to: to.value },
        { preserveScroll: true },
    );
}

function weight(value: string | null): string {
    return value === null ? '—' : `${value}%`;
}

function domainMarker(domain: Comparison['domains'][number]): string | null {
    if (!domain.changed) {
        return null;
    }

    if (domain.from_weight === null) {
        return 'novo';
    }

    return domain.to_weight === null ? 'retirado' : 'alterado';
}

function unchanged(comparison: Comparison): boolean {
    return (
        !comparison.scale_changes &&
        comparison.domains_same &&
        comparison.weights_same &&
        comparison.rules_same
    );
}
</script>

<template>
    <Head :title="`Comparar versões de ${profile.name}`" />

    <div
        class="mx-auto w-full max-w-4xl space-y-6 p-4"
        data-test="compare-versions"
    >
        <div>
            <Link
                :href="`/assessment-profiles/${profile.ulid}/versions`"
                class="inline-flex items-center gap-1 text-sm text-primary hover:underline"
            >
                <ArrowLeft class="size-4" /> Voltar às versões
            </Link>
        </div>

        <Heading
            :title="`Comparar versões de ${profile.name}`"
            description="Só leitura: nada é alterado em nenhuma turma."
        />

        <form class="flex flex-wrap items-end gap-3" @submit.prevent="go">
            <div class="grid gap-1">
                <label for="compare-from" class="text-sm font-medium"
                    >Versão</label
                >
                <select
                    id="compare-from"
                    v-model="from"
                    class="h-9 rounded-md border bg-background px-3 text-sm"
                    data-test="compare-from"
                >
                    <option
                        v-for="version in versions"
                        :key="version.ulid"
                        :value="version.ulid"
                    >
                        Versão {{ version.number }} ({{ version.status_label }})
                    </option>
                </select>
            </div>
            <div class="grid gap-1">
                <label for="compare-to" class="text-sm font-medium"
                    >Comparar com</label
                >
                <select
                    id="compare-to"
                    v-model="to"
                    class="h-9 rounded-md border bg-background px-3 text-sm"
                    data-test="compare-to"
                >
                    <option
                        v-for="version in versions"
                        :key="version.ulid"
                        :value="version.ulid"
                    >
                        Versão {{ version.number }} ({{ version.status_label }})
                    </option>
                </select>
            </div>
            <Button
                type="submit"
                size="sm"
                :disabled="!from || !to"
                data-test="compare-submit"
                >Comparar</Button
            >
        </form>

        <p
            v-if="comparison === null"
            class="text-sm text-muted-foreground"
            data-test="compare-empty"
        >
            Escolha duas versões para ver o que mudou entre elas.
        </p>

        <template v-else>
            <p
                v-if="unchanged(comparison)"
                class="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm"
                data-test="compare-identical"
            >
                As duas versões têm a mesma escala, os mesmos domínios, as
                mesmas ponderações e as mesmas regras.
            </p>

            <section class="space-y-2">
                <h3 class="text-base font-semibold">Escala</h3>
                <p class="text-sm" data-test="compare-scale">
                    Versão {{ comparison.from.version }}:
                    {{ comparison.from.scale?.name ?? '—' }} · Versão
                    {{ comparison.to.version }}:
                    {{ comparison.to.scale?.name ?? '—' }}
                    <span
                        :class="
                            comparison.scale_changes
                                ? 'font-semibold text-amber-700 dark:text-amber-400'
                                : 'text-muted-foreground'
                        "
                    >
                        —
                        {{
                            comparison.scale_changes
                                ? 'escala diferente'
                                : 'a mesma escala'
                        }}
                    </span>
                </p>
            </section>

            <section class="space-y-2">
                <h3 class="text-base font-semibold">Domínios e ponderações</h3>
                <ul
                    class="divide-y divide-border rounded-lg border border-border text-sm"
                >
                    <li
                        v-for="domain in comparison.domains"
                        :key="domain.name"
                        class="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2"
                        :class="
                            domain.changed
                                ? 'bg-amber-50 dark:bg-amber-950/20'
                                : ''
                        "
                        data-test="compare-domain"
                    >
                        <span
                            class="min-w-0 flex-1 basis-full font-medium sm:basis-auto"
                            >{{ domain.name }}</span
                        >
                        <span class="tabular-nums">
                            Versão {{ comparison.from.version }}:
                            {{ weight(domain.from_weight) }} · Versão
                            {{ comparison.to.version }}:
                            {{ weight(domain.to_weight) }}
                        </span>
                        <span
                            v-if="domainMarker(domain)"
                            class="rounded bg-amber-200 px-1.5 py-0.5 text-xs font-semibold text-amber-950"
                            data-test="change-marker"
                        >
                            {{ domainMarker(domain) }}
                        </span>
                    </li>
                </ul>
            </section>

            <section class="space-y-2">
                <h3 class="text-base font-semibold">Regras de cálculo</h3>
                <ul
                    class="divide-y divide-border rounded-lg border border-border text-sm"
                >
                    <li
                        v-for="rule in comparison.rules"
                        :key="rule.field"
                        class="space-y-0.5 px-3 py-2"
                        :class="
                            rule.changed
                                ? 'bg-amber-50 dark:bg-amber-950/20'
                                : ''
                        "
                        data-test="compare-rule"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">{{ rule.label }}</span>
                            <span
                                v-if="rule.changed"
                                class="rounded bg-amber-200 px-1.5 py-0.5 text-xs font-semibold text-amber-950"
                                data-test="change-marker"
                            >
                                alterado
                            </span>
                        </div>
                        <p class="break-words">
                            <span class="text-muted-foreground"
                                >Versão {{ comparison.from.version }}:</span
                            >
                            {{ rule.from ?? '—' }}
                        </p>
                        <p class="break-words">
                            <span class="text-muted-foreground"
                                >Versão {{ comparison.to.version }}:</span
                            >
                            {{ rule.to }}
                        </p>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>

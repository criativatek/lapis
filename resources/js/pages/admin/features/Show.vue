<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    CircleCheck,
    CircleDashed,
    CircleHelp,
    CircleMinus,
    Lock,
    TriangleAlert,
} from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { Textarea } from '@/components/ui/textarea';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { formatDate, stateClasses } from './types';
import type { FeatureRow, Options } from './types';

/**
 * A ficha de uma funcionalidade. O que a aplicação verifica sozinha e o que alguém escreveu à mão
 * aparecem separados e assinalados. Não há interruptores: só ligações às páginas que já existem.
 */
type Feature = FeatureRow & {
    purpose: string;
    prs: number[];
    docs: string[];
    published: boolean | null;
    gates: {
        status: 'pass' | 'closed' | 'scheduled' | 'blocked' | 'unknown';
        sentence: string;
    }[];
    plan_names: string[];
    dependencies: {
        id: string;
        name: string;
        state: string;
        state_label: string;
    }[];
    teacher: {
        path: string | null;
        help_article: string | null;
        discovery: string | null;
    };
    manage: { href: string; label: string } | null;
};

const props = defineProps<{
    feature: Feature;
    options: Options;
    history: {
        at: string;
        author: string | null;
        by_command: boolean;
        version: string | null;
        changes: {
            field: string;
            before: string | null;
            after: string | null;
        }[];
    }[];
    version: string;
}>();

const followup = computed(() => props.feature.followup);

const form = useForm({
    decision_state: followup.value?.decision_state ?? 'none',
    reason_category: followup.value?.reason_category ?? '',
    reason: followup.value?.reason ?? '',
    owner_label: followup.value?.owner_label ?? '',
    priority: followup.value?.priority ?? '',
    next_step: followup.value?.next_step ?? '',
    review_on: followup.value?.review_on ?? '',
    notes: followup.value?.notes ?? '',
});

function submit(): void {
    form.put(`/admin/features/${props.feature.id}/followup`, {
        preserveScroll: true,
        // O que ficou gravado passa a ser o ponto de partida: deixa de haver «por guardar».
        onSuccess: () => form.defaults(),
    });
}

useUnsavedForm(form, { label: 'Acompanhamento', submit });

const gateIcons = {
    pass: CircleCheck,
    closed: CircleMinus,
    scheduled: CircleDashed,
    blocked: Lock,
    unknown: CircleHelp,
};
const gateLabels = {
    pass: 'Cumprida',
    closed: 'Por cumprir',
    scheduled: 'Agendada',
    blocked: 'Bloqueada',
    unknown: 'Por confirmar',
};

function when(iso: string): string {
    return new Intl.DateTimeFormat('pt-PT', {
        dateStyle: 'short',
        timeStyle: 'short',
        timeZone: 'Europe/Lisbon',
    }).format(new Date(iso));
}
</script>

<template>
    <Head :title="feature.name" />
    <UnsavedFormsGuard />

    <div class="max-w-5xl space-y-5 p-4 md:p-6">
        <Link
            href="/admin/features"
            class="inline-flex min-h-11 items-center gap-1 text-sm text-muted-foreground hover:text-foreground md:min-h-0"
        >
            <ArrowLeft class="size-4" /> Funcionalidades
        </Link>

        <header class="space-y-2">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ feature.name }}
                </h1>
                <span
                    class="rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="stateClasses(feature.state)"
                    >{{ feature.state_label }}</span
                >
            </div>
            <p class="text-sm [overflow-wrap:anywhere]" data-test="explanation">
                {{ feature.explanation }}
            </p>
            <p class="text-sm text-muted-foreground">
                {{ feature.description }} {{ feature.purpose }}
            </p>
            <p class="text-xs text-muted-foreground">
                {{ feature.area }} · identificador {{ feature.id }}
            </p>
        </header>

        <ul
            v-if="feature.incoherences.length"
            class="space-y-1 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200"
        >
            <li
                v-for="incoherence in feature.incoherences"
                :key="incoherence"
                class="flex items-start gap-2"
            >
                <TriangleAlert class="mt-0.5 size-4 shrink-0" />
                {{ incoherence }}
            </li>
        </ul>

        <div class="grid gap-4 lg:grid-cols-2">
            <section
                class="rounded-xl border border-border p-4"
                aria-labelledby="availability"
            >
                <h2 id="availability" class="font-medium">Disponibilidade</h2>
                <p class="text-xs text-muted-foreground">
                    Verificado agora pela aplicação.
                </p>
                <ul v-if="feature.gates.length" class="mt-3 space-y-2 text-sm">
                    <li
                        v-for="(gate, index) in feature.gates"
                        :key="index"
                        class="flex items-start gap-2"
                    >
                        <component
                            :is="gateIcons[gate.status]"
                            class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <span class="min-w-0 [overflow-wrap:anywhere]"
                            ><span class="sr-only"
                                >{{ gateLabels[gate.status] }}: </span
                            >{{ gate.sentence }}</span
                        >
                    </li>
                </ul>
                <p v-else class="mt-3 text-sm text-muted-foreground">
                    Sem condições próprias a verificar.
                </p>
                <p v-if="feature.plan_names.length" class="mt-3 text-sm">
                    Planos: {{ feature.plan_names.join(', ') }}
                </p>
                <p class="mt-3 text-sm">
                    <Button
                        v-if="feature.manage"
                        as-child
                        variant="outline"
                        size="sm"
                    >
                        <Link :href="feature.manage.href"
                            >Gerir em «{{ feature.manage.label }}»</Link
                        >
                    </Button>
                    <span v-else class="text-muted-foreground"
                        >Não há página de gestão: o que houver a mudar faz-se no
                        servidor ou no código.</span
                    >
                </p>
            </section>

            <section
                class="rounded-xl border border-border p-4"
                aria-labelledby="teacher"
            >
                <h2 id="teacher" class="font-medium">
                    Experiência do professor
                </h2>
                <p class="text-xs text-muted-foreground">
                    Percurso e dificuldade: declarados no catálogo. Artigo:
                    verificado no Centro de Ajuda.
                </p>
                <dl class="mt-3 space-y-2 text-sm">
                    <div>
                        <dt class="text-muted-foreground">Onde se encontra</dt>
                        <dd>
                            {{
                                feature.teacher.path ?? 'Sem percurso indicado'
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Centro de Ajuda</dt>
                        <dd>
                            {{
                                feature.teacher.help_article ??
                                'Sem artigo disponível nesta instalação'
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            Dificuldade de a descobrir
                        </dt>
                        <dd>
                            {{ feature.teacher.discovery ?? 'Por avaliar' }}
                        </dd>
                    </div>
                </dl>
            </section>

            <section
                class="rounded-xl border border-border p-4"
                aria-labelledby="development"
            >
                <h2 id="development" class="font-medium">Desenvolvimento</h2>
                <p class="text-xs text-muted-foreground">
                    {{
                        feature.private
                            ? 'Registado só no acompanhamento; fora do catálogo do repositório.'
                            : 'Declarado no catálogo, salvo indicação.'
                    }}
                </p>
                <dl class="mt-3 space-y-2 text-sm">
                    <div>
                        <dt class="text-muted-foreground">Estado</dt>
                        <dd>{{ feature.development_label }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Versão</dt>
                        <dd>
                            {{ feature.version ?? 'Não indicada' }}
                            <span
                                v-if="feature.published === true"
                                class="text-muted-foreground"
                                >(incluída na versão em execução, {{ version }}:
                                verificado)</span
                            >
                        </dd>
                    </div>
                    <div v-if="feature.prs.length">
                        <dt class="text-muted-foreground">
                            Pedidos de integração
                        </dt>
                        <dd>
                            {{ feature.prs.map((pr) => `#${pr}`).join(', ') }}
                        </dd>
                    </div>
                    <div v-if="feature.docs.length">
                        <dt class="text-muted-foreground">
                            Documentação no repositório
                        </dt>
                        <dd
                            v-for="doc in feature.docs"
                            :key="doc"
                            class="break-all"
                        >
                            {{ doc }}
                        </dd>
                    </div>
                </dl>
            </section>

            <section
                class="rounded-xl border border-border p-4"
                aria-labelledby="dependencies"
            >
                <h2 id="dependencies" class="font-medium">Depende de</h2>
                <ul
                    v-if="feature.dependencies.length"
                    class="mt-3 space-y-2 text-sm"
                >
                    <li
                        v-for="dependency in feature.dependencies"
                        :key="dependency.id"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <Link
                            :href="`/admin/features/${dependency.id}`"
                            class="text-primary underline-offset-4 hover:underline"
                            >{{ dependency.name }}</Link
                        >
                        <span
                            class="rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="stateClasses(dependency.state)"
                            >{{ dependency.state_label }}</span
                        >
                    </li>
                </ul>
                <p v-else class="mt-3 text-sm text-muted-foreground">
                    De nenhuma outra funcionalidade.
                </p>
            </section>
        </div>

        <section
            class="rounded-xl border border-border p-4"
            aria-labelledby="followup"
        >
            <h2 id="followup" class="font-medium">Acompanhamento</h2>
            <p class="text-xs text-muted-foreground">
                Escrito à mão. Não muda o que os professores veem.
                <template v-if="followup?.updated_at"
                    >Última gravação: {{ when(followup.updated_at)
                    }}<template v-if="followup.updated_by">
                        por {{ followup.updated_by }}</template
                    ><template v-else-if="history[0]?.by_command">
                        (carregado por comando, sem autor)</template
                    >.</template
                >
                <template v-else>Ainda sem registo.</template>
            </p>
            <p class="mt-1 text-xs text-muted-foreground">
                Não escreva dados de alunos nem de professores.
            </p>

            <form
                class="mt-3 grid gap-3 sm:grid-cols-2"
                @submit.prevent="submit"
            >
                <label class="text-sm">
                    Situação
                    <NativeSelect
                        v-model="form.decision_state"
                        class="mt-1"
                        data-test="decision-state"
                    >
                        <option
                            v-for="option in options.decisions"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.decision_state" />
                </label>
                <label class="text-sm">
                    Próximo passo
                    <Input
                        v-model="form.next_step"
                        class="mt-1"
                        maxlength="500"
                        data-test="next-step"
                    />
                    <InputError :message="form.errors.next_step" />
                </label>
                <label class="text-sm">
                    Responsável
                    <span class="text-muted-foreground"
                        >(papel ou equipa, nunca o nome de uma pessoa)</span
                    >
                    <Input
                        v-model="form.owner_label"
                        class="mt-1"
                        maxlength="120"
                    />
                    <InputError :message="form.errors.owner_label" />
                </label>
                <label class="text-sm">
                    Reapreciar em
                    <Input v-model="form.review_on" type="date" class="mt-1" />
                    <InputError :message="form.errors.review_on" />
                </label>
                <label class="text-sm">
                    Prioridade
                    <NativeSelect v-model="form.priority" class="mt-1">
                        <option value="">Por definir</option>
                        <option
                            v-for="option in options.priorities"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.priority" />
                </label>
                <label class="text-sm">
                    Tipo de motivo da indisponibilidade
                    <NativeSelect v-model="form.reason_category" class="mt-1">
                        <option value="">Sem motivo registado</option>
                        <option
                            v-for="option in options.reasons.filter(
                                (reason) => reason.value !== 'undocumented',
                            )"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.reason_category" />
                </label>
                <label class="text-sm sm:col-span-2">
                    Justificação
                    <span class="text-muted-foreground"
                        >(obrigatória para suspender ou abandonar)</span
                    >
                    <Textarea
                        v-model="form.reason"
                        class="mt-1"
                        rows="2"
                        maxlength="1000"
                    />
                    <InputError :message="form.errors.reason" />
                </label>
                <label class="text-sm sm:col-span-2">
                    Notas
                    <Textarea
                        v-model="form.notes"
                        class="mt-1"
                        rows="3"
                        maxlength="5000"
                    />
                    <InputError :message="form.errors.notes" />
                </label>
                <div class="sm:col-span-2">
                    <Button
                        type="submit"
                        class="min-h-11 md:min-h-0"
                        :disabled="form.processing"
                        data-test="save-followup"
                        >Guardar acompanhamento</Button
                    >
                </div>
            </form>
        </section>

        <section
            class="rounded-xl border border-border p-4"
            aria-labelledby="history"
        >
            <h2 id="history" class="font-medium">
                Histórico do acompanhamento
            </h2>
            <p
                v-if="history.length === 0"
                class="mt-2 text-sm text-muted-foreground"
            >
                Sem alterações registadas.
            </p>
            <ol v-else class="mt-3 space-y-3 text-sm">
                <li v-for="(entry, index) in history" :key="index">
                    <div class="text-xs text-muted-foreground">
                        {{ when(entry.at) }} ·
                        {{
                            entry.by_command
                                ? 'Carregado por comando, sem autor'
                                : (entry.author ?? 'Autor removido')
                        }}<template v-if="entry.version">
                            · versão {{ entry.version }}</template
                        >
                    </div>
                    <div v-if="entry.changes.length === 0">
                        Acompanhamento confirmado, sem alterações.
                    </div>
                    <div
                        v-for="change in entry.changes"
                        :key="change.field"
                        class="break-words"
                    >
                        <span class="font-medium">{{ change.field }}:</span>
                        <template
                            v-if="
                                change.field === 'Notas' ||
                                change.field === 'Responsável'
                            "
                            >{{
                                change.field === 'Notas'
                                    ? 'alteradas'
                                    : 'alterado'
                            }}</template
                        >
                        <template v-else>
                            {{
                                change.before
                                    ? change.field === 'Reapreciação'
                                        ? formatDate(change.before)
                                        : change.before
                                    : '(vazio)'
                            }}
                            →
                            {{
                                change.after
                                    ? change.field === 'Reapreciação'
                                        ? formatDate(change.after)
                                        : change.after
                                    : '(vazio)'
                            }}
                        </template>
                    </div>
                </li>
            </ol>
        </section>
    </div>
</template>

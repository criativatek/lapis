<script setup lang="ts">
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { normalizedProfileName } from '@/lib/demo';
import type { DemoProfileStarter } from '@/lib/demo';

/**
 * «Usar este perfil como ponto de partida» (D13).
 *
 * Uma ação discreta que abre um diálogo de REVISÃO e de CONFIRMAÇÃO. Mostra a
 * estrutura que vai ser criada (os domínios, as ponderações de exemplo e a
 * escala de sistema), pede o destino real (nome, ano letivo, disciplina e, se
 * quiser, o ano de escolaridade) e só cria com a confirmação explícita.
 *
 * O que o diálogo precisa (`starter`) chega por recarga parcial quando o
 * diálogo abre: a pauta fictícia continua a abrir sem ler dados reais. Se a
 * ação não estiver disponível (plano, permissão, sem ano letivo ou sem
 * disciplina), o diálogo diz porquê e não oferece o botão de criar.
 *
 * Um nome igual ao de um perfil existente nunca o substitui: o diálogo avisa,
 * oferece abrir o existente e deixa escolher outro nome (o servidor recusa o
 * mesmo caso, para o pedido que não passe por aqui).
 */
const props = defineProps<{ starter?: DemoProfileStarter }>();

/**
 * A última oferta recebida. A prop opcional desaparece da página na visita
 * seguinte (por exemplo, quando o servidor devolve um erro de validação e a
 * página volta sem ela); o diálogo continua a mostrar o que já tinha.
 */
const loaded = ref<DemoProfileStarter | undefined>(props.starter);

const open = ref(false);
const loading = ref(false);
const loadFailed = ref(false);

const form = useForm({
    name: '',
    academic_year_id: null as number | null,
    subject_id: null as number | null,
    grade_level: '',
    confirmed: false,
});

const available = computed(() => loaded.value !== undefined && loaded.value.reason === null);

const duplicate = computed(() => {
    if (loaded.value === undefined || form.name.trim() === '') {
        return null;
    }

    const wanted = normalizedProfileName(form.name);

    return loaded.value.existingProfiles.find((profile) => normalizedProfileName(profile.name) === wanted) ?? null;
});

const canSubmit = computed(
    () => available.value && duplicate.value === null && form.name.trim() !== '' && form.academic_year_id !== null && form.subject_id !== null && form.confirmed && !form.processing,
);

/** O erro do pedido como um todo (campos que não são do destino): não é de nenhum campo do formulário. */
/** O nome que o domínio já tem na disciplina escolhida, se existir (o perfil reutiliza-o, com esse nome). */
function existingDomain(index: number): string | null {
    if (loaded.value === undefined || form.subject_id === null) {
        return null;
    }

    return loaded.value.subjectDomains?.[String(form.subject_id)]?.[String(index)] ?? null;
}

function domainOrigin(index: number, exampleName: string): string | null {
    if (form.subject_id === null) {
        return null;
    }

    const existing = existingDomain(index);

    if (existing === null) {
        return 'Novo nesta disciplina.';
    }

    return existing === exampleName ? 'Já existe nesta disciplina.' : `Já existe nesta disciplina com este nome (no exemplo: ${exampleName}).`;
}

const requestError = computed(() => (form.errors as Record<string, string | undefined>).request);

const contextYear = computed(() => (usePage().props.workContext as { academicYear?: string | null } | undefined)?.academicYear ?? null);

/** O destino por defeito: o ano do contexto (ou o único), a disciplina com o nome do exemplo (ou a única). */
function applyDefaults(starter: DemoProfileStarter): void {
    form.name = starter.defaultName ?? '';
    form.grade_level = starter.structure.grade_level;
    form.academic_year_id = (starter.academicYears.find((year) => year.label === contextYear.value) ?? (starter.academicYears.length === 1 ? starter.academicYears[0] : undefined))?.id ?? null;
    form.subject_id =
        (starter.subjects.find((subject) => normalizedProfileName(subject.label) === normalizedProfileName(starter.structure.subject)) ??
            (starter.subjects.length === 1 ? starter.subjects[0] : undefined))?.id ?? null;
    form.confirmed = false;
    form.clearErrors();
}

/**
 * O foco vai para o nome do perfil, o primeiro campo do destino, assim que o
 * formulário existe. O diálogo continua a prender o foco, e o Escape devolve-o
 * ao botão que o abriu (comportamento do Dialog).
 */
function focusName(): void {
    void nextTick(() => document.getElementById('demo-profile-name')?.focus());
}

/** Ao abrir com a oferta já carregada, o foco inicial é o nome e não o primeiro botão. */
function onOpenAutoFocus(event: Event): void {
    const name = document.getElementById('demo-profile-name');

    if (name !== null) {
        event.preventDefault();
        name.focus();
    }
}

watch(
    () => props.starter,
    (starter) => {
        if (starter === undefined) {
            return;
        }

        const firstArrival = loaded.value === undefined || form.name === '';
        loaded.value = starter;

        // Só na primeira chegada: uma recarga posterior (para os duplicados) não apaga o que já se escreveu.
        if (open.value && firstArrival) {
            applyDefaults(starter);

            if (starter.reason === null) {
                focusName();
            }
        }
    },
);

function openDialog(): void {
    open.value = true;
    loadFailed.value = false;

    if (loaded.value !== undefined) {
        applyDefaults(loaded.value);

        if (loaded.value.reason === null) {
            focusName();
        }
    }

    // Sempre de novo: um perfil criado entretanto noutro separador conta para os duplicados.
    loading.value = true;
    router.reload({
        only: ['profileStarter'],
        onError: () => {
            loadFailed.value = true;
        },
        onFinish: () => {
            loading.value = false;
        },
    });
}

function submit(): void {
    if (!canSubmit.value) {
        return;
    }

    form.post('/demonstracao/perfil', { preserveScroll: true });
}

function weightText(weight: string): string {
    const value = Number(weight);

    return `${Number.isFinite(value) ? value.toLocaleString('pt-PT', { maximumFractionDigits: 2 }) : weight} %`;
}

const setupLink = computed((): { href: string; label: string } | null => {
    if (loaded.value?.reason === 'no_year') {
        return { href: '/academic-years', label: 'Ir para os anos letivos' };
    }

    if (loaded.value?.reason === 'no_subject') {
        return { href: '/subjects', label: 'Ir para as disciplinas' };
    }

    return null;
});
</script>

<template>
    <div>
        <Button type="button" variant="outline" class="min-h-11" data-testid="demo-profile-starter-open" @click="openDialog">
            Usar este perfil como ponto de partida
        </Button>

        <Dialog :open="open" @update:open="(value: boolean) => (open = value)">
            <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-xl" data-testid="demo-profile-starter-dialog" @open-auto-focus="onOpenAutoFocus">
                <DialogHeader>
                    <DialogTitle>Usar este perfil como ponto de partida</DialogTitle>
                    <DialogDescription>
                        Esta opção cria um perfil de avaliação real, em rascunho, só com a estrutura deste exemplo. Nada da turma
                        fictícia é copiado: nem alunos, nem elementos, nem classificações, nem comentários, nem decisões.
                    </DialogDescription>
                </DialogHeader>

                <p v-if="loaded === undefined && loading" class="text-sm text-muted-foreground" role="status" data-testid="demo-profile-starter-loading">
                    A preparar o perfil…
                </p>
                <p v-else-if="loaded === undefined && loadFailed" class="text-sm" role="alert" data-testid="demo-profile-starter-load-failed">
                    Não foi possível preparar o perfil. Tente de novo dentro de momentos.
                </p>

                <template v-if="loaded !== undefined">
                    <section aria-labelledby="demo-profile-structure-title" class="space-y-2" data-testid="demo-profile-structure">
                        <h3 id="demo-profile-structure-title" class="text-sm font-semibold">O que o perfil vai ter</h3>
                        <ul class="divide-y divide-border rounded-md border border-border text-sm">
                            <li
                                v-for="(domain, index) in loaded.structure.domains"
                                :key="domain.name"
                                class="flex items-center justify-between gap-3 px-3 py-2"
                                :data-testid="`demo-profile-domain-${index}`"
                            >
                                <span class="min-w-0">
                                    <span class="block" data-testid="demo-profile-domain-name">{{ existingDomain(index) ?? domain.name }}</span>
                                    <span v-if="domainOrigin(index, domain.name)" class="block text-xs text-muted-foreground" data-testid="demo-profile-domain-origin">
                                        {{ domainOrigin(index, domain.name) }}
                                    </span>
                                </span>
                                <span class="tabular-nums text-muted-foreground" data-testid="demo-profile-domain-weight">{{ weightText(domain.weight) }}</span>
                            </li>
                        </ul>
                        <p v-if="available" class="text-sm text-muted-foreground" data-testid="demo-profile-domains-note">
                            Os domínios novos ficam criados na disciplina escolhida, mesmo que o rascunho venha a ser apagado.
                        </p>
                        <p class="text-sm">Escala: {{ loaded.structure.scale }} (escala de sistema).</p>
                        <p class="rounded-md bg-muted/40 p-3 text-sm" data-testid="demo-profile-weights-note">
                            As ponderações são um exemplo, ajuste-as ao seu contexto. São fictícias e não têm caráter normativo.
                        </p>
                    </section>

                    <div v-if="!available" class="space-y-3" data-testid="demo-profile-starter-unavailable">
                        <p class="text-sm" role="status">{{ loaded.message }}</p>
                        <Link
                            v-if="setupLink"
                            :href="setupLink.href"
                            class="inline-flex min-h-11 items-center text-sm font-medium text-primary underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                            data-testid="demo-profile-starter-setup-link"
                        >
                            {{ setupLink.label }}
                        </Link>
                    </div>

                    <form v-else id="demo-profile-starter-form" class="space-y-4" novalidate data-testid="demo-profile-starter-form" @submit.prevent="submit">
                        <h3 class="text-sm font-semibold">Onde fica o perfil</h3>

                        <div class="grid gap-2">
                            <Label for="demo-profile-name">Nome do perfil</Label>
                            <Input id="demo-profile-name" v-model="form.name" maxlength="160" autocomplete="off" :aria-invalid="duplicate !== null || !!form.errors.name" aria-describedby="demo-profile-name-help" />
                            <div
                                v-if="duplicate"
                                id="demo-profile-name-help"
                                class="space-y-1 rounded-md border border-border bg-muted/40 p-3 text-sm"
                                role="status"
                                data-testid="demo-profile-duplicate"
                            >
                                <p>Já existe um perfil com o nome «{{ duplicate.name }}». O perfil existente não é alterado.</p>
                                <p>
                                    <Link
                                        :href="`/assessment-profiles/${duplicate.ulid}/edit`"
                                        class="inline-flex min-h-11 items-center font-medium text-primary underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                                        data-testid="demo-profile-duplicate-open"
                                    >
                                        Abrir o perfil existente
                                    </Link>
                                    <span class="text-muted-foreground"> ou escolha outro nome para criar um novo.</span>
                                </p>
                            </div>
                            <p v-else id="demo-profile-name-help" class="text-xs text-muted-foreground">Pode alterar o nome mais tarde.</p>
                            <InputError v-if="!duplicate" :message="form.errors.name" />
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="grid gap-2">
                                <Label for="demo-profile-year">Ano letivo</Label>
                                <NativeSelect id="demo-profile-year" v-model="form.academic_year_id">
                                    <option :value="null" disabled>Escolher…</option>
                                    <option v-for="year in loaded.academicYears" :key="year.id" :value="year.id">{{ year.label }}</option>
                                </NativeSelect>
                                <InputError :message="form.errors.academic_year_id" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="demo-profile-subject">Disciplina</Label>
                                <NativeSelect id="demo-profile-subject" v-model="form.subject_id">
                                    <option :value="null" disabled>Escolher…</option>
                                    <option v-for="subject in loaded.subjects" :key="subject.id" :value="subject.id">{{ subject.label }}</option>
                                </NativeSelect>
                                <InputError :message="form.errors.subject_id" />
                            </div>
                        </div>

                        <div class="grid gap-2">
                            <Label for="demo-profile-grade-level">Ano de escolaridade (opcional)</Label>
                            <Input id="demo-profile-grade-level" v-model="form.grade_level" maxlength="16" autocomplete="off" class="sm:max-w-40" />
                            <InputError :message="form.errors.grade_level" />
                        </div>

                        <label class="flex min-h-11 cursor-pointer items-start gap-3 text-sm" data-testid="demo-profile-confirm-label">
                            <input
                                v-model="form.confirmed"
                                type="checkbox"
                                class="mt-0.5 size-4 shrink-0 accent-primary"
                                data-testid="demo-profile-confirm"
                            />
                            <span>Confirmo a criação deste perfil em rascunho. Não fica ativo nem associado a nenhuma turma.</span>
                        </label>
                        <InputError :message="form.errors.confirmed" />
                        <InputError :message="requestError" />
                    </form>
                </template>

                <DialogFooter class="gap-2">
                    <Button type="button" variant="secondary" class="min-h-11" data-testid="demo-profile-starter-cancel" @click="open = false">
                        {{ available ? 'Cancelar' : 'Fechar' }}
                    </Button>
                    <Button
                        v-if="available"
                        type="submit"
                        form="demo-profile-starter-form"
                        class="min-h-11"
                        :disabled="!canSubmit"
                        data-testid="demo-profile-starter-submit"
                    >
                        {{ form.processing ? 'A criar…' : 'Criar perfil em rascunho' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

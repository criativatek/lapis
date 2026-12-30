<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { CalendarPlus, Plus, University } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import SyntheticDataNotice from '@/components/teaching-levels/SyntheticDataNotice.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import {
    CONDITIONS_LINK,
    TWO_FACTOR_LINK,
} from '@/composables/useHigherEducationConditionsLink';
import { useSupportSession } from '@/composables/useSupportSession';

export type HigherEducationUnitRow = {
    ulid: string;
    name: string;
    code: string;
    label: string;
    students_count: number;
    has_regime: boolean;
};

export type HigherEducationYearRow = {
    ulid: string;
    label: string;
    starts_on: string;
    ends_on: string;
    institution_name: string | null;
    units: HigherEducationUnitRow[];
};

export type Props = {
    years: HigherEducationYearRow[];
    subjects: { ulid: string; name: string; code: string }[];
    canCreate: boolean;
    /** O painel, ou uma das vistas do menu (`?vista=unidades|anos`). */
    view?: 'painel' | 'unidades' | 'anos';
    /** Os valores com que abre «Novo ano letivo»: só sugestões, que se confirmam ou mudam. */
    yearSuggestion?: {
        label: string;
        starts_on: string;
        ends_on: string;
        institution_name: string | null;
    } | null;
};

const props = withDefaults(defineProps<Props>(), {
    view: 'painel',
    yearSuggestion: null,
});

/*
 * Antes do primeiro ano letivo, o que impede de gravar (a autenticação em dois passos, ou as
 * condições por aceitar) é o PRIMEIRO passo, e não um erro depois de preencher o formulário.
 */
const page = usePage();
const { supportSession, readOnlySentence } = useSupportSession();
type FirstStep = {
    key: string;
    kind: 'link' | 'year' | 'text';
    label: string;
    href?: string;
};

const unlockStep = computed(() => {
    const experiment = page.props?.higherExperiment;

    if (experiment?.twoFactorRequired === true) {
        return TWO_FACTOR_LINK;
    }

    return experiment?.conditionsPending === true
        ? { ...CONDITIONS_LINK, label: 'Ler e aceitar as condições' }
        : null;
});

/* Os passos do estado vazio: o desbloqueio primeiro (sem 2FA, as condições vêm depois), e só então o ano. */
const firstSteps = computed<FirstStep[]>(() => {
    const unlock = unlockStep.value;
    const steps: FirstStep[] = [];

    // Em acesso técnico a Segurança é recusada: em vez da ligação, diz-se que só se consulta.
    if (unlock === TWO_FACTOR_LINK && supportSession.value) {
        steps.push({ key: 'unlock', kind: 'text', label: readOnlySentence });
    } else if (unlock) {
        steps.push({ key: 'unlock', kind: 'link', ...unlock });
    }

    if (unlock === TWO_FACTOR_LINK) {
        steps.push({
            key: 'conditions',
            kind: 'text',
            label: 'Aceitar as condições, se forem pedidas a seguir.',
        });
    }

    steps.push(
        unlock
            ? { key: 'year', kind: 'text', label: 'Criar o ano letivo.' }
            : { key: 'year', kind: 'year', label: 'Criar o ano letivo' },
        {
            key: 'unit',
            kind: 'text',
            label: 'Criar a primeira unidade curricular (logo a seguir).',
        },
    );

    return steps;
});

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

const yearOpen = ref(false);
const unitOpen = ref(false);

const yearForm = useForm({
    label: '',
    starts_on: '',
    ends_on: '',
    institution_name: '',
});
// O limite da designação é o da coluna (StoreYearRequest::LABEL_MAX_LENGTH). Sem `maxlength`: o
// browser cortaria em silêncio um texto colado; aqui conta-se e o servidor recusa com uma mensagem.
const YEAR_LABEL_MAX_LENGTH = 32;
const yearLabelLength = computed(() => [...yearForm.label.trim()].length);
const yearLabelTooLong = computed(
    () => yearLabelLength.value > YEAR_LABEL_MAX_LENGTH,
);
const unitForm = useForm({ academic_year: '', name: '', code: '', label: '' });
/* O ano acabado de criar: o formulário da unidade abre-se logo a seguir, a dizê-lo. */
const unitAfterYear = ref<string | null>(null);
/* O formulário do ano abriu com a sugestão: diz-se que as datas são para confirmar. */
const yearSuggested = ref(false);
/* …e com a instituição do ano anterior, que também se diz. */
const yearInstitutionSuggested = ref(false);
/* Sugestões para a edição, com a terminologia do superior. */
const EDITION_SUGGESTIONS = ['1.º semestre', '2.º semestre', 'Anual'];

const hasYears = computed(() => props.years.length > 0);
const pageTitle = computed(
    () =>
        ({
            painel: 'Ensino Superior',
            unidades: 'Unidades curriculares',
            anos: 'Anos letivos',
        })[props.view],
);
const pageDescription = computed(
    () =>
        ({
            painel: 'Unidades curriculares, regime de avaliação e resultados.',
            unidades: 'A avaliação faz-se dentro de cada unidade curricular.',
            anos: 'Os anos letivos do ensino superior e a instituição de cada um.',
        })[props.view],
);

/* O ano que se está a corrigir; `null` num ano novo. */
const yearEditing = ref<HigherEducationYearRow | null>(null);

function openYear(year: HigherEducationYearRow | null = null): void {
    // Um ano novo abre com a sugestão do servidor (o ano em curso e a instituição do anterior).
    const suggestion = year === null ? props.yearSuggestion : null;

    yearEditing.value = year;
    yearSuggested.value = suggestion !== null;
    yearInstitutionSuggested.value = Boolean(suggestion?.institution_name);
    yearForm.clearErrors();
    yearForm.label = year?.label ?? suggestion?.label ?? '';
    yearForm.starts_on = year?.starts_on ?? suggestion?.starts_on ?? '';
    yearForm.ends_on = year?.ends_on ?? suggestion?.ends_on ?? '';
    yearForm.institution_name =
        year?.institution_name ?? suggestion?.institution_name ?? '';
    yearOpen.value = true;
}

/** @param yearUlid o ano da unidade; por omissão, o mais recente. */
function openUnit(yearUlid: string | null = null): void {
    unitForm.reset();
    unitForm.clearErrors();
    unitForm.academic_year = yearUlid ?? props.years[0]?.ulid ?? '';
    unitOpen.value = true;
}

function submitYear(): void {
    if (yearEditing.value !== null) {
        yearForm.put(`/superior/anos/${yearEditing.value.ulid}`, {
            preserveScroll: true,
            onSuccess: () => {
                yearOpen.value = false;
            },
        });

        return;
    }

    // O PRIMEIRO ano: sem um passo à parte, segue-se logo a primeira unidade curricular.
    const known = new Set(props.years.map((year) => year.ulid));
    const firstYear = known.size === 0;

    yearForm.post('/superior/anos', {
        preserveScroll: true,
        onSuccess: () => {
            yearOpen.value = false;
            const created = props.years.find((year) => !known.has(year.ulid));

            if (firstYear && created && props.canCreate) {
                void nextTick(() => {
                    openUnit(created.ulid);
                    unitAfterYear.value = created.label;
                });
            }
        },
    });
}

/* O limite da edição é o da validação (StoreUnitRequest: `label` até 64 caracteres). */
const EDITION_MAX_LENGTH = 64;

/** As partes da edição escritas pela docente, sem as sugestões. */
function ownEditionParts(label: string): string[] {
    return label
        .split(',')
        .map((part) => part.trim())
        .filter((part) => part !== '' && !EDITION_SUGGESTIONS.includes(part));
}

/** A sugestão que a edição tem neste momento (só uma de cada vez). */
const chosenEdition = computed(
    () =>
        unitForm.label
            .split(',')
            .map((part) => part.trim())
            .find((part) => EDITION_SUGGESTIONS.includes(part)) ?? null,
);

/**
 * Uma sugestão de edição nunca apaga o que se escreveu e nunca se acumula com outra: tira a
 * sugestão anterior e junta a nova ao texto próprio («Turma A, Anual»). Se o resultado passasse o
 * limite, não se muda nada (cortar em silêncio perdia texto).
 */
function chooseEdition(suggestion: string): void {
    const next = [...ownEditionParts(unitForm.label), suggestion].join(', ');

    if ([...next].length <= EDITION_MAX_LENGTH) {
        unitForm.label = next;
    }
}

/** Depois do primeiro ano, o ano já vem escolhido: o cursor vai para o nome da unidade curricular. */
function focusUnitName(event: Event): void {
    if (unitAfterYear.value === null) {
        return;
    }

    event.preventDefault();
    document.getElementById('unit-name')?.focus();
}

function closeUnit(open: boolean): void {
    unitOpen.value = open;

    if (!open) {
        unitAfterYear.value = null;
    }
}

function submitUnit(): void {
    unitForm.post('/superior/unidades', {
        onSuccess: () => {
            closeUnit(false);
        },
    });
}

/** Escolher o nome de uma disciplina que já existe reaproveita-a (e o seu código). */
function onUnitNameInput(): void {
    const match = props.subjects.find(
        (subject) =>
            subject.name.toLowerCase() === unitForm.name.trim().toLowerCase(),
    );

    if (match && unitForm.code === '') {
        unitForm.code = match.code;
    }
}
</script>

<template>
    <Head :title="pageTitle" />

    <div class="mx-auto w-full max-w-4xl space-y-4 p-4">
        <PageHeader :title="pageTitle" :description="pageDescription">
            <!-- Bloqueado e sem anos, o estado vazio já tem a ação certa: o cabeçalho não oferece outra. -->
            <template v-if="canCreate && !(unlockStep && !hasYears)" #actions>
                <Button
                    variant="outline"
                    class="min-h-11"
                    data-test="new-year"
                    @click="openYear()"
                >
                    <CalendarPlus class="size-4" /> Novo ano letivo (superior)
                </Button>
                <Button
                    v-if="hasYears"
                    class="min-h-11"
                    data-test="new-unit"
                    @click="openUnit()"
                >
                    <Plus class="size-4" /> Nova unidade curricular
                </Button>
            </template>
        </PageHeader>

        <SyntheticDataNotice />

        <p class="text-sm text-muted-foreground" data-test="pauta-notice">
            Documento de apoio à avaliação. Não substitui a pauta oficial da
            instituição.
        </p>

        <EmptyState
            v-if="!hasYears"
            title="Ainda não tem nada no ensino superior."
            :description="
                canCreate
                    ? 'Comece pelo ano letivo; a primeira unidade curricular cria-se logo a seguir. Não precisa de disciplinas nem de turmas.'
                    : 'Quando houver um ano letivo com unidades curriculares em que leciona, aparecem aqui.'
            "
            :icon="University"
        >
            <template v-if="canCreate" #action>
                <ol class="space-y-3 text-left text-sm" data-test="first-steps">
                    <li
                        v-for="(step, index) in firstSteps"
                        :key="step.key"
                        class="flex items-center gap-3"
                        :class="
                            step.kind === 'text' ? 'text-muted-foreground' : ''
                        "
                        :data-test="`first-step-${step.key}`"
                    >
                        <span class="font-medium">{{ index + 1 }}.</span>
                        <Button
                            v-if="step.kind === 'link'"
                            class="min-h-11"
                            as-child
                        >
                            <Link :href="step.href" data-test="first-unlock">{{
                                step.label
                            }}</Link>
                        </Button>
                        <Button
                            v-else-if="step.kind === 'year'"
                            class="min-h-11"
                            data-test="first-year"
                            @click="openYear()"
                            >{{ step.label }}</Button
                        >
                        <template v-else>{{ step.label }}</template>
                    </li>
                </ol>
            </template>
        </EmptyState>

        <section
            v-for="year in years"
            :key="year.ulid"
            class="space-y-3"
            :aria-labelledby="`year-${year.ulid}`"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3
                        :id="`year-${year.ulid}`"
                        class="text-base font-semibold"
                    >
                        {{ year.label }}
                    </h3>
                    <p class="text-xs text-muted-foreground">
                        {{ date(year.starts_on) }} a {{ date(year.ends_on)
                        }}<template v-if="year.institution_name">
                            · {{ year.institution_name }}</template
                        >
                    </p>
                </div>
                <Button
                    v-if="canCreate && view === 'anos'"
                    type="button"
                    variant="outline"
                    class="min-h-11"
                    :data-test="`edit-year-${year.ulid}`"
                    :aria-label="`Editar o ano letivo ${year.label}`"
                    @click="openYear(year)"
                    >Editar</Button
                >
            </div>

            <p v-if="view === 'anos'" class="text-sm text-muted-foreground">
                {{ year.units.length }}
                {{
                    year.units.length === 1
                        ? 'unidade curricular'
                        : 'unidades curriculares'
                }}
            </p>

            <div
                v-else-if="year.units.length === 0"
                class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-dashed border-border p-4 text-sm"
                :data-test="`empty-year-${year.ulid}`"
            >
                <p class="text-muted-foreground">
                    Este ano ainda não tem unidades curriculares.
                </p>
                <Button
                    v-if="canCreate"
                    type="button"
                    class="min-h-11"
                    :data-test="`first-unit-${year.ulid}`"
                    @click="openUnit(year.ulid)"
                >
                    <Plus class="size-4" aria-hidden="true" /> Criar a primeira
                    unidade curricular
                </Button>
            </div>

            <ul v-else class="grid gap-3 sm:grid-cols-2">
                <li
                    v-for="unit in year.units"
                    :key="unit.ulid"
                    class="rounded-xl border border-border p-4"
                >
                    <Link
                        :href="`/superior/unidades/${unit.ulid}`"
                        class="inline-flex min-h-11 items-center font-medium underline-offset-4 hover:underline"
                    >
                        {{ unit.name }}
                    </Link>
                    <p class="text-sm text-muted-foreground">
                        {{ unit.code }} · {{ unit.label }}
                    </p>
                    <p class="mt-1 flex flex-wrap items-center gap-2 text-sm">
                        <span
                            >{{ unit.students_count }}
                            {{
                                unit.students_count === 1
                                    ? 'estudante'
                                    : 'estudantes'
                            }}</span
                        >
                        <Badge v-if="!unit.has_regime" variant="outline"
                            >Regime por definir</Badge
                        >
                    </p>
                </li>
            </ul>
        </section>

        <Dialog v-model:open="yearOpen">
            <DialogContent>
                <form @submit.prevent="submitYear">
                    <DialogHeader>
                        <DialogTitle>{{
                            yearEditing
                                ? 'Editar ano letivo'
                                : 'Novo ano letivo (superior)'
                        }}</DialogTitle>
                        <DialogDescription
                            >Fica separado dos anos letivos da
                            escola.</DialogDescription
                        >
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="year-label">Designação</Label>
                            <Input
                                id="year-label"
                                v-model="yearForm.label"
                                placeholder="Ex.: 2026/2027"
                                required
                                aria-describedby="year-label-count"
                            />
                            <p
                                id="year-label-count"
                                class="text-xs"
                                :class="
                                    yearLabelTooLong
                                        ? 'text-destructive'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{ yearLabelLength }}/{{
                                    YEAR_LABEL_MAX_LENGTH
                                }}
                                caracteres<template v-if="yearLabelTooLong">
                                    — encurte a designação; a instituição tem um
                                    campo próprio.</template
                                >
                            </p>
                            <InputError :message="yearForm.errors.label" />
                        </div>
                        <div class="grid gap-2 sm:grid-cols-2 sm:gap-4">
                            <div class="grid gap-2">
                                <Label for="year-start">Início</Label>
                                <Input
                                    id="year-start"
                                    v-model="yearForm.starts_on"
                                    type="date"
                                    required
                                />
                                <InputError
                                    :message="yearForm.errors.starts_on"
                                />
                            </div>
                            <div class="grid gap-2">
                                <Label for="year-end">Fim</Label>
                                <Input
                                    id="year-end"
                                    v-model="yearForm.ends_on"
                                    type="date"
                                    required
                                />
                                <InputError
                                    :message="yearForm.errors.ends_on"
                                />
                            </div>
                            <p
                                v-if="yearSuggested"
                                class="text-xs text-muted-foreground sm:col-span-2"
                                data-test="year-suggestion-hint"
                            >
                                <template v-if="yearInstitutionSuggested"
                                    >Datas sugeridas para o ano letivo em curso;
                                    a instituição é a do ano anterior.</template
                                >
                                <template v-else
                                    >Datas sugeridas para o ano letivo em
                                    curso.</template
                                >
                                Confirme-as com o calendário da instituição.
                            </p>
                        </div>
                        <div class="grid gap-2">
                            <Label for="year-institution"
                                >Instituição (opcional)</Label
                            >
                            <Input
                                id="year-institution"
                                v-model="yearForm.institution_name"
                            />
                            <InputError
                                :message="yearForm.errors.institution_name"
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="submit" :disabled="yearForm.processing">{{
                            yearEditing ? 'Guardar' : 'Criar ano letivo'
                        }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="unitOpen" @update:open="closeUnit">
            <DialogContent @open-auto-focus="focusUnitName">
                <form @submit.prevent="submitUnit">
                    <DialogHeader>
                        <DialogTitle>{{
                            unitAfterYear
                                ? 'Agora, a primeira unidade curricular'
                                : 'Nova unidade curricular'
                        }}</DialogTitle>
                        <DialogDescription data-test="unit-dialog-description"
                            ><template v-if="unitAfterYear"
                                >O ano letivo {{ unitAfterYear }} está criado.
                            </template>
                            Bastam o nome e a edição (o semestre ou a turma). O
                            código é opcional: se o deixar vazio, é
                            gerado.</DialogDescription
                        >
                    </DialogHeader>
                    <div class="grid gap-4 py-4">
                        <div class="grid gap-2">
                            <Label for="unit-year">Ano letivo</Label>
                            <NativeSelect
                                id="unit-year"
                                v-model="unitForm.academic_year"
                                required
                            >
                                <option
                                    v-for="year in years"
                                    :key="year.ulid"
                                    :value="year.ulid"
                                >
                                    {{ year.label }}
                                </option>
                            </NativeSelect>
                            <InputError
                                :message="unitForm.errors.academic_year"
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label for="unit-name"
                                >Nome da unidade curricular</Label
                            >
                            <Input
                                id="unit-name"
                                v-model="unitForm.name"
                                list="unit-subjects"
                                required
                                @input="onUnitNameInput"
                            />
                            <datalist id="unit-subjects">
                                <option
                                    v-for="subject in subjects"
                                    :key="subject.ulid"
                                    :value="subject.name"
                                />
                            </datalist>
                            <InputError :message="unitForm.errors.name" />
                        </div>
                        <div class="grid gap-2 sm:grid-cols-2 sm:gap-4">
                            <div class="grid gap-2">
                                <Label for="unit-code">Código (opcional)</Label>
                                <Input id="unit-code" v-model="unitForm.code" />
                                <InputError :message="unitForm.errors.code" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="unit-label">Edição / turma</Label>
                                <Input
                                    id="unit-label"
                                    v-model="unitForm.label"
                                    placeholder="Ex.: 1.º semestre, turma A"
                                    required
                                    aria-describedby="unit-label-hint"
                                />
                                <InputError :message="unitForm.errors.label" />
                            </div>
                        </div>
                        <div
                            class="-mt-2 grid gap-2"
                            role="group"
                            aria-labelledby="unit-label-hint"
                        >
                            <p
                                id="unit-label-hint"
                                class="text-xs text-muted-foreground"
                            >
                                A edição distingue esta unidade de outras com o
                                mesmo nome. Pode escolher:
                            </p>
                            <div class="flex flex-wrap gap-2">
                                <Button
                                    v-for="suggestion in EDITION_SUGGESTIONS"
                                    :key="suggestion"
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="min-h-11 sm:min-h-9"
                                    :aria-pressed="chosenEdition === suggestion"
                                    :data-test="`edition-${suggestion}`"
                                    @click="chooseEdition(suggestion)"
                                    >{{ suggestion }}</Button
                                >
                            </div>
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="submit" :disabled="unitForm.processing"
                            >Criar unidade curricular</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>

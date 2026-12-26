<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { CalendarPlus, Plus, University } from '@lucide/vue';
import { computed, ref } from 'vue';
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
};

const props = withDefaults(defineProps<Props>(), { view: 'painel' });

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
    yearEditing.value = year;
    yearForm.clearErrors();
    yearForm.label = year?.label ?? '';
    yearForm.starts_on = year?.starts_on ?? '';
    yearForm.ends_on = year?.ends_on ?? '';
    yearForm.institution_name = year?.institution_name ?? '';
    yearOpen.value = true;
}

function openUnit(): void {
    unitForm.reset();
    unitForm.clearErrors();
    unitForm.academic_year = props.years[0]?.ulid ?? '';
    unitOpen.value = true;
}

function submitYear(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            yearOpen.value = false;
        },
    };

    if (yearEditing.value === null) {
        yearForm.post('/superior/anos', options);
    } else {
        yearForm.put(`/superior/anos/${yearEditing.value.ulid}`, options);
    }
}

function submitUnit(): void {
    unitForm.post('/superior/unidades', {
        onSuccess: () => {
            unitOpen.value = false;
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
            <template v-if="canCreate" #actions>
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
                    @click="openUnit"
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
            description="Comece por criar o ano letivo e, depois, a primeira unidade curricular."
            :icon="University"
        >
            <template v-if="canCreate" #action>
                <ol class="space-y-3 text-left text-sm">
                    <li class="flex items-center gap-3">
                        <span class="font-medium">1.</span>
                        <Button
                            class="min-h-11"
                            data-test="first-year"
                            @click="openYear()"
                            >Criar o ano letivo</Button
                        >
                    </li>
                    <li class="flex items-center gap-3 text-muted-foreground">
                        <span class="font-medium">2.</span> Criar a unidade
                        curricular (depois do ano).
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

            <p
                v-else-if="year.units.length === 0"
                class="rounded-xl border border-dashed border-border p-4 text-sm text-muted-foreground"
            >
                Este ano ainda não tem unidades curriculares.
            </p>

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

        <Dialog v-model:open="unitOpen">
            <DialogContent>
                <form @submit.prevent="submitUnit">
                    <DialogHeader>
                        <DialogTitle>Nova unidade curricular</DialogTitle>
                        <DialogDescription
                            >Bastam o nome e a edição. O código é opcional: se o
                            deixar vazio, é gerado.</DialogDescription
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
                                />
                                <InputError :message="unitForm.errors.label" />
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

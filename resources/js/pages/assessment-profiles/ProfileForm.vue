<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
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
import { Textarea } from '@/components/ui/textarea';

type Option = {
    id: number;
    label: string;
    system?: boolean;
    kind: string;
    min_value: number;
    max_value: number;
    ulid?: string;
    organization_default?: boolean;
    levels?: {
        code: string;
        label: string;
        from_percent?: number;
        inovar_code?: string | null;
        is_negative?: boolean;
    }[];
};

type DomainRow = { name: string; weight: number };

type ProfileData = {
    name: string;
    academic_year_id: number | null;
    subject_id: number | null;
    grade_levels: string[];
    description: string | null;
    /** Nota da versão em preparação; só existe ao editar. */
    change_note?: string;
    scale_id: number | null;
    domains: DomainRow[];
};

const props = withDefaults(
    defineProps<{
        academicYears: Option[];
        subjects: Option[];
        scales: Option[];
        initial?: ProfileData;
        submitUrl: string;
        method: 'post' | 'put';
        // True on Create (only the owner ever reaches that route) and passed
        // explicitly on Edit, where a member may still be VIEWING a profile
        // they did not write, to see the domains and weights they grade by.
        canManage?: boolean;
        /** A escala com que um perfil NOVO abre («Escala 1 a 5»); ignorada quando há `initial`. */
        defaultScaleId?: number | null;
        /** O ano letivo e a disciplina com que um perfil NOVO abre (contexto, ou a única opção); ignorados quando há `initial`. */
        defaultAcademicYearId?: number | null;
        defaultSubjectId?: number | null;
        /** De onde veio a disciplina pré-preenchida; some quando o professor a muda. */
        subjectHint?: string | null;
    }>(),
    { canManage: true, defaultScaleId: null, defaultAcademicYearId: null, defaultSubjectId: null, subjectHint: null },
);

const form = useForm<ProfileData>(
    props.initial ?? {
        name: '',
        academic_year_id: props.defaultAcademicYearId,
        subject_id: props.defaultSubjectId,
        grade_levels: [],
        description: null,
        scale_id: props.defaultScaleId ?? null,
        domains: [
            { name: '', weight: 0 },
            { name: '', weight: 0 },
        ],
    },
);

const gradeLevelInput = ref('');

function addGradeLevel(): void {
    const value = gradeLevelInput.value.trim();

    if (value === '' || form.grade_levels.includes(value)) {
        gradeLevelInput.value = '';

        return;
    }

    form.grade_levels.push(value);
    gradeLevelInput.value = '';
}

function removeGradeLevel(index: number): void {
    form.grade_levels.splice(index, 1);
}

const totalWeight = computed(() =>
    form.domains.reduce((sum, domain) => sum + (Number(domain.weight) || 0), 0),
);

const weightsOk = computed(() => Math.abs(totalWeight.value - 100) < 0.0001);
const scaleDialogOpen = ref(false);
const scaleForm = useForm<{
    name: string;
    min_value: number | null;
    max_value: number | null;
}>({
    name: '',
    min_value: null,
    max_value: null,
});

function openScaleDialog(): void {
    scaleForm.reset();
    scaleForm.clearErrors();
    scaleDialogOpen.value = true;
}

function submitScale(): void {
    scaleForm.post('/scales', {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
            const newScale = props.scales.find(
                (scale) => !scale.system && scale.label === scaleForm.name,
            );

            if (newScale) {
                form.scale_id = newScale.id;
            }

            scaleDialogOpen.value = false;
            scaleForm.reset();
        },
    });
}

// ---------------------------------------------------- personalizar escala
//
// A ESCALA DA ESCOLA, POR PERFIL. Por defeito nada muda: quem não carregar
// aqui fica com «Fraco, Insuficiente, Suficiente, Bom, Muito Bom» e os cortes
// 0, 20, 50, 70, 90. O professor pode ter de 2 a 10 níveis, cada um com nome,
// «a partir de X %» (inteiro) e o código que a escola definiu no Inovar, e
// diz a partir de que nível é positiva. Guardar cria uma escala da
// organização derivada da do sistema (ou atualiza-a, enquanto não congelada) e
// o perfil passa a apontar-lhe. O servidor é a autoridade: o que se valida
// aqui serve só para o feedback ser imediato.

type MentionLevel = { label: string; from_percent: number | string; inovar_code: string };

const MIN_LEVELS = 2;
const MAX_LEVELS = 10;
const INOVAR_CODE_MAX_LENGTH = 8;

/** O que o Inovar costuma chamar a cada nível de origem — só sugestões. */
const defaultInovarCodes: Record<string, string> = {
    fraco: 'F',
    insuficiente: 'I',
    suficiente: 'S',
    bom: 'B',
    'muito bom': 'MB',
};

const defaultLevels: MentionLevel[] = [
    { label: 'Fraco', from_percent: 0, inovar_code: 'F' },
    { label: 'Insuficiente', from_percent: 20, inovar_code: 'I' },
    { label: 'Suficiente', from_percent: 50, inovar_code: 'S' },
    { label: 'Bom', from_percent: 70, inovar_code: 'B' },
    { label: 'Muito Bom', from_percent: 90, inovar_code: 'MB' },
];

/** Sem maiúsculas, acentos nem espaços nas pontas — para comparar nomes. */
function normaliseName(value: string): string {
    return value
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .trim()
        .replace(/\s+/g, ' ')
        .toLowerCase();
}

function suggestedInovarCode(label: string): string | null {
    return defaultInovarCodes[normaliseName(label)] ?? null;
}

const selectedScale = computed(() => props.scales.find((scale) => scale.id === form.scale_id) ?? null);

/** Só uma escala de níveis se pode personalizar. */
const canCustomiseMentions = computed(
    () => selectedScale.value !== null && selectedScale.value.kind === 'level' && (selectedScale.value.levels?.length ?? 0) > 0,
);

const mentionsDialogOpen = ref(false);

const mentionsForm = useForm<{
    levels: MentionLevel[];
    first_positive_level: number;
    profile_name: string;
    scale_name: string;
    use_as_organization_default: boolean;
}>({
    levels: [],
    first_positive_level: 1,
    profile_name: '',
    scale_name: '',
    use_as_organization_default: false,
});

// O que o professor já escolheu à mão — as sugestões só valem até lá.
const inovarTouched = ref<boolean[]>([]);
const scaleNameTouched = ref(false);

function cutOf(level: MentionLevel): number | null {
    const cut = typeof level.from_percent === 'number' ? level.from_percent : Number(level.from_percent);

    return level.from_percent !== '' && Number.isInteger(cut) ? cut : null;
}

/**
 * A sugestão de origem: o primeiro nível cujo corte é ≥ 50 %; sem ele, o último.
 * Só vale ao «Repor». Daí em diante a fronteira é de um NÍVEL, não de uma
 * percentagem: mexer nos cortes nunca a muda — uma escola cuja positiva começa
 * nos 45 % não pode ver o seu «Suficiente» passar a negativo em silêncio.
 */
function suggestedFirstPositive(levels: MentionLevel[]): number {
    const index = levels.findIndex((level) => (cutOf(level) ?? 0) >= 50);

    return index === -1 ? levels.length : index + 1;
}

function levelsFromScale(scale: Option): MentionLevel[] {
    return (scale.levels ?? []).map((level, index) => ({
        label: level.label,
        from_percent: index === 0 ? 0 : (level.from_percent ?? 0),
        inovar_code: level.inovar_code ?? '',
    }));
}

function openMentionsDialog(): void {
    const scale = selectedScale.value;

    if (!scale) {
        return;
    }

    mentionsForm.clearErrors();
    mentionsForm.levels = levelsFromScale(scale);
    inovarTouched.value = mentionsForm.levels.map(
        (level) => level.inovar_code !== '' && level.inovar_code !== (suggestedInovarCode(level.label) ?? ''),
    );

    const levels = scale.levels ?? [];
    const firstPositive = levels.findIndex((level) => level.is_negative === false);
    mentionsForm.first_positive_level = firstPositive === -1 ? levels.length : firstPositive + 1;

    mentionsForm.profile_name = form.name;
    mentionsForm.scale_name = scale.system ? `Escala 1 a ${levels.length} · ${form.name}`.trim() : scale.label;
    scaleNameTouched.value = false;
    mentionsForm.use_as_organization_default = scale.organization_default === true;
    mentionsDialogOpen.value = true;
}

/** O nome pré-preenchido acompanha o número de níveis, enquanto o professor não lhe mexer. */
function syncScaleName(): void {
    if (!scaleNameTouched.value) {
        mentionsForm.scale_name = mentionsForm.scale_name.replace(
            /^Escala 1 a \d+ · /,
            `Escala 1 a ${mentionsForm.levels.length} · `,
        );
    }
}

/** Ao escrever um nome que coincide com um dos de origem, o código sugere-se. */
function onLabelInput(index: number, event: Event): void {
    const suggestion = suggestedInovarCode((event.target as HTMLInputElement).value);

    if (suggestion !== null && !inovarTouched.value[index]) {
        mentionsForm.levels[index].inovar_code = suggestion;
    }
}

const canAddLevel = computed(() => {
    const last = mentionsForm.levels[mentionsForm.levels.length - 1];

    return mentionsForm.levels.length < MAX_LEVELS && (last === undefined || (cutOf(last) ?? 0) < 100);
});

function addLevel(): void {
    if (!canAddLevel.value) {
        return;
    }

    const last = cutOf(mentionsForm.levels[mentionsForm.levels.length - 1]) ?? 0;
    const suggested = Math.min(100, Math.max(last + 1, Math.round((last + 100) / 2)));

    mentionsForm.levels.push({ label: '', from_percent: suggested, inovar_code: '' });
    inovarTouched.value.push(false);
    syncScaleName();
}

function removeLevel(index: number): void {
    if (mentionsForm.levels.length <= MIN_LEVELS) {
        return;
    }

    mentionsForm.levels.splice(index, 1);
    inovarTouched.value.splice(index, 1);

    // O novo primeiro nível começa sempre em 0.
    mentionsForm.levels[0].from_percent = 0;

    // A fronteira acompanha o NÍVEL: removido um nível abaixo dela, desce uma
    // posição com ele; removido o próprio, passa para o que lhe sucede.
    const position = index + 1;
    const current = mentionsForm.first_positive_level;
    const shifted = position < current ? current - 1 : current;

    mentionsForm.first_positive_level = Math.min(mentionsForm.levels.length, Math.max(1, shifted));

    syncScaleName();
}

/** «Repor a escala do Lapispro»: os cinco níveis de origem. */
function resetMentions(): void {
    const origin = props.scales.find(
        (scale) => scale.system === true && scale.kind === 'level' && (scale.levels?.length ?? 0) > 0,
    );
    const levels = origin ? levelsFromScale(origin) : defaultLevels.map((level) => ({ ...level }));

    mentionsForm.clearErrors();
    mentionsForm.levels = levels;
    inovarTouched.value = levels.map(() => false);
    mentionsForm.first_positive_level = suggestedFirstPositive(levels);
    syncScaleName();
}

/** «20 – 49 %»: o intervalo que os cortes dão a cada nível. */
function rangeText(index: number): string {
    const from = cutOf(mentionsForm.levels[index]);
    const next = mentionsForm.levels[index + 1];
    const nextCut = next === undefined ? 101 : cutOf(next);

    if (from === null || nextCut === null || nextCut <= from) {
        return '';
    }

    return `${from} – ${nextCut - 1} %`;
}

const serverErrors = computed(() => mentionsForm.errors as Record<string, string>);

/** Dois níveis podem ter a mesma designação (o 1 e o 2, ambos «Insuficiente»). */
function labelError(index: number): string | undefined {
    return serverErrors.value[`levels.${index}.label`];
}

function cutError(index: number): string | undefined {
    if (serverErrors.value[`levels.${index}.from_percent`]) {
        return serverErrors.value[`levels.${index}.from_percent`];
    }

    if (index === 0) {
        return undefined;
    }

    const cut = cutOf(mentionsForm.levels[index]);
    const previous = cutOf(mentionsForm.levels[index - 1]);

    if (cut === null || cut < 0 || cut > 100) {
        return 'Indique um número inteiro entre 0 e 100.';
    }

    return previous !== null && cut <= previous ? 'Tem de começar acima do nível anterior.' : undefined;
}

function codeError(index: number): string | undefined {
    const code = mentionsForm.levels[index].inovar_code;

    if (serverErrors.value[`levels.${index}.inovar_code`]) {
        return serverErrors.value[`levels.${index}.inovar_code`];
    }

    if (code.length > INOVAR_CODE_MAX_LENGTH) {
        return `No máximo ${INOVAR_CODE_MAX_LENGTH} caracteres.`;
    }

    return /\s/.test(code) ? 'Sem espaços.' : undefined;
}

const levelsWithoutCode = computed(() => mentionsForm.levels.some((level) => level.inovar_code.trim() === ''));

const repeatedCodes = computed(() => {
    const codes = mentionsForm.levels.map((level) => level.inovar_code.trim().toLowerCase()).filter((code) => code !== '');

    return new Set(codes).size !== codes.length;
});

function submitMentions(): void {
    const source = selectedScale.value;

    if (!source) {
        return;
    }

    const known = new Set(props.scales.map((scale) => scale.id));
    mentionsForm.profile_name = form.name;

    mentionsForm.post(`/scales/${source.ulid}/mencoes`, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
            // A lista de escalas voltou com a derivada: nova (apareceu uma
            // escala que não existia) ou a mesma de antes, atualizada em cima.
            const appeared = props.scales.find((scale) => !known.has(scale.id));

            form.scale_id = appeared?.id ?? source.id;
            mentionsDialogOpen.value = false;
        },
    });
}

function addDomain(): void {
    form.domains.push({ name: '', weight: 0 });
}

function removeDomain(index: number): void {
    form.domains.splice(index, 1);
}

function domainError(index: number, field: string): string | undefined {
    return (form.errors as Record<string, string>)[`domains.${index}.${field}`];
}

// The server validates the list (`grade_levels`) and each element
// (`grade_levels.0`, …: max 16 characters, no duplicates). Both belong to this
// one field, so the messages are shown together, never silently dropped.
const gradeLevelsError = computed(() => {
    const messages = Object.entries(form.errors as Record<string, string>)
        .filter(([key]) => key === 'grade_levels' || /^grade_levels\.\d+$/.test(key))
        .map(([, message]) => message);

    return messages.length === 0 ? undefined : [...new Set(messages)].join(' ');
});

// PROGRESSIVO (LV-08): a escala já vem preenchida e o ano de escolaridade é opcional,
// por isso recolhem-se e dizem-se no resumo. O «aberto à partida» decide-se ao montar:
// escolher a escala não fecha o grupo a meio. Depois, o estado é do professor (o
// `toggle` do <details> escreve-o de volta), e só um erro num campo recolhido o reabre,
// mesmo que seja o mesmo erro de antes, depois de o grupo ter sido fechado à mão.
// Nunca se fecha sozinho. (O `-mx-1` do <details> com o `px-1` de dentro dá margem ao
// anel de foco, que o `::details-content` pode cortar, sem mudar o alinhamento.)
const moreOpen = ref(form.scale_id === null);
const noteOpen = ref(Boolean(props.initial?.change_note));

function isMoreField(key: string): boolean {
    return key === 'scale_id' || key === 'grade_levels' || /^grade_levels\.\d+$/.test(key);
}

function openGroupsWithErrors(errors: Record<string, string | undefined>): void {
    const keys = Object.keys(errors).filter((key) => Boolean(errors[key]));

    if (keys.some(isMoreField)) {
        moreOpen.value = true;
    }

    if (keys.includes('change_note')) {
        noteOpen.value = true;
    }
}

// Dois caminhos para o mesmo efeito: o `watch` apanha os erros quando mudam; o
// `onError` do envio apanha um erro igual ao anterior, que pode não mudar nada.
watch(
    () => form.errors,
    (errors) => openGroupsWithErrors(errors as Record<string, string | undefined>),
    { deep: true },
);
const moreSummary = computed(() => {
    const scale = selectedScale.value?.label ?? 'por escolher';
    const levels = form.grade_levels.length ? form.grade_levels.join(', ') : 'nenhum indicado';

    return `Escala: ${scale} · Ano(s) de escolaridade: ${levels}`;
});

function submit(): void {
    // What was typed but not yet «Adicionado» is still part of the field: sending
    // the form without it would silently save a profile with no grade level.
    if (gradeLevelInput.value.trim() !== '') {
        addGradeLevel();
    }

    form.submit(props.method, props.submitUrl, {
        preserveScroll: true,
        onError: (errors) => openGroupsWithErrors(errors),
    });
}
</script>

<template>
    <form class="space-y-8" @submit.prevent="submit">
        <section class="grid gap-4 sm:grid-cols-2">
            <div class="grid gap-2 sm:col-span-2">
                <Label for="name">Nome do perfil</Label>
                <Input
                    class="h-11 sm:h-9"
                    id="name"
                    v-model="form.name"
                    placeholder="Ex.: Português – 7.º Ano – Escala 1 a 5"
                    :disabled="!canManage"
                />
                <InputError :message="form.errors.name" />
            </div>
            <div class="grid gap-2">
                <Label for="academic_year_id">Ano letivo</Label>
                <select
                    id="academic_year_id"
                    v-model.number="form.academic_year_id"
                    class="min-h-11 rounded-md border border-input bg-transparent px-3 text-sm sm:min-h-9"
                    :disabled="!canManage"
                >
                    <option :value="null" disabled>Escolher…</option>
                    <option
                        v-for="year in academicYears"
                        :key="year.id"
                        :value="year.id"
                    >
                        {{ year.label }}
                    </option>
                </select>
                <InputError :message="form.errors.academic_year_id" />
            </div>
            <div class="grid gap-2">
                <Label for="subject_id">Disciplina</Label>
                <select
                    id="subject_id"
                    v-model.number="form.subject_id"
                    class="min-h-11 rounded-md border border-input bg-transparent px-3 text-sm sm:min-h-9"
                    :disabled="!canManage"
                >
                    <option :value="null" disabled>Escolher…</option>
                    <option
                        v-for="subject in subjects"
                        :key="subject.id"
                        :value="subject.id"
                    >
                        {{ subject.label }}
                    </option>
                </select>
                <p
                    v-if="subjectHint && form.subject_id === defaultSubjectId"
                    data-test="subject-hint"
                    class="text-sm text-muted-foreground"
                >
                    {{ subjectHint }}
                </p>
                <InputError :message="form.errors.subject_id" />
            </div>
            <details
                class="-mx-1 sm:col-span-2"
                :open="moreOpen"
                data-test="profile-more"
                @toggle="moreOpen = ($event.target as HTMLDetailsElement).open"
            >
                <summary class="cursor-pointer px-1 py-3 text-sm text-muted-foreground sm:py-2">
                    {{ moreSummary }}
                </summary>
                <div class="grid gap-4 px-1 pt-1 pb-1 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="grade_level_input">Ano(s) de escolaridade</Label>
                        <div class="flex gap-2">
                            <Input
                                class="h-11 sm:h-9"
                                id="grade_level_input"
                                v-model="gradeLevelInput"
                                placeholder="Ex.: 7.º"
                                :disabled="!canManage"
                                @keydown.enter.prevent="addGradeLevel"
                            />
                            <Button
                                v-if="canManage"
                                type="button"
                                variant="outline"
                                size="sm"
                                class="min-h-11 sm:min-h-9"
                                @click="addGradeLevel"
                            >
                                <Plus class="size-4" /> Adicionar
                            </Button>
                        </div>
                        <div v-if="form.grade_levels.length" class="flex flex-wrap gap-x-2 gap-y-4 py-1 sm:gap-2 sm:py-0">
                            <!-- O «X» tem 44 px no telemóvel sem alargar o selo: as margens negativas
                                 deixam-no sair do selo, que por isso não pode cortar (overflow-visible).
                                 A partir de `sm` volta ao tamanho de antes. -->
                            <Badge
                                v-for="(gradeLevel, index) in form.grade_levels"
                                :key="gradeLevel"
                                variant="secondary"
                                class="gap-1.5 overflow-visible"
                            >
                                {{ gradeLevel }}
                                <button
                                    v-if="canManage"
                                    type="button"
                                    class="-my-3 -mr-3 -ml-2 inline-flex size-11 shrink-0 items-center justify-center rounded-full hover:text-destructive sm:m-0 sm:size-auto"
                                    :aria-label="`Remover ${gradeLevel}`"
                                    @click="removeGradeLevel(index)"
                                >
                                    <X class="size-3" />
                                </button>
                            </Badge>
                        </div>
                        <InputError :message="gradeLevelsError" />
                    </div>
                    <div class="grid gap-2">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <Label for="scale_id">Escala</Label>
                            <div v-if="canManage" class="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="min-h-11 sm:min-h-9"
                                    :disabled="!canCustomiseMentions"
                                    :title="canCustomiseMentions ? undefined : 'Só uma escala de níveis se pode personalizar'"
                                    @click="openMentionsDialog"
                                >
                                    <Pencil class="size-4" /> Personalizar escala
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="min-h-11 sm:min-h-9"
                                    @click="openScaleDialog"
                                >
                                    <Plus class="size-4" /> Criar escala personalizada
                                </Button>
                            </div>
                        </div>
                        <select
                            id="scale_id"
                            v-model.number="form.scale_id"
                            class="min-h-11 rounded-md border border-input bg-transparent px-3 text-sm sm:min-h-9"
                            :disabled="!canManage"
                        >
                            <option :value="null" disabled>Escolher…</option>
                            <optgroup label="Escalas do sistema">
                                <option
                                    v-for="scale in scales.filter(
                                        (item) => item.system === true,
                                    )"
                                    :key="scale.id"
                                    :value="scale.id"
                                >
                                    {{ scale.label }}
                                </option>
                            </optgroup>
                            <optgroup label="Escalas personalizadas">
                                <option
                                    v-for="scale in scales.filter(
                                        (item) => item.system === false,
                                    )"
                                    :key="scale.id"
                                    :value="scale.id"
                                >
                                    {{ scale.label }}{{ scale.organization_default ? ' (escala da organização)' : '' }}
                                </option>
                            </optgroup>
                        </select>
                        <InputError :message="form.errors.scale_id" />
                    </div>
                </div>
            </details>
        </section>

        <section class="space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-semibold">
                        Domínios e ponderações
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        A soma das ponderações tem de ser 100% para tornar o
                        perfil disponível.
                    </p>
                </div>
                <Button
                    v-if="canManage"
                    type="button"
                    variant="outline"
                    size="sm"
                    class="min-h-11 shrink-0 sm:min-h-9"
                    @click="addDomain"
                >
                    <Plus class="size-4" /> Adicionar domínio
                </Button>
            </div>
            <InputError :message="form.errors.domains" />

            <div class="space-y-2">
                <div
                    v-for="(domain, index) in form.domains"
                    :key="index"
                    class="grid items-end gap-3 rounded-lg border border-border p-3 sm:grid-cols-[1fr_8rem_auto]"
                >
                    <div class="grid gap-1.5">
                        <Label :for="`domain-name-${index}`" class="text-xs"
                            >Domínio</Label
                        >
                        <Input
                            class="h-11 sm:h-9"
                            :id="`domain-name-${index}`"
                            v-model="domain.name"
                            placeholder="Ex.: Leitura"
                            :disabled="!canManage"
                        />
                        <InputError :message="domainError(index, 'name')" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label :for="`domain-weight-${index}`" class="text-xs"
                            >Ponderação (%)</Label
                        >
                        <Input
                            class="h-11 sm:h-9"
                            :id="`domain-weight-${index}`"
                            v-model.number="domain.weight"
                            type="number"
                            min="0"
                            max="100"
                            step="0.5"
                            :disabled="!canManage"
                        />
                        <InputError :message="domainError(index, 'weight')" />
                    </div>
                    <Button
                        v-if="canManage"
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-11 sm:size-9"
                        :disabled="form.domains.length <= 1"
                        aria-label="Remover domínio"
                        @click="removeDomain(index)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>
            </div>

            <div
                class="flex items-center justify-between rounded-lg border px-4 py-2.5 text-sm"
                :class="
                    weightsOk
                        ? 'border-emerald-300 bg-emerald-50 text-emerald-900'
                        : 'border-amber-300 bg-amber-50 text-amber-900'
                "
            >
                <span class="font-medium">Total das ponderações</span>
                <span class="font-semibold tabular-nums"
                    >{{ totalWeight }}%
                    {{ weightsOk ? '✓' : '(tem de ser 100%)' }}</span
                >
            </div>
        </section>

        <details
            v-if="canManage && method === 'put'"
            class="-mx-1"
            :open="noteOpen"
            data-test="change-note-field"
            @toggle="noteOpen = ($event.target as HTMLDetailsElement).open"
        >
            <summary class="cursor-pointer px-1 py-3 text-sm font-medium sm:py-2">Nota de alteração (opcional)</summary>
            <div class="grid gap-2 px-1 pt-1 pb-1">
                <Label for="change_note" class="sr-only">Nota de alteração (opcional)</Label>
                <Textarea
                    id="change_note"
                    v-model="form.change_note"
                    rows="2"
                    maxlength="500"
                    placeholder="Ex.: Passa a dar mais peso à oralidade no 2.º período."
                />
                <p class="text-xs text-muted-foreground">
                    Fica no histórico desta versão, para quem a consultar mais tarde perceber porque mudou.
                </p>
                <InputError :message="form.errors.change_note" />
            </div>
        </details>

        <div v-if="canManage" class="flex items-center gap-3">
            <Button type="submit" class="min-h-11 sm:min-h-9" :disabled="form.processing"
                >Guardar perfil</Button
            >
            <span class="text-sm text-muted-foreground"
                >Guardar mantém o perfil em preparação. Para o usar nas turmas,
                escolha «Tornar disponível» na lista de perfis.</span
            >
        </div>
        <p v-else class="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm text-muted-foreground">
            Este perfil é gerido pelo responsável da organização.
        </p>
    </form>

    <Dialog v-if="canManage" v-model:open="scaleDialogOpen">
        <DialogContent>
            <form @submit.prevent="submitScale">
                <DialogHeader>
                    <DialogTitle>Criar escala personalizada</DialogTitle>
                    <DialogDescription
                        >Defina o nome e a gama numérica da
                        escala.</DialogDescription
                    >
                </DialogHeader>

                <div class="grid gap-4 py-4">
                    <div class="grid gap-2">
                        <Label for="scale-name">Nome</Label>
                        <Input class="h-11 sm:h-9" id="scale-name" v-model="scaleForm.name" />
                        <InputError :message="scaleForm.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="scale-min-value">Valor mínimo</Label>
                        <Input
                            class="h-11 sm:h-9"
                            id="scale-min-value"
                            :model-value="scaleForm.min_value ?? undefined"
                            type="number"
                            step="any"
                            @update:model-value="
                                scaleForm.min_value =
                                    $event === undefined || $event === ''
                                        ? null
                                        : Number($event)
                            "
                        />
                        <InputError :message="scaleForm.errors.min_value" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="scale-max-value">Valor máximo</Label>
                        <Input
                            class="h-11 sm:h-9"
                            id="scale-max-value"
                            :model-value="scaleForm.max_value ?? undefined"
                            type="number"
                            step="any"
                            @update:model-value="
                                scaleForm.max_value =
                                    $event === undefined || $event === ''
                                        ? null
                                        : Number($event)
                            "
                        />
                        <InputError :message="scaleForm.errors.max_value" />
                    </div>
                </div>

                <DialogFooter>
                    <Button type="submit" class="min-h-11 sm:min-h-9" :disabled="scaleForm.processing"
                        >Criar escala</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- A escala da escola: quantos níveis, como se chamam, a partir de que
         percentagem começa cada um e o código que a escola definiu no Inovar. -->
    <Dialog v-if="canManage" v-model:open="mentionsDialogOpen">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
            <form data-test="mentions-form" @submit.prevent="submitMentions">
                <DialogHeader>
                    <DialogTitle>Personalizar escala</DialogTitle>
                    <DialogDescription>
                        Os níveis que a sua escola usa: quantos são, como se chamam e a partir de que percentagem
                        começa cada um.
                    </DialogDescription>
                </DialogHeader>

                <div class="grid gap-4 py-4">
                    <div class="grid gap-1">
                        <Label for="scale-display-name">Nome da escala</Label>
                        <Input
                            class="h-11 sm:h-9"
                            id="scale-display-name"
                            v-model="mentionsForm.scale_name"
                            maxlength="120"
                            @input="scaleNameTouched = true"
                        />
                        <InputError :message="serverErrors.scale_name" />
                    </div>

                    <label class="flex items-start gap-2 text-sm">
                        <input
                            v-model="mentionsForm.use_as_organization_default"
                            type="checkbox"
                            class="mt-0.5 size-4"
                            data-test="organization-default"
                        />
                        <span>Usar como escala da organização — os perfis novos abrem com ela</span>
                    </label>

                    <div class="grid gap-3">
                        <div
                            class="hidden grid-cols-[1.5rem_1fr_6rem_6rem_2rem] items-end gap-2 text-xs text-muted-foreground sm:grid"
                        >
                            <span>N.º</span>
                            <span>Designação</span>
                            <span>A partir de (%)</span>
                            <span>Inovar</span>
                            <span />
                        </div>

                        <div
                            v-for="(level, index) in mentionsForm.levels"
                            :key="index"
                            class="grid grid-cols-[1.5rem_1fr_1fr_2.75rem] items-start gap-2 sm:grid-cols-[1.5rem_1fr_6rem_6rem_2rem]"
                            data-test="level-row"
                        >
                            <!-- No telemóvel a designação ocupa a linha toda; o
                                 corte, o código e o remover ficam por baixo. -->
                            <span class="pt-2 text-center font-semibold tabular-nums">{{ index + 1 }}</span>
                            <div class="col-span-3 grid gap-1 sm:col-span-1">
                                <Input
                                    class="h-11 sm:h-9"
                                    :id="`level-label-${index}`"
                                    v-model="level.label"
                                    maxlength="64"
                                    :aria-label="`Designação do nível ${index + 1}`"
                                    @input="onLabelInput(index, $event)"
                                />
                                <p v-if="rangeText(index)" class="text-xs text-muted-foreground" data-test="level-range">
                                    {{ rangeText(index) }}
                                </p>
                                <InputError :message="labelError(index)" />
                            </div>
                            <div class="col-start-2 grid gap-1 sm:col-start-auto">
                                <span class="text-xs text-muted-foreground sm:hidden" aria-hidden="true">A partir de (%)</span>
                                <Input
                                    class="h-11 sm:h-9"
                                    :id="`level-cut-${index}`"
                                    v-model.number="level.from_percent"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="1"
                                    :disabled="index === 0"
                                    :aria-label="`Percentagem a partir da qual começa o nível ${index + 1}`"
                                />
                                <InputError :message="cutError(index)" />
                            </div>
                            <div class="grid gap-1">
                                <span class="text-xs text-muted-foreground sm:hidden" aria-hidden="true">Inovar</span>
                                <Input
                                    class="h-11 sm:h-9"
                                    :id="`level-inovar-${index}`"
                                    v-model="level.inovar_code"
                                    :maxlength="INOVAR_CODE_MAX_LENGTH"
                                    :aria-label="`Código no Inovar do nível ${index + 1}`"
                                    @input="inovarTouched[index] = true"
                                />
                                <InputError :message="codeError(index)" />
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :disabled="mentionsForm.levels.length <= MIN_LEVELS"
                                :aria-label="`Remover o nível ${index + 1}`"
                                class="size-11 self-end sm:size-9 sm:self-start"
                                data-test="remove-level"
                                @click="removeLevel(index)"
                            >
                                <Trash2 class="size-4" />
                            </Button>
                        </div>

                        <p class="text-xs text-muted-foreground">
                            Código no Inovar — o que a sua escola definiu no Inovar para este nível.
                        </p>
                        <p v-if="levelsWithoutCode" class="text-xs text-amber-700 dark:text-amber-400" data-test="warning-no-code">
                            Sem código em todos os níveis, esta escala não exporta para o Inovar.
                        </p>
                        <p v-if="repeatedCodes" class="text-xs text-amber-700 dark:text-amber-400" data-test="warning-repeated-code">
                            Dois níveis têm o mesmo código: no Inovar ficam indistinguíveis.
                        </p>
                        <InputError :message="serverErrors.levels" />

                        <div class="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                class="min-h-11 sm:min-h-8"
                                :disabled="!canAddLevel"
                                data-test="add-level"
                                @click="addLevel"
                            >
                                <Plus class="size-4" /> Adicionar nível
                            </Button>
                            <Button type="button" variant="ghost" size="sm" class="min-h-11 sm:min-h-8" data-test="reset-levels" @click="resetMentions">
                                Repor a escala do Lapispro
                            </Button>
                        </div>
                    </div>

                    <div class="grid gap-1">
                        <Label for="first-positive-level">A partir de que nível é positiva</Label>
                        <select
                            id="first-positive-level"
                            v-model.number="mentionsForm.first_positive_level"
                            class="min-h-11 rounded-md border border-input bg-transparent px-3 text-sm sm:min-h-9"
                        >
                            <option v-for="(level, index) in mentionsForm.levels" :key="index" :value="index + 1">
                                {{ index + 1 }} · {{ level.label || 'Sem nome' }}
                            </option>
                        </select>
                        <InputError :message="serverErrors.first_positive_level" />
                    </div>
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" class="min-h-11 sm:min-h-9" @click="mentionsDialogOpen = false">Cancelar</Button>
                    <Button type="submit" class="min-h-11 sm:min-h-9" :disabled="mentionsForm.processing">Guardar</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

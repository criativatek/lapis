<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ChevronRight, Plus, Trash2 } from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ProfileRequirementResolver from '@/components/assessment/ProfileRequirementResolver.vue';
import InputError from '@/components/InputError.vue';
import StructureImpactDialog from '@/components/instruments/StructureImpactDialog.vue';
import type { StructureImpact } from '@/components/instruments/StructureImpactDialog.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import {
    currentPath,
    forgetInstrumentDraft,
    forgetPendingTask,
    isReloadOfCurrentPage,
    pendingTask,
    samePath,
    saveInstrumentDraft,
    storageOwner,
    storedInstrumentDraft,
} from '@/lib/profileRequirement';
import type { ProfileRequirement } from '@/lib/profileRequirement';
import { useUnsavedCheck } from '@/lib/unsavedWork';
import { sharedNotes, sourceNotes } from '@/routes/instruments/create';
import InstrumentDomainAllocations from './InstrumentDomainAllocations.vue';
import InstrumentImportBox from './InstrumentImportBox.vue';

// `removed`: domínio que saiu do perfil mas que este elemento ainda usa —
// mantém-se onde já está e não se oferece a questões novas.
type Option = { id: number; label: string; default_purpose?: string; name?: string; removed?: boolean };
type PeriodOption = Option & { starts_on?: string; ends_on?: string };

// A sentinel, never a real id (those start at 1) — selecting it reveals the
// custom-name input below, and the server resolves/creates the teacher's own
// InstrumentType from that name instead of an existing one.
const OTHER_TYPE_ID = 0;

// The one granularity every points input in this form (quick and detailed
// alike) already declares via step="0.25" — a quarter point, exactly
// representable in binary floating point, so working in whole multiples of
// it never drifts. Anything that generates points automatically has to
// round to a multiple of this, not to an arbitrary decimal precision, or the
// value it produces is one the input's own step immediately rejects.
const COTATION_STEP = 0.25;

// The shape the server sends/expects: domain shares as percentages of the
// item's own points_possible.
type WireAllocation = { domain_id: number; allocation_percent: number };
type WireItemRow = {
    ulid?: string;
    group_index?: number;
    code: string;
    label: string;
    // The teacher's private note on the question. Both the edit payload and an
    // importable instrument carry it, so the form field always shows what is stored.
    criterion_note?: string | null;
    points_possible: number | null;
    is_bonus: boolean;
    has_scores?: boolean;
    domains: WireAllocation[];
};

// A section of the instrument — "Grupo I", "Oralidade". A null label is the
// implicit group every instrument has: the teacher never sees it, and the form
// stays exactly as simple as it was before groups existed.
type WireGroupRow = { ulid?: string; label: string | null };
// In the form the label is always a string — empty means "still the implicit
// group", and submit() turns it back into null.
type GroupRow = { ulid?: string; label: string };

// The shape this form edits: the teacher types points per domain directly,
// never a percentage — allocation_percent is derived only at submit time, so
// the calculation engine and schema never need to know points were the input.
type Allocation = { domain_id: number; points: number };
type ItemRow = {
    ulid?: string;
    // Which group this question sits in, by position in form.groups.
    group_index: number;
    code: string;
    label: string;
    criterion_note?: string;
    points_possible: number | null;
    is_bonus: boolean;
    has_scores?: boolean;
    domains: Allocation[];
};

type WireInstrumentData = {
    groups?: WireGroupRow[];
    title: string;
    academic_period_id: number | null;
    instrument_type_id: number | null;
    custom_instrument_type_name: string;
    applied_on: string;
    purpose: string;
    counts_toward_classification: boolean;
    total_points: number | string | null;
    submission_intent: 'save' | 'prepare';
    allow_bonus: boolean;
    items: WireItemRow[];
};

type InstrumentData = Omit<WireInstrumentData, 'items' | 'groups'> & {
    items: ItemRow[];
    // Always present in the form, even for a simple instrument — it holds the
    // implicit group, which is what keeps every question attached to something.
    groups: GroupRow[];
};

// A question of an importable instrument. Its note is not in the page (it can be 10 000 characters,
// times every question of every source): only whether it has one. The text is read on import, and
// tied back to the question by its ulid — never by position.
type ImportableItemRow = Omit<WireItemRow, 'ulid' | 'criterion_note'> & {
    ulid: string;
    has_criterion_note: boolean;
};

type ImportableInstrument = {
    ulid: string;
    title: string;
    class_label: string;
    applied_on: string;
    total_points: number | null;
    allow_bonus: boolean;
    // The source's groups (name and order), with each question's `group_index` pointing into this
    // list. Only for a source of the same subject; absent, every question lands in one unnamed group.
    groups?: Array<{ label: string | null }>;
    items: ImportableItemRow[];
};

// «Partilhados comigo»: a mesma estrutura, de um elemento que um colega da escola partilhou — sem a
// turma dele; as notas lêem-se pela partilha (sharedNotes), e a cópia regista de onde veio.
type SharedInstrument = Omit<ImportableInstrument, 'class_label'> & {
    share_ulid: string;
    shared_by_name: string;
    subject_label: string | null;
    // De outro utilizador do Lapispro: a fotografia do envio; as notas lêem-se dela, e os domínios
    // que não existem nesta turma vêm listados (ficam sem domínio, sem correspondências inventadas).
    share_kind?: 'account';
    unmatched_domains?: string[];
    // O código coincide, o nome é outro: «X passou a Y».
    renamed_domains?: string[];
};

// O valor de uma opção partilhada no seletor da importação (InstrumentImportBox).
const SHARED_IMPORT_PREFIX = 'partilha:';

const props = defineProps<{
    schoolClass: { ulid: string; label: string };
    periods: PeriodOption[];
    // Hoje, no fuso da aplicação: só ao criar, enquanto não há data no elemento.
    today?: string;
    types: Option[];
    domains: Option[];
    initial?: WireInstrumentData;
    submitUrl: string;
    method: 'post' | 'put';
    importableInstruments?: ImportableInstrument[];
    sharedInstruments?: SharedInstrument[];
    // A partilha já escolhida na caixa de importação («Copiar para uma turma»).
    preselectedShare?: string | null;
    // Only consulted when creating (no `initial`) — a known-valid period id a
    // caller can pass so the teacher does not have to re-pick it. Ignored
    // once editing an existing instrument, whose own period always wins.
    defaultAcademicPeriodId?: number | null;
    defaultCreationMode?: 'quick' | 'detailed';
    // The element already left draft (prepared, in correction, concluded…). The
    // server then applies the full structure rules to «Guardar alterações» too
    // (InstrumentBuilder::guard() only relaxes them for a draft), so what stops
    // preparing a draft stops SAVING here.
    alreadyPrepared?: boolean;
    // Só ao criar, numa turma sem perfil: o que falta e como se resolve aqui (F1).
    profileRequirement?: ProfileRequirement | null;
    // P8.1 (D1): conteúdos/aprendizagens já usados nesta turma e nas da mesma disciplina onde o
    // professor leciona — só texto pedagógico, sem dados de alunos. Sugestões, nunca obrigatórias.
    contentSuggestions?: string[];
}>();

// A turma não tem perfil, e por isso não há domínios (F1).
const missingProfile = computed(() => props.profileRequirement != null && !props.profileRequirement.has_profile);

// P8.1: uma só lista de sugestões para todas as questões (o browser filtra-a ao escrever).
const contentSuggestionListId = computed(() => ((props.contentSuggestions ?? []).length > 0 ? 'instrument-content-suggestions' : undefined));

function pointsFromPercent(pointsPossible: number | null, allocationPercent: number): number {
    return Math.round(((Number(pointsPossible) || 0) * (Number(allocationPercent) || 0)) / 100 * 100) / 100;
}

function wireToUiItem(item: WireItemRow): ItemRow {
    return {
        ulid: item.ulid,
        group_index: item.group_index ?? 0,
        code: item.code,
        label: item.label ?? '',
        criterion_note: item.criterion_note ?? '',
        points_possible: item.points_possible,
        is_bonus: item.is_bonus,
        has_scores: item.has_scores,
        domains: item.domains.map((allocation) => ({
            domain_id: allocation.domain_id,
            points: pointsFromPercent(item.points_possible, allocation.allocation_percent),
        })),
    };
}

// Turns what the server sent (`initial`) into the shape this form edits. Used
// for the first render and again to re-align the form after a save was accepted.
function uiFromInitial(initial: WireInstrumentData): InstrumentData {
    return {
        ...initial,
        // A backfilled instrument arrives with its single unnamed group.
        // Defaulting to one keeps a brand-new form on the same footing.
        groups: initial.groups?.length
            ? initial.groups.map((group) => ({
                  ulid: group.ulid,
                  label: group.label ?? '',
              }))
            : [{ label: '' }],
        items: initial.items.map(wireToUiItem),
        submission_intent: 'prepare',
    };
}

// bc-10: o período deduzido da data, só quando é inequívoco. Os dois limites contam
// (datas ISO, comparáveis como texto). Não escolhe nada quando nenhum ou mais do que
// um período contém a data.
function periodsContaining(date: string): PeriodOption[] {
    return date === ''
        ? []
        : props.periods.filter((period) => !!period.starts_on && !!period.ends_on && period.starts_on <= date && date <= period.ends_on);
}

function solePeriodId(date: string): number | null {
    const matches = periodsContaining(date);

    return matches.length === 1 ? matches[0].id : null;
}

const form = useForm<InstrumentData>(
    props.initial
        ? uiFromInitial(props.initial)
        : {
              groups: [{ label: '' }],
              title: '',
              // No próprio estado inicial, para um formulário intocado não contar como alterado.
              academic_period_id: props.defaultAcademicPeriodId ?? solePeriodId(props.today ?? ''),
              instrument_type_id: null,
              custom_instrument_type_name: '',
              applied_on: '',
              purpose: 'summative',
              counts_toward_classification: true,
              total_points: 100,
              allow_bonus: false,
              submission_intent: 'prepare',
              items: [
                  {
                      group_index: 0,
                      code: 'Q1',
                      label: '',
                      points_possible: 100,
                      is_bonus: false,
                      domains: [],
                  },
              ],
          },
);

// Um período escolhido pelo professor (no campo, ou já vindo do filtro da lista) nunca é
// substituído pela data. Um elemento já gravado também não.
const periodChosen = ref(props.defaultAcademicPeriodId != null);

watch(
    () => form.applied_on,
    (date) => {
        if (props.initial || periodChosen.value || !props.periods.some((period) => period.starts_on)) {
            return;
        }

        form.academic_period_id = solePeriodId(date || (props.today ?? ''));
    },
);

const periodHint = computed((): { text: string; warning: boolean } | null => {
    if (!form.applied_on || !props.periods.some((period) => period.starts_on)) {
        return null;
    }

    const matches = periodsContaining(form.applied_on);

    if (matches.length === 0) {
        return { text: 'A data está fora de todos os períodos letivos. Confirme o período.', warning: true };
    }

    if (matches.length > 1) {
        const labels = matches.map((period) => `«${period.label}»`).join(' e ');

        return { text: `A data está dentro de mais do que um período (${labels}). Confirme o período.`, warning: true };
    }

    if (form.academic_period_id !== matches[0].id) {
        return { text: `A data pertence a «${matches[0].label}».`, warning: false };
    }

    return props.initial || periodChosen.value ? null : { text: 'Período determinado pela data. Pode alterá-lo.', warning: false };
});

type CreationMode = 'quick' | 'detailed';
const creationMode = ref<CreationMode>(
    props.initial ? 'detailed' : (props.defaultCreationMode ?? 'quick'),
);

// A diagnostic instrument never counts toward the classification, on
// CREATE and on EDIT alike — the checkbox is not even shown for it (see the
// template below). Whenever purpose becomes "diagnostic" the flag is forced
// to false; leaving "diagnostic" for another purpose never restores it to
// true — the teacher has to tick it again, deliberately.
watch(
    () => form.purpose,
    (purpose) => {
        if (purpose === 'diagnostic') {
            form.counts_toward_classification = false;
        }
    },
);

function onQuickTypeChange(): void {
    const selectedType = props.types.find((type) => type.id === form.instrument_type_id);

    if (!selectedType?.default_purpose) {
        return;
    }

    const wasDiagnostic = form.purpose === 'diagnostic';
    form.purpose = selectedType.default_purpose;

    // A new purpose of diagnostic, or leaving a diagnostic purpose, never
    // sets the flag to true on its own — only the teacher ticking it does.
    form.counts_toward_classification = selectedType.default_purpose !== 'diagnostic' && !wasDiagnostic;
}

/**
 * The next automatic question code, scoped to its group.
 *
 * A code identifies a question WITHIN ITS GROUP, so Oralidade and Gramática can
 * each have their own Q1 — and numbering therefore restarts in each group.
 *
 * Highest + 1, not first-gap: a code freed by deleting a question is not handed
 * to a different one later, which keeps identities stable during an edit. Codes
 * that are not strictly Q-followed-by-digits (a hand-typed "Oral-A") are ignored
 * when looking for the highest, and never block the sequence.
 */
function nextItemCode(groupIndex: number): string {
    let highest = 0;

    for (const item of form.items) {
        if (item.group_index !== groupIndex) {
            continue;
        }

        // Case-insensitive on purpose: the column's collation treats "q2" and
        // "Q2" as the same code, so a hand-typed "q2" must still count.
        const match = /^q(\d+)$/i.exec(String(item.code ?? '').trim());

        if (match) {
            highest = Math.max(highest, Number(match[1]));
        }
    }

    return `Q${highest + 1}`;
}

function addItem(groupIndex = 0): void {
    form.items.push({
        group_index: groupIndex,
        code: nextItemCode(groupIndex),
        label: '',
        points_possible: 0,
        is_bonus: false,
        domains: [],
    });
}

function removeItem(index: number): void {
    form.items.splice(index, 1);
}

// ---------------------------------------------------------------- groups

// The teacher is in "groups mode" once any group carries a name. An instrument
// whose only group is unnamed is the ordinary, simple case and shows no
// structure at all — the implicit group exists in the database and nowhere else.
const hasExplicitGroups = computed(() =>
    form.groups.some((group) => group.label.trim() !== ''),
);

const itemsByGroup = computed(() => {
    const indexed = form.items.map((item, index) => ({ item, index }));
    const map = new Map<number, { item: ItemRow; index: number }[]>();

    form.groups.forEach((_group, groupIndex) => {
        map.set(
            groupIndex,
            indexed.filter(({ item }) => item.group_index === groupIndex),
        );
    });

    return map;
});

// Shown discreetly in each group's header. Purely informational — the
// instrument's own total keeps obeying the existing rules.
const groupTotals = computed(() => {
    const totals = new Map<number, number>();

    form.groups.forEach((_group, groupIndex) => {
        const items = itemsByGroup.value.get(groupIndex) ?? [];

        totals.set(
            groupIndex,
            items.reduce(
                (sum, { item }) =>
                    item.is_bonus ? sum : sum + (Number(item.points_possible) || 0),
                0,
            ),
        );
    });

    return totals;
});

/**
 * Turning a simple instrument into a structured one does NOT create a second
 * group and leave the first as "no group": the group that already exists is the
 * one that gets a name. No item is recreated, no ULID changes — the implicit
 * group is simply promoted by being given a label.
 */
function enableGroups(): void {
    if (form.groups.length === 0) {
        form.groups.push({ label: '' });

        return;
    }

    if (form.groups[0].label === '') {
        form.groups[0].label = '';
    }

    // Mark it as explicit so the section becomes visible and focusable even
    // before the teacher types anything.
    groupsRevealed.value = true;
}

// Explicit either because a group is named, or because the teacher just asked
// to organise and has not typed the first name yet.
const groupsRevealed = ref(false);
const groupsVisible = computed(
    () => hasExplicitGroups.value || groupsRevealed.value,
);

function addGroup(): void {
    groupsRevealed.value = true;
    form.groups.push({ label: '' });
}

function canRemoveGroup(groupIndex: number): boolean {
    return (itemsByGroup.value.get(groupIndex) ?? []).length === 0;
}

function removeGroup(groupIndex: number): void {
    if (!canRemoveGroup(groupIndex)) {
        return;
    }

    form.groups.splice(groupIndex, 1);

    // Items below the removed group shift up with it.
    for (const item of form.items) {
        if (item.group_index > groupIndex) {
            item.group_index--;
        }
    }

    if (form.groups.length === 0) {
        form.groups.push({ label: '' });
        groupsRevealed.value = false;
    }
}

function moveGroup(groupIndex: number, direction: -1 | 1): void {
    const target = groupIndex + direction;

    if (target < 0 || target >= form.groups.length) {
        return;
    }

    const [moved] = form.groups.splice(groupIndex, 1);
    form.groups.splice(target, 0, moved);

    // Items follow their group rather than staying at a numeric position.
    for (const item of form.items) {
        if (item.group_index === groupIndex) {
            item.group_index = target;
        } else if (item.group_index === target) {
            item.group_index = groupIndex;
        }
    }
}

/**
 * Moving a question to a group that already holds its code is refused rather
 * than silently renumbered — the teacher decides whether to change the code or
 * leave the question where it is.
 */
const moveError = ref<{ index: number; message: string } | null>(null);

function moveItemToGroup(itemIndex: number, groupIndex: number): void {
    const item = form.items[itemIndex];
    const code = String(item.code ?? '').trim().toLowerCase();

    const clash = form.items.some(
        (other, index) =>
            index !== itemIndex &&
            other.group_index === groupIndex &&
            String(other.code ?? '').trim().toLowerCase() === code,
    );

    if (clash) {
        moveError.value = {
            index: itemIndex,
            message: `Já existe uma questão ${item.code} no grupo ${groupLabelFor(groupIndex)}.`,
        };

        return;
    }

    moveError.value = null;
    item.group_index = groupIndex;
}

function groupLabelFor(groupIndex: number): string {
    const label = (form.groups[groupIndex]?.label ?? '').trim();

    return label === '' ? `Grupo ${groupIndex + 1}` : label;
}

// A code must be unique inside its group — Oralidade/Q1 and Gramática/Q1 are
// two different questions, so only a repeat within one group is a conflict.
const duplicateCodeIndexes = computed(() => {
    const seen = new Map<string, number>();
    const duplicates = new Set<number>();

    form.items.forEach((item, index) => {
        const code = String(item.code ?? '')
            .trim()
            .toLowerCase();

        if (code === '') {
            return;
        }

        const key = `${item.group_index}:${code}`;

        if (seen.has(key)) {
            duplicates.add(seen.get(key)!);
            duplicates.add(index);
        } else {
            seen.set(key, index);
        }
    });

    return duplicates;
});

// A visible group must be named before saving — the form never shows a list of
// "Grupo sem nome". The implicit group is exempt because it is not shown.
const unnamedVisibleGroups = computed(() => {
    if (!groupsVisible.value) {
        return new Set<number>();
    }

    const unnamed = new Set<number>();

    form.groups.forEach((group, index) => {
        if (group.label.trim() === '') {
            unnamed.add(index);
        }
    });

    return unnamed;
});

const canSubmit = computed(
    () => duplicateCodeIndexes.value.size === 0 && unnamedVisibleGroups.value.size === 0,
);

const selectedImportUlid = ref<string | null>(
    props.preselectedShare && !props.initial ? `${SHARED_IMPORT_PREFIX}${props.preselectedShare}` : null,
);
// A partilha de onde veio a última importação (null para os elementos próprios): vai com o pedido de
// criar, para a cópia ficar registada.
const importedShareUlid = ref<string | null>(null);
// Why the import left the short form (or null) — shown next to the import box.
const importNote = ref<string | null>(null);
// The questions' notes arrive after the rest of the import (importImportedNotes).
const importNotesStatus = ref<'loading' | 'failed' | null>(null);
const importBoxNote = computed<string | null>(() => {
    const notes =
        importNotesStatus.value === 'loading'
            ? 'A copiar os critérios de correção das questões…'
            : importNotesStatus.value === 'failed'
              ? 'Os critérios de correção das questões não foram copiados: não foi possível lê-los. O resto foi importado.'
              : null;

    return [importNote.value, notes].filter((text): text is string => text !== null).join(' ') || null;
});
let importNotesController: AbortController | null = null;
const IMPORT_NOTES_TIMEOUT_MS = 15_000;

onBeforeUnmount(() => importNotesController?.abort());

/**
 * Reads the notes of the imported questions and puts each one in its own question, matched by the
 * source question's ulid. A question the teacher has touched since the import — written in, or
 * written in and cleared again on purpose — or removed is left alone: the teacher's last word wins,
 * and an empty field is not proof that nobody touched it. A newer import abandons this one.
 */
async function importImportedNotes(notesUrl: string, targets: Array<[string, ItemRow]>): Promise<void> {
    importNotesController?.abort();
    const request = new AbortController();
    importNotesController = request;
    importNotesStatus.value = 'loading';
    // Saving waits for this read, so it must end: a server that never answers becomes a failure the
    // import box reports, never a form that cannot be saved.
    let timedOut = false;
    const timer = setTimeout(() => {
        timedOut = true;
        request.abort();
    }, IMPORT_NOTES_TIMEOUT_MS);

    const touched = new Set<ItemRow>();
    const stopWatching = targets.map(([, item]) =>
        watch(
            () => item.criterion_note,
            () => touched.add(item),
            { flush: 'sync' },
        ),
    );

    try {
        const reply = await fetch(notesUrl, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: request.signal,
        });

        if (!reply.ok) {
            throw new Error(String(reply.status));
        }

        const { notes } = (await reply.json()) as { notes: Record<string, string> };

        stopWatching.forEach((stop) => stop());

        if (importNotesController !== request || request.signal.aborted) {
            return;
        }

        for (const [questionUlid, item] of targets) {
            const note = notes[questionUlid];

            if (note !== undefined && !touched.has(item) && form.items.includes(item)) {
                item.criterion_note = note;
            }
        }

        importNotesStatus.value = null;
    } catch {
        if (importNotesController === request && (timedOut || !request.signal.aborted)) {
            importNotesStatus.value = 'failed';
        }
    } finally {
        clearTimeout(timer);
        stopWatching.forEach((stop) => stop());
    }
}

function applyImportedTemplate(): void {
    const selection = selectedImportUlid.value ?? '';
    const shareUlid = selection.startsWith(SHARED_IMPORT_PREFIX) ? selection.slice(SHARED_IMPORT_PREFIX.length) : null;
    const source =
        shareUlid !== null
            ? props.sharedInstruments?.find((instrument) => instrument.share_ulid === shareUlid)
            : props.importableInstruments?.find((instrument) => instrument.ulid === selection);

    if (!source) {
        return;
    }

    importedShareUlid.value = shareUlid;
    const accountShare = shareUlid !== null && 'share_kind' in source && source.share_kind === 'account';
    const notesUrl = accountShare
        ? `/classes/${props.schoolClass.ulid}/instruments/create/partilhas-externas/${shareUlid}/notes`
        : shareUlid !== null
          ? sharedNotes.url({ class: props.schoolClass.ulid, share: shareUlid })
          : sourceNotes.url({ class: props.schoolClass.ulid, instrument: source.ulid });
    const unmatchedDomains = accountShare && 'unmatched_domains' in source ? (source.unmatched_domains ?? []) : [];
    const renamedDomains = accountShare && 'renamed_domains' in source ? (source.renamed_domains ?? []) : [];

    form.title = source.title;
    form.total_points = source.total_points ?? 0;
    form.allow_bonus = source.allow_bonus;
    // The source's groups come along (name, order and which questions sit in each), as new groups of
    // this instrument. A source without them — another subject, another account — puts every question
    // in one unnamed group, never leaving orphans behind.
    const importedGroups = source.groups?.length ? source.groups : [{ label: null }];
    form.groups = importedGroups.map((group) => ({ label: group.label ?? '' }));
    form.items = source.items.map((item) => {
        const uiItem = wireToUiItem({ ...item, criterion_note: '' });
        const groupIndex = item.group_index ?? 0;

        return {
            ...uiItem,
            ulid: undefined,
            has_scores: undefined,
            group_index: groupIndex >= 0 && groupIndex < importedGroups.length ? groupIndex : 0,
        };
    });

    // A previous import's notes must never land in this one.
    importNotesController?.abort();
    importNotesStatus.value = null;
    const noteTargets = source.items
        .map((item, index): [string, ItemRow] | null => (item.has_criterion_note ? [item.ulid, form.items[index]] : null))
        .filter((target): target is [string, ItemRow] => target !== null);

    if (noteTargets.length > 0) {
        void importImportedNotes(notesUrl, noteTargets);
    }

    // The domains ticked must be the domains the imported questions use (in
    // order of first appearance). `previousSelectedDomainIds` moves first so
    // the quick-mode watcher sees no change and never redistributes the
    // imported points.
    const importedDomainIds = Array.from(
        new Set(form.items.flatMap((item) => item.domains.map((allocation) => allocation.domain_id))),
    );
    previousSelectedDomainIds = [...importedDomainIds];
    selectedDomainIds.value = importedDomainIds;

    importNote.value = null;
    const withoutDomain = form.items.some((item) => item.domains.length === 0);

    // Da fotografia de outra conta: os domínios que esta turma não tem dizem-se pelo nome, e as
    // cotações dessas questões ficam sem domínio até o professor o escolher.
    const renamedNote = renamedDomains.length > 0 ? `Nesta turma, ${renamedDomains.join('; ')}.` : null;

    if (unmatchedDomains.length > 0) {
        creationMode.value = 'detailed';
        importNote.value = [
            `Estes domínios não existem nesta turma: ${unmatchedDomains.join(', ')}. As questões que os usavam ficam sem domínio; escolha-o antes de preparar.`,
            renamedNote,
        ]
            .filter((text): text is string => text !== null)
            .join(' ');

        return;
    }

    // O aviso dos domínios renomeados junta-se a qualquer outro que a importação dê.
    const withRenamed = (): void => {
        if (renamedNote !== null) {
            importNote.value = [importNote.value, renamedNote].filter((text): text is string => text !== null).join(' ');
        }
    };

    if (creationMode.value !== 'quick') {
        // Na criação avançada o aviso também se dá: as questões ficam à vista, mas sem domínio.
        if (withoutDomain) {
            importNote.value =
                'Algumas questões avaliavam domínios que esta turma não tem; reveja a distribuição abaixo.';
        }

        withRenamed();

        return;
    }

    if (withoutDomain) {
        creationMode.value = 'detailed';
        importNote.value =
            'Algumas questões avaliavam domínios que esta turma não tem; reveja a distribuição na criação avançada.';
    } else if (!canUseQuickMode.value) {
        creationMode.value = 'detailed';
        importNote.value = groupsVisible.value
            ? 'Importado com os grupos do original, por isso continua na criação avançada.'
            : 'Importado. Este elemento tem bónus ou numeração própria, por isso continua na criação avançada.';
    }

    withRenamed();
}

const selectedDomainIds = ref<number[]>(
    Array.from(
        new Set(
            (props.initial?.items ?? []).flatMap((item) => item.domains.map((allocation) => allocation.domain_id)),
        ),
    ),
);

const expandedQuickAllocations = ref<Set<ItemRow>>(new Set());

function homeDomainId(item: ItemRow): number | null {
    return item.domains[0]?.domain_id ?? null;
}

const quickItemsByDomain = computed(() => {
    const rows = new Map<number, ItemRow[]>();

    for (const domainId of selectedDomainIds.value) {
        rows.set(domainId, form.items.filter((item) => homeDomainId(item) === domainId));
    }

    return rows;
});

function updateItemPoints(item: ItemRow, points: number): void {
    const previous = Number(item.points_possible) || 0;
    const next = Math.max(0, Math.round(points * 10000) / 10000);

    if (item.domains.length === 1) {
        item.domains[0].points = next;
    } else if (previous > 0) {
        item.domains.forEach((allocation, index) => {
            allocation.points = index === item.domains.length - 1
                ? Math.round((next - item.domains.slice(0, -1).reduce((sum, row) => sum + row.points, 0)) * 10000) / 10000
                : Math.round(((Number(allocation.points) || 0) / previous) * next * 10000) / 10000;
        });
    } else if (item.domains.length > 1) {
        item.domains.forEach((allocation, index) => {
            allocation.points = index === 0 ? next : 0;
        });
    }

    item.points_possible = next;
}

function renumberQuickItems(): void {
    const ordered = selectedDomainIds.value.flatMap((domainId) =>
        form.items.filter((item) => homeDomainId(item) === domainId),
    );

    form.items = ordered;
    form.items.forEach((item, index) => {
        item.group_index = 0;
        item.code = `Q${index + 1}`;
    });
}

function distributeQuickPoints(): void {
    const n = form.items.length;

    if (n === 0) {
        return;
    }

    // Divide in whole steps, not raw points — 100 / 14 as points gives
    // 7.1428571..., a value no cotação input here accepts (step="0.25").
    // The remainder left after an even integer split is spread one step at
    // a time across the last few items, rather than dumped whole onto a
    // single one: 400 steps / 14 is 28 each with 8 left over, so 8 items
    // get 29 (7.25) and 6 get 28 (7.00) — never 13 at 7.00 and one at 9.00.
    const totalSteps = Math.round(Math.max(0, Number(form.total_points) || 0) / COTATION_STEP);
    const baseSteps = Math.floor(totalSteps / n);
    const remainderSteps = totalSteps - baseSteps * n;

    form.items.forEach((item, index) => {
        const steps = index >= n - remainderSteps ? baseSteps + 1 : baseSteps;
        updateItemPoints(item, steps * COTATION_STEP);
    });
}

function newQuickItem(domainId: number): ItemRow {
    return {
        group_index: 0,
        code: '',
        label: '',
        points_possible: 0,
        is_bonus: false,
        domains: [{ domain_id: domainId, points: 0 }],
    };
}

function isRemovedDomain(domainId: number): boolean {
    return props.domains.some((domain) => domain.id === domainId && domain.removed);
}

function addQuickQuestion(domainId: number): void {
    form.items.push(newQuickItem(domainId));
    renumberQuickItems();
    distributeQuickPoints();
}

function removeQuickQuestion(domainId: number): void {
    const rows = quickItemsByDomain.value.get(domainId) ?? [];

    if (rows.length <= 1) {
        if (!confirmRemovedDomainRemoval(domainId)) {
            return;
        }

        selectedDomainIds.value = selectedDomainIds.value.filter((id) => id !== domainId);

        return;
    }

    if (!confirmRemovedDomainQuestion(domainId)) {
        return;
    }

    const item = rows[rows.length - 1];
    form.items.splice(form.items.indexOf(item), 1);
    expandedQuickAllocations.value.delete(item);
    renumberQuickItems();
    distributeQuickPoints();
}

function toggleQuickAllocations(item: ItemRow): void {
    const expanded = new Set(expandedQuickAllocations.value);

    if (expanded.has(item)) {
        expanded.delete(item);
    } else {
        expanded.add(item);
    }

    expandedQuickAllocations.value = expanded;
}

let previousSelectedDomainIds = [...selectedDomainIds.value];

// Um domínio retirado não se pode voltar a marcar: no modo rápido, tirá-lo
// leva as questões dele, e por isso pergunta-se antes. No avançado não leva
// nada, e a caixa só se solta quando já nenhuma questão o usa.
function confirmRemovedDomainRemoval(domainId: number): boolean {
    const domain = props.domains.find((candidate) => candidate.id === domainId);

    if (!domain?.removed || creationMode.value !== 'quick') {
        return true;
    }

    return window.confirm(
        `"${domain.name ?? domain.label}" saiu do perfil: se o desmarcar, as questões só deste domínio saem do elemento, nas repartidas a parte dele passa para os outros domínios, as cotações são redistribuídas e não o pode voltar a marcar (para desfazer, saia sem guardar). Continuar?`,
    );
}

// «− Questão» num domínio retirado: a questão não se pode voltar a criar.
function confirmRemovedDomainQuestion(domainId: number): boolean {
    const domain = props.domains.find((candidate) => candidate.id === domainId);

    if (!domain?.removed) {
        return true;
    }

    return window.confirm(
        `"${domain.name ?? domain.label}" saiu do perfil: se retirar esta questão, as cotações são redistribuídas e não a pode voltar a criar neste domínio (para desfazer, saia sem guardar). Continuar?`,
    );
}

function domainHint(domain: Option): string | undefined {
    if (!domain.removed) {
        return undefined;
    }

    if (!selectedDomainIds.value.includes(domain.id)) {
        return 'Este domínio saiu do perfil: não se pode voltar a marcar.';
    }

    return canToggleDomain(domain) ? undefined : 'Este domínio saiu do perfil: só se pode desmarcar quando nenhuma questão o usar.';
}

function onDomainClick(domainId: number, event: Event): void {
    if (selectedDomainIds.value.includes(domainId) && !confirmRemovedDomainRemoval(domainId)) {
        event.preventDefault();
    }
}

function canToggleDomain(domain: Option): boolean {
    if (!domain.removed) {
        return true;
    }

    return (
        selectedDomainIds.value.includes(domain.id) &&
        (creationMode.value === 'quick' || !form.items.some((item) => item.domains.some((allocation) => allocation.domain_id === domain.id)))
    );
}

watch(selectedDomainIds, (domainIds) => {
    if (creationMode.value !== 'quick') {
        previousSelectedDomainIds = [...domainIds];

        return;
    }

    const added = domainIds.filter((domainId) => !previousSelectedDomainIds.includes(domainId));
    const removed = previousSelectedDomainIds.filter((domainId) => !domainIds.includes(domainId));

    // Same set as before (e.g. an import already set the questions up): there
    // is nothing to add, remove or redistribute.
    if (added.length === 0 && removed.length === 0) {
        return;
    }

    for (const domainId of removed) {
        // Um domínio retirado só leva as questões que são só dele: as repartidas
        // ficam, e a parte dele passa para os outros (é o que a pergunta diz).
        form.items = isRemovedDomain(domainId)
            ? form.items.filter((item) => item.domains.length === 0 || item.domains.some((allocation) => allocation.domain_id !== domainId))
            : form.items.filter((item) => homeDomainId(item) !== domainId);

        for (const item of form.items) {
            if (!item.domains.some((allocation) => allocation.domain_id === domainId)) {
                continue;
            }

            item.domains = item.domains.filter((allocation) => allocation.domain_id !== domainId);
            const remaining = item.domains.reduce((sum, allocation) => sum + (Number(allocation.points) || 0), 0);

            if (remaining > 0) {
                item.domains.forEach((allocation, index) => {
                    allocation.points = index === item.domains.length - 1
                        ? Math.round((Number(item.points_possible) - item.domains.slice(0, -1).reduce((sum, row) => sum + row.points, 0)) * 10000) / 10000
                        : Math.round(((Number(allocation.points) || 0) / remaining) * Number(item.points_possible) * 10000) / 10000;
                });
            }
        }
    }

    for (const domainId of added) {
        const placeholder = form.items.length === 1 && form.items[0].domains.length === 0
            ? form.items[0]
            : null;

        if (placeholder) {
            placeholder.domains = [{ domain_id: domainId, points: Number(placeholder.points_possible) || 0 }];
        } else {
            form.items.push(newQuickItem(domainId));
        }
    }

    if (domainIds.length === 0) {
        form.items = [{
            group_index: 0,
            code: 'Q1',
            label: '',
            points_possible: Number(form.total_points) || 0,
            is_bonus: false,
            domains: [],
        }];
    } else {
        renumberQuickItems();
        distributeQuickPoints();
    }

    previousSelectedDomainIds = [...domainIds];
}, { deep: true });

// Returning to the short form is safe only while no detailed structure would
// be hidden. The form state is never reset when modes change.
//
// This asks one question only: is the STRUCTURE still expressible in the short
// form — a single unnamed group, sequential Q1..Qn codes, no bonus? (An item's
// label is the «Conteúdo» line of the grid and has a field in the short form.) Whether the form is COMPLETE enough to submit is a different question,
// answered at submit time by `quickStructureValid` here and by InstrumentRequest
// on the server (both of which require a domain per item for a real
// "Preparar grelha" submission). Mixing the two blocked the return for a
// brand-new instrument whose pristine state has no domains yet: nothing had
// been built in the advanced form, so there was nothing to lose, and yet the
// way back was closed. An incomplete form should move freely between modes.
const canUseQuickMode = computed(() =>
    form.groups.length === 1 &&
    form.groups[0].label.trim() === '' &&
    form.items.length >= 1 &&
    form.items.every((item, index) =>
        item.group_index === 0 &&
        item.code === `Q${index + 1}` &&
        !item.is_bonus
    ) &&
    !form.allow_bonus,
);

if (props.initial && canUseQuickMode.value) {
    creationMode.value = 'quick';
}

function showDetailedMode(): void {
    creationMode.value = 'detailed';
}

function showQuickMode(): void {
    if (canUseQuickMode.value) {
        creationMode.value = 'quick';
        previousSelectedDomainIds = [...selectedDomainIds.value];
    }
}

// Precomputed (not plain functions called inline in v-for) so typing in one
// item doesn't re-run a fresh map/filter over the whole list on every
// keystroke for every domain section on screen.
// A single-domain instrument ("Ficha de Gramática") has nothing to distribute,
// so every question is that domain at 100% and the teacher never has to say so.
// Driven from here rather than from InstrumentDomainAllocations because
// form.items is this component's own state — a child writing into a prop would
// be mutating something it does not own.
watch(
    [() => form.items, selectedDomainIds],
    () => {
        if (creationMode.value === 'quick' || selectedDomainIds.value.length !== 1) {
            return;
        }

        const domainId = selectedDomainIds.value[0];

        for (const item of form.items) {
            // Only while the question is untouched or already on that single
            // domain — a question deliberately split across domains keeps what
            // the teacher gave it.
            if (item.domains.length > 1) {
                continue;
            }

            const points = Number(item.points_possible) || 0;

            if (item.domains.length === 0) {
                if (!isRemovedDomain(domainId)) {
                    item.domains.push({ domain_id: domainId, points });
                }

                continue;
            }

            if (item.domains[0].domain_id === domainId) {
                item.domains[0].points = points;
            }
        }
    },
    { deep: true, immediate: true },
);

// Rounded to the same 4 decimal places points_possible is stored at —
// summing several exact values can still leave a binary tail (7.25 + 9 can
// print as 16.25 or as 16.249999999999998 depending on what else fed into
// the sum), and that tail is what the teacher would see and what a naive
// !== 100 check would fail on. Rounding here fixes the number itself, not
// just how it's printed — totalMatches below still compares with a
// tolerance on top of it, but this is what keeps 100 reading as 100.
const itemsTotal = computed(() =>
    Math.round(
        form.items.reduce(
            (sum, item) =>
                item.is_bonus ? sum : sum + (Number(item.points_possible) || 0),
            0,
        ) * 10000,
    ) / 10000,
);

const totalMatches = computed(
    () =>
        form.allow_bonus ||
        Math.abs(itemsTotal.value - Number(form.total_points)) < 0.0001,
);

// Attributed per allocation row, not per item — a question split across two
// domains contributes its own partial points to each, never the item's full
// total to both (an item can't be cleanly filed under a single domain here).
const domainTotals = computed(() => {
    const totals = new Map<number, number>();

    for (const domainId of selectedDomainIds.value) {
        totals.set(domainId, 0);
    }

    for (const item of form.items) {
        for (const allocation of item.domains) {
            if (totals.has(allocation.domain_id)) {
                totals.set(allocation.domain_id, (totals.get(allocation.domain_id) ?? 0) + (Number(allocation.points) || 0));
            }
        }
    }

    // Same reasoning as itemsTotal: round the accumulated value itself, not
    // just its later display, so a domain that should read as 25 never
    // prints as 24.999999999999996.
    for (const [domainId, total] of totals) {
        totals.set(domainId, Math.round(total * 10000) / 10000);
    }

    return totals;
});

// O4: uma estrutura incompleta só se apresenta como erro depois de o professor
// mexer nos domínios ou tentar guardar; antes, é uma indicação neutra do que
// falta — está legitimamente a preencher.
const structureAttempted = ref(false);

const quickStructureValid = computed(() => {
    if (creationMode.value !== 'quick') {
        return true;
    }

    return selectedDomainIds.value.length > 0 &&
        totalMatches.value &&
        form.items.every((item) => {
            if (item.domains.length === 0) {
                return false;
            }

            const allocated = item.domains.reduce((sum, allocation) => sum + (Number(allocation.points) || 0), 0);

            return Math.abs(allocated - Number(item.points_possible)) < 0.0001;
        });
});

// ------------------------------------------------- what the teacher is told

const numberFormat = new Intl.NumberFormat('pt-PT', { maximumFractionDigits: 4, useGrouping: false });

// Decimal comma, no trailing zeros: 20 → «20», 0.25 → «0,25».
function formatNumber(value: number): string {
    return numberFormat.format(Math.round(value * 10000) / 10000);
}

// «III-5» when the question sits in a named group, otherwise just its code.
function questionName(index: number): string {
    const item = form.items[index];

    if (!item) {
        return String(index + 1);
    }

    const group = groupsVisible.value ? (form.groups[item.group_index]?.label ?? '').trim() : '';
    const code = String(item.code ?? '').trim() || String(index + 1);

    return group === '' ? code : `${group}-${code}`;
}

// Domain points are stored to 2 decimals when loaded from the server's
// percentages, so a split like 3 × 33,33 % of 10 reads 9,99. Anything inside
// this margin is that rounding, not a real gap (cotações move in steps of 0,25).
const DISTRIBUTION_TOLERANCE = 0.05;

/**
 * Why «Preparar grelha» would be refused, worked out here so the teacher is told
 * BEFORE submitting. It mirrors InstrumentBuilder::guard() for a non-draft: the
 * questions must add up to the total (unless bonus is allowed) and a question
 * with domains must distribute its points across them. A question with no
 * domain at all is legitimate and never listed.
 */
const MAX_CODE_LENGTH = 16;

// Why a question's code is unusable, by position in form.items — the server
// requires `items.*.code` (required, max:16) for EVERY intent, so these stop
// «Guardar» as well as «Preparar grelha».
function codeProblem(index: number): string | null {
    const code = String(form.items[index]?.code ?? '').trim();

    if (code === '') {
        return `A ${index + 1}.ª questão não tem código. Cada questão precisa de um código, por exemplo Q${index + 1}.`;
    }

    if ([...code].length > MAX_CODE_LENGTH) {
        return `O código «${code}» tem mais de ${MAX_CODE_LENGTH} caracteres.`;
    }

    return null;
}

const codeProblems = computed(() => {
    const problems = new Map<number, string>();

    form.items.forEach((_item, index) => {
        const problem = codeProblem(index);

        if (problem) {
            problems.set(index, problem);
        }
    });

    return problems;
});

// What stops saving, whatever the intent.
// While an import's question notes are still on their way, saving would send the questions without
// them and the late reply would land in a page already gone: lost without a word. Saving waits, and
// says why. A failed read does not block — the import box says the notes were not copied.
const notesPendingReason = 'Os critérios de correção das questões importadas ainda estão a ser copiados; é possível guardar assim que terminar.';

const saveBlockers = computed<string[]>(() => [
    ...codeProblems.value.values(),
    ...(importNotesStatus.value === 'loading' ? [notesPendingReason] : []),
]);

const prepareBlockers = computed<string[]>(() => {
    const reasons: string[] = [];
    const declared = form.total_points;

    // A causa primeira, quando é essa: sem perfil não há domínios, e sem
    // domínios não há grelha.
    if (props.domains.length === 0 && !props.alreadyPrepared) {
        reasons.push(
            missingProfile.value
                ? `${props.schoolClass.label} ainda não tem perfil de avaliação, e os domínios vêm dele. A grelha pode ser preparada quando o perfil estiver associado (veja o passo no início do formulário).`
                : `${props.schoolClass.label} não tem perfil de avaliação, e os domínios vêm dele: sem perfil não há grelha para preparar.`,
        );
    }

    if (!form.allow_bonus && declared !== null && String(declared) !== '') {
        const difference = Math.round((Number(declared) - itemsTotal.value) * 10000) / 10000;

        if (Math.abs(difference) >= 0.0001) {
            const gap = Math.abs(difference);
            const missing = difference > 0;
            const verb = gap === 1 ? (missing ? 'falta' : 'sobra') : missing ? 'faltam' : 'sobram';

            reasons.push(
                `A soma das cotações é ${formatNumber(itemsTotal.value)} e a cotação total é ${formatNumber(Number(declared))}: ${verb} ${formatNumber(gap)} ${gap === 1 ? 'ponto' : 'pontos'}.`,
            );
        }
    }

    form.items.forEach((item, index) => {
        if (item.domains.length === 0) {
            return;
        }

        const allocated =
            Math.round(item.domains.reduce((sum, allocation) => sum + (Number(allocation.points) || 0), 0) * 10000) / 10000;
        const possible = Number(item.points_possible) || 0;

        if (allocated <= 0 && possible <= 0) {
            reasons.push(`A questão ${questionName(index)} tem domínios, mas não tem pontos para distribuir por eles.`);
        } else if (allocated <= 0 || Math.abs(allocated - possible) >= DISTRIBUTION_TOLERANCE) {
            reasons.push(
                `A questão ${questionName(index)} tem domínios, mas os pontos distribuídos (${formatNumber(allocated)}) não somam a cotação (${formatNumber(possible)}).`,
            );
        }
    });

    return reasons;
});

// Outside a draft the structure rules are not «only for preparing»: the server
// refuses the save itself.
const structureBlocksSave = computed(() => props.alreadyPrepared === true && prepareBlockers.value.length > 0);

const errorMap = computed(() => (form.errors ?? {}) as Record<string, string | undefined>);
// `impact` is not an error to fix: it is the R7 «what changes» step, shown in its own dialog.
const errorKeys = computed(() => Object.keys(errorMap.value).filter((key) => key !== 'impact' && errorMap.value[key]));
const hasFormErrors = computed(() => errorKeys.value.length > 0);

const FIELD_LABELS: Record<string, string> = {
    title: 'Designação',
    academic_period_id: 'Período',
    instrument_type_id: 'Tipo',
    custom_instrument_type_name: 'Designação do tipo',
    applied_on: 'Data',
    purpose: 'Finalidade',
    total_points: 'Cotação total',
    allow_bonus: 'Bónus',
    counts_toward_classification: 'Conta para a classificação',
    submission_intent: 'Pedido',
    groups: 'Grupos',
};

const ITEM_FIELD_LABELS: Record<string, string> = {
    code: 'Código',
    label: 'Conteúdo',
    criterion_note: 'Critérios de correção',
    points_possible: 'Cotação',
    ulid: 'Identificação',
    is_bonus: 'Bónus',
    group_index: 'Grupo',
    domains: 'Domínios',
};

function describeErrorKey(key: string): string {
    const item = /^items\.(\d+)\.([^.]+)/.exec(key);

    if (item) {
        return `Questão ${questionName(Number(item[1]))} — ${ITEM_FIELD_LABELS[item[2]] ?? item[2]}`;
    }

    const group = /^groups\.(\d+)\.([^.]+)/.exec(key);

    if (group) {
        return `Grupo ${groupLabelFor(Number(group[1]))} — ${group[2] === 'label' ? 'Nome' : group[2] === 'ulid' ? 'Identificação' : group[2]}`;
    }

    return FIELD_LABELS[key] ?? key;
}

// Everything the server reported except the general `items` message, which is
// shown on its own line.
const detailedErrors = computed(() =>
    errorKeys.value
        .filter((key) => key !== 'items')
        .map((key) => ({ key, where: describeErrorKey(key), message: errorMap.value[key] as string })),
);

function errorsUnder(prefix: string): string[] {
    return Array.from(
        new Set(
            errorKeys.value
                .filter((key) => key.startsWith(prefix))
                .map((key) => errorMap.value[key] as string),
        ),
    );
}

// `index` is the position in form.items — exactly what the server reports.
function itemErrors(index: number): string[] {
    return errorsUnder(`items.${index}.`);
}

function groupErrors(index: number): string[] {
    return errorsUnder(`groups.${index}.`);
}

const errorSummary = ref<HTMLElement | null>(null);

async function revealErrors(): Promise<void> {
    await nextTick();

    const element = errorSummary.value;

    if (!element) {
        return;
    }

    if (typeof element.scrollIntoView === 'function') {
        element.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }

    if (typeof element.focus === 'function') {
        element.focus({ preventScroll: true });
    }
}

// ------------------------------------------- unsaved changes and re-aligning

// What the teacher can change, without the transient `submission_intent` and
// without `has_scores` (server state). Compared as text against `baseline`,
// instead of leaning on form.isDirty, which `transform` and the intent would
// muddy.
function snapshotOf(data: InstrumentData): string {
    return JSON.stringify({
        title: data.title,
        academic_period_id: data.academic_period_id,
        instrument_type_id: data.instrument_type_id,
        custom_instrument_type_name: data.custom_instrument_type_name,
        applied_on: data.applied_on,
        purpose: data.purpose,
        counts_toward_classification: data.counts_toward_classification,
        total_points: data.total_points === null || data.total_points === undefined ? '' : String(data.total_points),
        allow_bonus: data.allow_bonus,
        groups: data.groups.map((group) => ({ ulid: group.ulid ?? null, label: group.label })),
        items: data.items.map((item) => ({
            ulid: item.ulid ?? null,
            group_index: item.group_index,
            code: item.code,
            label: item.label ?? '',
            criterion_note: item.criterion_note ?? '',
            points_possible: item.points_possible,
            is_bonus: item.is_bonus,
            domains: item.domains.map((allocation) => ({
                domain_id: allocation.domain_id,
                points: Number(allocation.points) || 0,
            })),
        })),
    });
}

function currentSnapshot(): string {
    return snapshotOf(form as unknown as InstrumentData);
}

// Taken once the setup-time watchers above have had their say (the
// single-domain one fills allocations immediately), so a pristine form is clean.
const baseline = ref(currentSnapshot());
const hasUnsavedChanges = computed(() => currentSnapshot() !== baseline.value);

const UNSAVED_MESSAGE = 'Tem alterações por guardar neste elemento de avaliação. Sair sem guardar?';

// True from the moment the teacher submits until that visit finishes: the form's
// own visit must never trigger the «unsaved changes» question.
let submitting = false;
let submittedSnapshot = '';
// A save was accepted and the page's new `initial` is still on its way (or the
// other way round): the two arrive in either order.
let awaitingInitial = false;
let latestInitial: WireInstrumentData | undefined;
let initialChanged = false;

// ------------------------------------------- the missing profile (F1)
//
// Sem perfil não há domínios. O professor pode ir criar ou tornar disponível o
// perfil e voltar: o que já escreveu vai para o sessionStorage do separador,
// por turma, e é recuperado ao regressar (ver lib/profileRequirement.ts). Fica
// lá, atualizado, até ser guardado, descartado ou expirar; depois de uma saída
// falhada ou de sair sem guardar, ao reabrir só se OFERECE.
// Associar um perfil já disponível acontece AQUI, sem sair da página: o
// formulário não é tocado e só os domínios chegam com a página recarregada.

// `class_label`: só para nomear a turma no aviso antes de mudar de organização.
type InstrumentDraft = { version: 1; creation_mode: CreationMode; class_label?: string; form: Omit<InstrumentData, 'submission_intent'> };

// A saída para o perfil é deliberada e o rascunho já ficou guardado: não se
// pergunta «sair sem guardar?».
let leavingForProfile = false;

const restoredDraft = ref(false);
const profileJustResolved = ref(false);
// Um rascunho desta turma que não é para recuperar sozinho: só se oferece.
const offeredDraft = ref<{ savedAt: number | null } | null>(null);

// O rascunho é de quem o escreveu, nesta organização (lib/profileRequirement.ts).
const page = usePage();
const draftOwner = computed(() => storageOwner((page.props as { auth?: Parameters<typeof storageOwner>[0] }).auth));

// Este formulário mantém o rascunho guardado em dia (depois de sair para o
// perfil, de o recuperar ou de o oferecer e aceitar). `linkedOwner` e
// `linkedClassUlid` fixam o dono e a turma de então: se a conta, a organização
// ou a turma mudarem (um componente reaproveitado), deixa de se gravar.
let draftLinked = false;
let linkedOwner = '';
let linkedClassUlid = '';
let draftResume = false;

function buildDraft(): InstrumentDraft {
    return {
        version: 1,
        creation_mode: creationMode.value,
        class_label: props.schoolClass.label,
        form: {
            groups: form.groups.map((group) => ({ ...group })),
            title: form.title,
            academic_period_id: form.academic_period_id,
            instrument_type_id: form.instrument_type_id,
            custom_instrument_type_name: form.custom_instrument_type_name,
            applied_on: form.applied_on,
            purpose: form.purpose,
            counts_toward_classification: form.counts_toward_classification,
            total_points: form.total_points,
            allow_bonus: form.allow_bonus,
            items: form.items.map((item) => ({ ...item, domains: item.domains.map((allocation) => ({ ...allocation })) })),
        },
    };
}

function linkDraft(resume: boolean): void {
    draftLinked = true;
    linkedOwner = draftOwner.value;
    linkedClassUlid = props.schoolClass.ulid;
    draftResume = resume;
}

function unlinkDraft(): void {
    draftLinked = false;
    linkedOwner = '';
    linkedClassUlid = '';
    draftResume = false;
}

/**
 * Grava o rascunho ligado. Outro dono entretanto: esquece-o, nunca o passa.
 * Outra turma no mesmo componente: deixa de gravar (nunca na chave errada).
 * `background`: gravação que o professor não pediu agora (sincronização,
 * desmontar) — recusada depois de «Terminar sessão».
 */
function persistDraft(background = true): boolean {
    if (!draftLinked) {
        return false;
    }

    if (draftOwner.value !== linkedOwner) {
        forgetInstrumentDraft(linkedClassUlid);
        unlinkDraft();

        return false;
    }

    if (props.schoolClass.ulid !== linkedClassUlid) {
        unlinkDraft();

        return false;
    }

    // While the imported questions' notes are still being read, the form holds those questions
    // without their notes, and a reload or leaving aborts the read: a draft taken now would bring
    // them back without notes and without a word. The draft already stored stays as it was; the
    // watch below writes the complete one as soon as the read ends, with the notes or with the
    // failure the import box reports.
    if (background && importNotesStatus.value === 'loading') {
        return false;
    }

    return saveInstrumentDraft(linkedClassUlid, buildDraft(), linkedOwner, { resume: draftResume, background });
}

function setDraftResume(resume: boolean): void {
    if (!draftLinked) {
        return;
    }

    draftResume = resume;
    persistDraft();
}

/**
 * Guarda o que foi escrito antes de sair para o perfil. Só se ficou MESMO
 * guardado se dispensa o «sair sem guardar?»; se o sessionStorage falhar,
 * a pergunta continua de guarda e o cartão diz que o rascunho não ficou.
 * Fica como «só oferecer» até a visita arrancar mesmo (leave-started).
 */
function stashDraft(): boolean {
    // A draft taken now would hold the imported questions without their notes, and leaving aborts
    // the read: the notes would be lost without a word. «Not saved» keeps the resolver's warning and
    // the leave-without-saving guard in place instead.
    if (importNotesStatus.value === 'loading') {
        return false;
    }

    linkDraft(false);
    const saved = persistDraft(false);

    if (!saved) {
        unlinkDraft();
    }

    // O que estava oferecido foi substituído pelo que está no ecrã.
    offeredDraft.value = null;
    leavingForProfile = saved;

    return saved;
}

// A visita para o perfil arrancou: ao voltar, o rascunho recupera-se sozinho.
function onLeaveStarted(): void {
    setDraftResume(true);
}

// A visita para o perfil acabou sem sair daqui (403, rede, Voltar): o
// formulário volta a perguntar antes de sair, e o rascunho — que continua
// guardado, porque é trabalho do professor — deixa de se recuperar sozinho.
function onLeaveEnded(arrived: boolean): void {
    if (arrived) {
        return;
    }

    leavingForProfile = false;
    setDraftResume(false);
}

/** O rascunho desta turma, se for válido; um inválido é esquecido. */
function readDraft(): { draft: InstrumentDraft; savedAt: number | null; resume: boolean } | null {
    const stored = storedInstrumentDraft<InstrumentDraft>(props.schoolClass.ulid, draftOwner.value);

    if (stored === null) {
        return null;
    }

    const draft = stored.draft;

    if (!draft || draft.version !== 1 || !draft.form || !Array.isArray(draft.form.items)) {
        forgetInstrumentDraft(props.schoolClass.ulid);

        return null;
    }

    return stored;
}

function applyDraft(draft: InstrumentDraft): void {
    const knownDomainIds = new Set(props.domains.map((domain) => domain.id));
    const { items, groups, ...fields } = draft.form;

    // Um rascunho com um período diferente do que a data dá foi uma escolha do professor.
    periodChosen.value = fields.academic_period_id != null && fields.academic_period_id !== solePeriodId(fields.applied_on || (props.today ?? ''));
    Object.assign(form, fields);
    form.groups = Array.isArray(groups) && groups.length ? groups.map((group) => ({ ulid: undefined, label: String(group.label ?? '') })) : [{ label: '' }];
    form.items = items.map((item) => ({
        ...item,
        ulid: undefined,
        has_scores: undefined,
        domains: (item.domains ?? []).filter((allocation) => knownDomainIds.has(allocation.domain_id)),
    }));

    const draftDomainIds = Array.from(new Set(form.items.flatMap((item) => item.domains.map((allocation) => allocation.domain_id))));
    // Moves first, so the quick-mode watcher sees nothing to redistribute.
    previousSelectedDomainIds = [...draftDomainIds];
    selectedDomainIds.value = draftDomainIds;
    creationMode.value = draft.creation_mode === 'detailed' || !canUseQuickMode.value ? 'detailed' : 'quick';
    restoredDraft.value = true;
}

/** A tarefa em espera é desta turma e regressa a esta página? */
function returningToTask(): boolean {
    const task = pendingTask(draftOwner.value);

    return task !== null && task.class_ulid === props.schoolClass.ulid && samePath(task.return_url, currentPath());
}

function restoreDraft(): void {
    // Só ao criar: um elemento que já existe tem a sua versão no servidor.
    if (props.initial || props.method !== 'post') {
        return;
    }

    const stored = readDraft();

    if (stored === null) {
        return;
    }

    // `resume` só conta com a tarefa em espera desta turma (o regresso) ou
    // num recarregamento desta página. Sem isso — tarefa cancelada, expirada,
    // ou chegou-se aqui por outro caminho —, oferece-se.
    const returning = stored.resume && returningToTask();

    if (!stored.resume || !(returning || isReloadOfCurrentPage())) {
        // Não é o regresso de uma tarefa: nada se preenche sem o professor pedir.
        offeredDraft.value = { savedAt: stored.savedAt };

        return;
    }

    // De volta da tarefa (ou recarregado a meio): recupera-se, e o rascunho
    // continua guardado — e em dia — até ser guardado ou descartado.
    applyDraft(stored.draft);
    linkDraft(true);

    // De volta à tarefa: cumpriu-se (a faixa faria o mesmo ao chegar aqui).
    if (returning) {
        forgetPendingTask();
    }
}

// M1: recuperar substitui tudo; com algo já escrito, pergunta-se primeiro.
// O mesmo diálogo serve a saída para o perfil com um texto oferecido (ver
// confirmLeaveForProfile): `leaveForProfile` é a saída que ficou à espera.
const confirmRecoverOpen = ref(false);
const confirmRecoverMode = ref<'recover' | 'leave'>('recover');
let leaveForProfile: (() => void) | null = null;

watch(confirmRecoverOpen, (open) => {
    if (!open) {
        leaveForProfile = null;
    }
});

function recoverOfferedDraft(): void {
    if (hasUnsavedChanges.value) {
        confirmRecoverMode.value = 'recover';
        confirmRecoverOpen.value = true;

        return;
    }

    applyOfferedDraft();
}

function applyOfferedDraft(): void {
    confirmRecoverOpen.value = false;
    const stored = readDraft();
    offeredDraft.value = null;

    // Entretanto expirou, foi descartado ou terminou a sessão: nada a recuperar.
    if (stored === null) {
        return;
    }

    applyDraft(stored.draft);
    linkDraft(true);
    persistDraft(false);
}

/**
 * Sair para o perfil com um texto OFERECIDO (pendente, não recuperado): gravar
 * o que está no ecrã substituía-o sem perguntar. Com algo escrito, pergunta-se
 * («Substituir e continuar» ou «Recuperar o anterior»). Com o formulário em
 * branco não há nada a substituir: recupera-se o texto oferecido, que segue
 * com a tarefa — nada se perde. Devolve true se ficou a perguntar.
 */
function confirmLeaveForProfile(proceed: () => void): boolean {
    if (offeredDraft.value === null) {
        return false;
    }

    if (!hasUnsavedChanges.value) {
        applyOfferedDraft();

        return false;
    }

    leaveForProfile = proceed;
    confirmRecoverMode.value = 'leave';
    confirmRecoverOpen.value = true;

    return true;
}

function replaceOfferedAndLeave(): void {
    const proceed = leaveForProfile;
    confirmRecoverOpen.value = false;
    leaveForProfile = null;
    proceed?.();
}

function discardOfferedDraft(): void {
    forgetInstrumentDraft(props.schoolClass.ulid);
    offeredDraft.value = null;
}

// «de 14:32» (hoje) ou «de ontem, 14:32» — a validade é de 24 h.
const offeredDraftTime = computed(() => {
    const savedAt = offeredDraft.value?.savedAt;

    if (savedAt === null || savedAt === undefined) {
        return null;
    }

    const saved = new Date(savedAt);
    const time = saved.toLocaleTimeString('pt-PT', { hour: '2-digit', minute: '2-digit' });

    return saved.toDateString() === new Date().toDateString() ? time : `ontem, ${time}`;
});

function discardRestoredDraft(): void {
    forgetInstrumentDraft(props.schoolClass.ulid);
    unlinkDraft();
    // De volta ao formulário em branco desta página (os valores com que nasceu).
    previousSelectedDomainIds = [];
    selectedDomainIds.value = [];
    form.reset();
    // O rascunho descartado não deixa uma escolha de período por trás: volta a valer a data (#474).
    periodChosen.value = props.defaultAcademicPeriodId != null;
    creationMode.value = props.defaultCreationMode ?? 'quick';
    restoredDraft.value = false;
}

// Depois do baseline: o que se recupera não está no servidor, por isso conta
// como «por guardar».
restoreDraft();

// O rascunho ligado acompanha o que se escreve: um recarregamento acidental
// não perde nada do que veio depois da recuperação.
watch(
    () => [currentSnapshot(), creationMode.value, importNotesStatus.value],
    () => {
        persistDraft();
    },
);

watch(
    () => props.profileRequirement,
    (next, previous) => {
        if (previous != null && !previous.has_profile && (next == null || next.has_profile)) {
            profileJustResolved.value = true;
        }
    },
);

useUnsavedCheck(() => !submitting && !leavingForProfile && hasUnsavedChanges.value);

function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (submitting || leavingForProfile || !hasUnsavedChanges.value) {
        return;
    }

    event.preventDefault();
    event.returnValue = '';
}

let stopRouterListener: (() => void) | null = null;

onMounted(() => {
    // Chegou de «Copiar para esta turma» (`?partilha=`): a importação aplica-se logo, sem pedir o
    // mesmo botão outra vez. É seguro: nada fica gravado até «Preparar grelha». Nunca por cima de um
    // rascunho recuperado (restoreDraft, no setup): esse é trabalho do professor, e a partilha fica
    // escolhida na caixa de importação para a aplicar quando quiser.
    if (props.preselectedShare && !props.initial && selectedImportUlid.value !== null && !restoredDraft.value) {
        applyImportedTemplate();
    }

    window.addEventListener('beforeunload', onBeforeUnload);
    stopRouterListener = router.on('before', (event) => {
        const visit = event.detail.visit as { method?: string; prefetch?: boolean; only?: string[]; async?: boolean };

        // Only a real navigation away: the form's own visit, other actions on the
        // page (a DELETE, say), prefetches, partial reloads and async visits
        // (`router.reload()` after associating the profile) all go through.
        if (submitting || leavingForProfile || !hasUnsavedChanges.value) {
            return;
        }

        if (visit.async || visit.method !== 'get' || visit.prefetch || (visit.only?.length ?? 0) > 0) {
            return;
        }

        if (!window.confirm(UNSAVED_MESSAGE)) {
            return false;
        }
    });
});

onBeforeUnmount(() => {
    // Saiu do formulário sem guardar (e não para o perfil): o rascunho fica,
    // mas ao reabrir só se oferece. Um recarregamento não passa por aqui, por
    // isso continua a recuperar-se sozinho.
    if (!leavingForProfile) {
        setDraftResume(false);
    }

    window.removeEventListener('beforeunload', onBeforeUnload);
    stopRouterListener?.();
    stopRouterListener = null;
});

function markSaved(snapshot: string): void {
    baseline.value = snapshot;

    if (typeof form.defaults === 'function') {
        form.defaults();
    }
}

function onSaveAccepted(): void {
    // Create has no `initial` to wait for: the redirect leaves the page, and what
    // is on screen is what was saved.
    if (!props.initial) {
        markSaved(currentSnapshot());
        // Concluído: o rascunho de quando faltava o perfil já não é preciso.
        unlinkDraft();
        forgetInstrumentDraft(props.schoolClass.ulid);

        return;
    }

    awaitingInitial = true;
    syncWithServer();
}

watch(
    () => props.initial,
    (next) => {
        latestInitial = next;
        initialChanged = true;
        syncWithServer();
    },
);

/**
 * After an accepted save the server may have given new identities to questions
 * and groups that were new in this submit. Inertia keeps this component (and its
 * state) across that redirect, so without this the next save would send them
 * without a ulid and the server would delete and re-create them.
 *
 * Runs only when BOTH the save was accepted AND the new `initial` arrived — never
 * after a refusal, so what the teacher typed is never thrown away.
 */
function syncWithServer(): void {
    if (!awaitingInitial || !initialChanged || !latestInitial) {
        return;
    }

    awaitingInitial = false;
    initialChanged = false;

    const server = uiFromInitial(latestInitial);
    const serverSnapshot = snapshotOf(server);

    if (currentSnapshot() === submittedSnapshot) {
        // Untouched since the submit: adopt the server's version wholesale.
        const domainIds = Array.from(
            new Set(server.items.flatMap((item) => item.domains.map((allocation) => allocation.domain_id))),
        );
        const missing = domainIds.filter((id) => !selectedDomainIds.value.includes(id));

        // Moves first, so the quick-mode watcher sees nothing to redistribute.
        previousSelectedDomainIds = [...selectedDomainIds.value, ...missing];

        form.title = server.title;
        form.academic_period_id = server.academic_period_id;
        form.instrument_type_id = server.instrument_type_id;
        form.custom_instrument_type_name = server.custom_instrument_type_name;
        form.applied_on = server.applied_on;
        form.purpose = server.purpose;
        form.counts_toward_classification = server.counts_toward_classification;
        form.total_points = server.total_points;
        form.allow_bonus = server.allow_bonus;
        form.groups = server.groups;
        form.items = server.items;
        expandedQuickAllocations.value = new Set();

        if (missing.length > 0) {
            selectedDomainIds.value = [...selectedDomainIds.value, ...missing];
        }

        markSaved(serverSnapshot);

        return;
    }

    // The teacher kept typing while the save was in flight: keep their text and
    // only hand over the identities the server created, matched by group and code.
    server.groups.forEach((serverGroup, index) => {
        const own = form.groups[index];

        if (own && !own.ulid && own.label.trim() === serverGroup.label.trim()) {
            own.ulid = serverGroup.ulid;
        }
    });

    const serverByKey = new Map(
        server.items.map((item) => [`${item.group_index}:${String(item.code).trim().toLowerCase()}`, item]),
    );

    for (const item of form.items) {
        const match = serverByKey.get(`${item.group_index}:${String(item.code).trim().toLowerCase()}`);

        if (match && !item.ulid) {
            item.ulid = match.ulid;
        }

        if (match) {
            item.has_scores = match.has_scores;
        }
    }

    // Still unsaved relative to the server, so the leave warning stays on.
    baseline.value = serverSnapshot;
}

// R7: a change that moves results already recorded comes back unsaved, with the
// impact (who and what changes) computed on the server. Confirming sends its
// fingerprint, and the server applies exactly that impact or shows the new one.
const structureImpact = ref<StructureImpact | null>(null);
const structureImpactOpen = ref(false);
let lastIntent: 'save' | 'prepare' = 'prepare';

function confirmStructureImpact(fingerprint: string): void {
    submit(lastIntent, fingerprint);
}

function submit(intent: 'save' | 'prepare', impactFingerprint: string | null = null): void {
    // The buttons are disabled meanwhile (saveBlockers); this covers Enter in a field.
    if (importNotesStatus.value === 'loading') {
        return;
    }

    lastIntent = intent;

    structureAttempted.value = true;
    form.submission_intent = intent;
    submitting = true;
    awaitingInitial = false;
    initialChanged = false;
    submittedSnapshot = currentSnapshot();
    form.transform((data) => ({
        ...data,
        impact_fingerprint: impactFingerprint,
        quick: creationMode.value === 'quick',
        // Só quando a estrutura veio de um elemento partilhado por um colega.
        ...(importedShareUlid.value !== null && !props.initial ? { shared_source: importedShareUlid.value } : {}),
        // An empty label means the group was never named — it stays the
        // implicit group, which the server records as NULL.
        groups: data.groups.map((group) => ({
            ...group,
            label: group.label.trim() === '' ? null : group.label.trim(),
        })),
        // The note key is ALWAYS sent (empty string = clear it): the field shows the
        // stored value, so saving the form never erases a comment unseen.
        items: data.items.map((rawItem) => {
            const item = { ...rawItem, criterion_note: rawItem.criterion_note ?? '' };

            if (item.domains.length === 0) {
                return { ...item, domains: [] };
            }

            const total = item.domains.reduce((sum, allocation) => sum + (Number(allocation.points) || 0), 0);

            return {
                ...item,
                domains: item.domains.map((allocation, index) => {
                    if (total <= 0) {
                        return { domain_id: allocation.domain_id, allocation_percent: 0 };
                    }

                    if (index === item.domains.length - 1) {
                        const othersPercent = item.domains
                            .slice(0, -1)
                            .reduce((sum, other) => sum + ((Number(other.points) || 0) / total) * 100, 0);

                        return { domain_id: allocation.domain_id, allocation_percent: Math.max(0, 100 - othersPercent) };
                    }

                    return {
                        domain_id: allocation.domain_id,
                        allocation_percent: ((Number(allocation.points) || 0) / total) * 100,
                    };
                }),
            };
        }),
    })).submit(props.method, props.submitUrl, {
        preserveScroll: true,
        onSuccess: () => {
            structureImpact.value = null;
            structureImpactOpen.value = false;
            onSaveAccepted();
        },
        onError: () => {
            const impact = (page.flash as { structureImpact?: StructureImpact } | undefined)?.structureImpact;

            if (impact) {
                // Nothing was saved: show who and what changes before saving.
                structureImpact.value = impact;
                structureImpactOpen.value = true;

                return;
            }

            structureImpact.value = null;
            structureImpactOpen.value = false;
            // Nothing is thrown away: the teacher keeps what was typed, and is
            // taken to the reason — the buttons live at the bottom of a long form.
            void revealErrors();
        },
        onFinish: () => {
            submitting = false;
        },
    });
}
</script>

<template>
    <form class="space-y-8" @submit.prevent="submit('prepare')">
        <ProfileRequirementResolver
            v-if="missingProfile && profileRequirement"
            :requirement="profileRequirement"
            consequence="não há domínios para escolher nem grelha para preparar"
            :return-label="`Voltar a criar o elemento de avaliação de ${schoolClass.label}`"
            preserves-input
            :stash="stashDraft"
            :confirm-leave="confirmLeaveForProfile"
            @leave-started="onLeaveStarted"
            @leave-ended="onLeaveEnded"
        />

        <p
            v-if="profileJustResolved"
            role="status"
            data-test="profile-resolved-notice"
            class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900 dark:border-emerald-900/40 dark:bg-emerald-950/20 dark:text-emerald-100"
        >
            {{ schoolClass.label }} já tem perfil de avaliação. Escolha os domínios abaixo — o que escreveu continua aqui.
        </p>

        <div
            v-if="restoredDraft"
            role="status"
            data-test="restored-draft-notice"
            class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-sm"
        >
            <span>Voltámos ao elemento de avaliação: recuperámos o que tinha escrito. Ainda não está guardado.</span>
            <button type="button" class="font-medium text-primary underline-offset-4 hover:underline" @click="discardRestoredDraft">
                Descartar e começar de novo
            </button>
        </div>

        <div
            v-else-if="offeredDraft"
            role="status"
            data-test="offered-draft-notice"
            class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-sm"
        >
            <span>{{ offeredDraftTime ? `Há um texto por guardar de ${offeredDraftTime}.` : 'Há um texto por guardar neste separador.' }}</span>
            <span class="flex items-center gap-3">
                <button
                    type="button"
                    data-test="offered-draft-recover"
                    class="min-h-6 font-medium text-primary underline-offset-4 hover:underline"
                    @click="recoverOfferedDraft"
                >
                    Recuperar
                </button>
                <button
                    type="button"
                    data-test="offered-draft-discard"
                    class="min-h-6 font-medium text-muted-foreground underline-offset-4 hover:underline"
                    @click="discardOfferedDraft"
                >
                    Descartar
                </button>
            </span>
        </div>

        <div v-if="!initial" class="grid grid-cols-2 rounded-lg border border-border bg-muted/30 p-1" aria-label="Modo de criação">
            <Button
                type="button"
                :variant="creationMode === 'quick' ? 'secondary' : 'ghost'"
                :disabled="!canUseQuickMode"
                class="min-h-10"
                :title="canUseQuickMode ? undefined : 'A configuração avançada já contém dados que ficariam ocultos.'"
                @click="showQuickMode"
            >
                Criação simples
            </Button>
            <Button
                type="button"
                :variant="creationMode === 'detailed' ? 'secondary' : 'ghost'"
                class="min-h-10"
                @click="showDetailedMode"
            >
                Criação avançada
            </Button>
        </div>

        <section v-if="creationMode === 'quick'" class="space-y-5">
            <!-- Na edição de um elemento já preparado (ou em correção, ou concluído) não há nada a
                 «criar» nem a «preparar mais tarde»: o texto diz o que a página faz. -->
            <p v-if="alreadyPrepared" class="text-sm text-muted-foreground" data-test="quick-intro">
                Altere os dados do elemento de avaliação.
            </p>
            <p v-else class="text-sm text-muted-foreground" data-test="quick-intro">
                Crie o elemento com os dados essenciais. O Lapispro prepara automaticamente a estrutura base.
            </p>

            <div class="rounded-lg border border-border bg-muted/20 px-3 py-2.5">
                <p class="text-xs font-medium text-muted-foreground">Turma</p>
                <p class="text-sm font-semibold">{{ schoolClass.label }}</p>
            </div>

            <InstrumentImportBox
                v-if="(importableInstruments && importableInstruments.length) || (sharedInstruments && sharedInstruments.length)"
                v-model="selectedImportUlid"
                :instruments="importableInstruments ?? []"
                :shared="sharedInstruments ?? []"
                :note="importBoxNote"
                @import="applyImportedTemplate"
            />

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2 sm:col-span-2">
                    <Label for="quick-title">Designação</Label>
                    <Input id="quick-title" v-model="form.title" placeholder="Ex.: Ficha de compreensão leitora" />
                    <InputError :message="form.errors.title" />
                </div>
                <div class="grid gap-2">
                    <Label for="quick-instrument-type">Tipo de Elemento de Avaliação</Label>
                    <select
                        id="quick-instrument-type"
                        v-model.number="form.instrument_type_id"
                        class="h-10 rounded-md border border-input bg-transparent px-3 text-sm"
                        @change="onQuickTypeChange"
                    >
                        <option :value="null" disabled>Escolher…</option>
                        <option v-for="type in types" :key="type.id" :value="type.id">{{ type.label }}</option>
                        <option :value="OTHER_TYPE_ID">Outro…</option>
                    </select>
                    <InputError :message="form.errors.instrument_type_id" />
                    <Input
                        v-if="form.instrument_type_id === OTHER_TYPE_ID"
                        v-model="form.custom_instrument_type_name"
                        placeholder="Designação do tipo"
                    />
                    <InputError :message="form.errors.custom_instrument_type_name" />
                    <p v-if="form.instrument_type_id !== null" class="text-xs text-muted-foreground">
                        A finalidade sugerida pelo tipo é aplicada. Pode alterá-la na criação avançada.
                    </p>
                </div>
                <div class="grid gap-2">
                    <Label for="quick-applied-on">Data</Label>
                    <Input id="quick-applied-on" v-model="form.applied_on" type="date" />
                    <InputError :message="form.errors.applied_on" />
                </div>
                <div class="grid gap-2">
                    <Label for="quick-period">Período</Label>
                    <select
                        id="quick-period"
                        v-model.number="form.academic_period_id"
                        class="h-10 rounded-md border border-input bg-transparent px-3 text-sm"
                        :aria-describedby="periodHint ? 'quick-period-hint' : undefined"
                        @change="periodChosen = true"
                    >
                        <option :value="null" disabled>Escolher…</option>
                        <option v-for="period in periods" :key="period.id" :value="period.id">{{ period.label }}</option>
                    </select>
                    <p v-if="periodHint" id="quick-period-hint" data-testid="period-hint" role="status" class="text-xs" :class="periodHint.warning ? 'text-foreground' : 'text-muted-foreground'">
                        {{ periodHint.text }}
                    </p>
                    <InputError :message="form.errors.academic_period_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="quick-total-points">Cotação total</Label>
                    <Input
                        id="quick-total-points"
                        :model-value="form.total_points ?? ''"
                        type="number"
                        min="0"
                        step="0.25"
                        @update:model-value="form.total_points = $event === '' ? null : Number($event)"
                    />
                    <InputError :message="form.errors.total_points" />
                    <p class="text-xs text-muted-foreground">
                        Ao alterar a estrutura, a cotação é redistribuída e fica sempre visível em cada questão.
                    </p>
                </div>
            </div>

            <slot name="adaptations" :date="form.applied_on" />

            <div class="space-y-3">
                <div>
                    <h2 class="text-sm font-semibold">Domínios avaliados</h2>
                    <p class="text-sm text-muted-foreground">
                        Escolha um ou vários domínios. Cada domínio começa com uma questão.
                    </p>
                </div>
                <div v-if="domains.length" class="flex flex-wrap gap-3">
                    <label
                        v-for="domain in domains"
                        :key="domain.id"
                        class="flex min-h-10 items-center gap-2 rounded-md border border-border px-3 text-sm"
                        :title="domainHint(domain)"
                    >
                        <input
                            v-model="selectedDomainIds"
                            type="checkbox"
                            :value="domain.id"
                            class="size-4"
                            :disabled="!canToggleDomain(domain)"
                            @click="onDomainClick(domain.id, $event)"
                            @change="structureAttempted = true"
                        />
                        {{ domain.label }}
                    </label>
                </div>
                <p v-else class="text-xs text-muted-foreground">
                    {{ missingProfile ? 'Os domínios aparecem aqui quando a turma tiver perfil de avaliação — veja o passo no início do formulário.' : 'A turma não tem perfil de avaliação, por isso não há domínios para escolher.' }}
                </p>
            </div>

            <div v-if="selectedDomainIds.length" class="space-y-4">
                <InputError :message="form.errors.items" />
                <section
                    v-for="domainId in selectedDomainIds"
                    :key="domainId"
                    class="space-y-3 rounded-lg border border-border bg-muted/20 p-3"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-sm font-semibold">{{ domains.find((domain) => domain.id === domainId)?.label }}</h3>
                            <p class="text-xs text-muted-foreground">
                                {{ quickItemsByDomain.get(domainId)?.length ?? 0 }}
                                {{ (quickItemsByDomain.get(domainId)?.length ?? 0) === 1 ? 'questão' : 'questões' }}
                            </p>
                        </div>
                        <div class="flex items-center gap-2">
                            <Button type="button" variant="outline" size="sm" @click="removeQuickQuestion(domainId)">
                                {{ (quickItemsByDomain.get(domainId)?.length ?? 0) === 1 ? 'Remover domínio' : '− Questão' }}
                            </Button>
                            <Button v-if="!isRemovedDomain(domainId)" type="button" variant="outline" size="sm" @click="addQuickQuestion(domainId)">
                                <Plus class="size-4" /> Questão
                            </Button>
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <div
                            v-for="item in quickItemsByDomain.get(domainId) ?? []"
                            :key="item.ulid ?? item.code"
                            class="rounded-md border border-border bg-background p-3"
                        >
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="w-10 text-sm font-semibold">{{ item.code }}</span>
                                <div class="flex items-center gap-2">
                                    <Input
                                        :model-value="item.points_possible ?? ''"
                                        type="number"
                                        min="0"
                                        step="0.25"
                                        class="h-9 w-24"
                                        @update:model-value="updateItemPoints(item, Number($event))"
                                    />
                                    <span class="text-xs text-muted-foreground">pontos</span>
                                </div>
                                <span class="min-w-0 flex-1 text-xs text-muted-foreground">
                                    {{ domains.find((domain) => domain.id === homeDomainId(item))?.label }}
                                </span>
                                <Button type="button" variant="ghost" size="sm" @click="toggleQuickAllocations(item)">
                                    {{ expandedQuickAllocations.has(item) ? 'Fechar domínios' : 'Editar domínios' }}
                                </Button>
                            </div>
                            <Input
                                v-model="item.label"
                                class="mt-2 h-9"
                                maxlength="500"
                                placeholder="Conteúdo ou aprendizagem (opcional)"
                                :aria-label="`Conteúdo avaliado em ${item.code}`"
                                :list="contentSuggestionListId"
                            />
                            <Textarea
                                v-model="item.criterion_note"
                                class="mt-2 min-h-0 text-sm"
                                rows="2"
                                maxlength="10000"
                                placeholder="Critérios de correção (opcional). Indique os critérios de atribuição da pontuação, respostas aceitáveis, níveis de desempenho ou outras orientações de correção."
                                :aria-label="`Critérios de correção de ${item.code}`"
                                data-testid="item-criterion-note"
                            />
                            <InstrumentDomainAllocations
                                v-if="expandedQuickAllocations.has(item)"
                                :item="item"
                                :domains="domains"
                                :selected-domain-ids="selectedDomainIds"
                                mode="percent"
                            />
                            <InputError
                                v-for="message in itemErrors(form.items.indexOf(item))"
                                :key="message"
                                :message="message"
                            />
                        </div>
                    </div>
                </section>
            </div>

            <section v-if="selectedDomainIds.length" class="space-y-2 rounded-lg border border-border p-3">
                <h2 class="text-sm font-semibold">Pesos derivados dos domínios</h2>
                <ul class="space-y-1 text-sm">
                    <li v-for="domainId in selectedDomainIds" :key="domainId" class="flex items-center justify-between gap-3">
                        <span>{{ domains.find((domain) => domain.id === domainId)?.label }}</span>
                        <span class="font-medium tabular-nums">
                            {{ Math.round((domainTotals.get(domainId) ?? 0) * 10000) / 10000 }} pontos
                            → {{ Number(form.total_points) > 0 ? Math.round(((domainTotals.get(domainId) ?? 0) / Number(form.total_points)) * 10000) / 100 : 0 }}%
                        </span>
                    </li>
                </ul>
            </section>

            <div
                class="flex items-center justify-between rounded-lg border px-4 py-2.5 text-sm"
                :class="totalMatches ? 'border-emerald-300 bg-emerald-50 text-emerald-900' : 'border-amber-300 bg-amber-50 text-amber-900'"
            >
                <span class="font-medium">Soma das cotações</span>
                <span class="font-semibold tabular-nums">{{ itemsTotal }} / {{ form.total_points }} {{ totalMatches ? '✓' : '' }}</span>
            </div>

            <p v-if="!quickStructureValid && domains.length === 0" class="rounded-md border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground">
                «Preparar grelha de correção» fica disponível quando a turma tiver perfil de avaliação, porque os domínios vêm dele. Guardar e continuar depois continua possível.
            </p>
            <p
                v-else-if="!quickStructureValid && structureAttempted"
                role="alert"
                data-test="quick-structure-error"
                class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200"
            >
                Selecione pelo menos um domínio e confirme que as cotações e distribuições somam os respetivos totais.
            </p>
            <p v-else-if="!quickStructureValid" data-test="quick-structure-hint" class="rounded-md border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground">
                Para preparar a grelha de correção, escolha pelo menos um domínio e confirme que as cotações e distribuições somam os respetivos totais.
            </p>

            <p v-if="!alreadyPrepared" class="rounded-md bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                Pode guardar a preparação e continuar mais tarde, ou preparar a grelha quando estiver completa.
            </p>

            <button type="button" class="flex items-center gap-1 text-sm text-muted-foreground" @click="showDetailedMode">
                Precisa de grupos personalizados, bónus ou estruturas especiais?
                <span class="inline-flex items-center gap-0.5 font-medium text-primary underline-offset-4 hover:underline">
                    Usar criação avançada
                    <ChevronRight class="size-3.5" />
                </span>
            </button>
        </section>

        <InstrumentImportBox
            v-if="creationMode === 'detailed' && ((importableInstruments && importableInstruments.length) || (sharedInstruments && sharedInstruments.length))"
            v-model="selectedImportUlid"
            :instruments="importableInstruments ?? []"
            :shared="sharedInstruments ?? []"
            :note="importBoxNote"
            @import="applyImportedTemplate"
        />

        <section v-if="creationMode === 'detailed'" class="grid gap-4 sm:grid-cols-2">
            <div class="grid gap-2 sm:col-span-2">
                <Label for="title">Designação</Label>
                <Input
                    id="title"
                    v-model="form.title"
                    placeholder="Ex.: Teste de compreensão leitora"
                />
                <InputError :message="form.errors.title" />
            </div>
            <div class="grid gap-2">
                <Label for="instrument_type_id">Tipo</Label>
                <select
                    id="instrument_type_id"
                    v-model.number="form.instrument_type_id"
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                >
                    <option :value="null" disabled>Escolher…</option>
                    <option
                        v-for="type in types"
                        :key="type.id"
                        :value="type.id"
                    >
                        {{ type.label }}
                    </option>
                    <option :value="OTHER_TYPE_ID">Outro…</option>
                </select>
                <InputError :message="form.errors.instrument_type_id" />
                <Input
                    v-if="form.instrument_type_id === OTHER_TYPE_ID"
                    v-model="form.custom_instrument_type_name"
                    placeholder="Designação do tipo"
                />
                <InputError :message="form.errors.custom_instrument_type_name" />
            </div>
            <div class="grid gap-2">
                <Label for="academic_period_id">Período</Label>
                <select
                    id="academic_period_id"
                    v-model.number="form.academic_period_id"
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                    :aria-describedby="periodHint ? 'period-hint' : undefined"
                    @change="periodChosen = true"
                >
                    <option :value="null" disabled>Escolher…</option>
                    <option
                        v-for="period in periods"
                        :key="period.id"
                        :value="period.id"
                    >
                        {{ period.label }}
                    </option>
                </select>
                <p v-if="periodHint" id="period-hint" data-testid="period-hint" role="status" class="text-xs" :class="periodHint.warning ? 'text-foreground' : 'text-muted-foreground'">
                    {{ periodHint.text }}
                </p>
                <InputError :message="form.errors.academic_period_id" />
            </div>
            <div class="grid gap-2">
                <Label for="purpose">Finalidade</Label>
                <select
                    id="purpose"
                    v-model="form.purpose"
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                >
                    <option value="diagnostic">Diagnóstica</option>
                    <option value="formative">Formativa</option>
                    <option value="summative">Sumativa</option>
                    <option value="other">Outra</option>
                </select>
                <InputError :message="form.errors.purpose" />
            </div>
            <div class="grid gap-2">
                <Label for="applied_on">Data</Label>
                <Input id="applied_on" v-model="form.applied_on" type="date" />
                <InputError :message="form.errors.applied_on" />
            </div>
            <div class="grid gap-2">
                <Label for="total_points">Cotação total</Label>
                <Input
                    id="total_points"
                    :model-value="form.total_points ?? ''"
                    type="number"
                    min="0"
                    step="1"
                    @update:model-value="form.total_points = $event === '' ? null : Number($event)"
                />
                <InputError :message="form.errors.total_points" />
            </div>
            <label
                v-if="form.purpose !== 'diagnostic'"
                class="flex items-center gap-2 text-sm sm:col-span-2"
            >
                <input
                    v-model="form.counts_toward_classification"
                    type="checkbox"
                    class="size-4"
                />
                Conta para a classificação
            </label>
            <p v-else class="text-sm text-muted-foreground sm:col-span-2">
                Os instrumentos de avaliação diagnóstica não contribuem para as médias classificativas.
            </p>
            <label class="flex items-center gap-2 text-sm sm:col-span-2">
                <input
                    v-model="form.allow_bonus"
                    type="checkbox"
                    class="size-4"
                />
                Permitir cotações de bónus acima do total
            </label>
        </section>

        <slot v-if="creationMode === 'detailed'" name="adaptations" :date="form.applied_on" />

        <section v-if="creationMode === 'detailed'" class="space-y-3">
            <div>
                <h2 class="text-sm font-semibold">Domínios avaliados</h2>
                <p class="text-sm text-muted-foreground">
                    Primeiro escolhem-se os domínios que este elemento de avaliação avalia; depois criam-se as questões dentro de cada um.
                </p>
            </div>
            <div v-if="domains.length" class="flex flex-wrap gap-4">
                <label
                    v-for="domain in domains"
                    :key="domain.id"
                    class="flex items-center gap-2 text-sm"
                    :title="domainHint(domain)"
                >
                    <input
                        v-model="selectedDomainIds"
                        type="checkbox"
                        :value="domain.id"
                        class="size-4"
                        :disabled="!canToggleDomain(domain)"
                    />
                    {{ domain.label }}
                </label>
            </div>
            <p v-else class="text-xs text-muted-foreground">
                {{ missingProfile ? 'Os domínios aparecem aqui quando a turma tiver perfil de avaliação — veja o passo no início do formulário.' : 'A turma não tem perfil de avaliação, por isso não há domínios para escolher.' }}
            </p>
        </section>

        <!--
            One section per group. A simple instrument has a single unnamed
            group, whose header is hidden entirely — the teacher sees just
            "Questões" and never learns that a group exists. Sections only
            appear once they organise the instrument themselves.
        -->
        <template v-if="creationMode === 'detailed'">
        <section
            v-for="(group, groupIndex) in form.groups"
            :key="group.ulid ?? `group-${groupIndex}`"
            class="space-y-3"
            :class="
                groupsVisible
                    ? 'rounded-lg border border-border bg-muted/20 p-3'
                    : undefined
            "
        >
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div v-if="groupsVisible" class="grid min-w-48 flex-1 gap-1.5">
                    <Label :for="`group-label-${groupIndex}`" class="text-xs"
                        >Nome do grupo/secção</Label
                    >
                    <Input
                        :id="`group-label-${groupIndex}`"
                        v-model="group.label"
                        placeholder="Ex.: Oralidade"
                        :aria-invalid="unnamedVisibleGroups.has(groupIndex)"
                        :class="
                            unnamedVisibleGroups.has(groupIndex)
                                ? 'border-destructive'
                                : undefined
                        "
                    />
                    <p
                        v-if="unnamedVisibleGroups.has(groupIndex)"
                        class="text-xs text-destructive"
                    >
                        Dê um nome a este grupo.
                    </p>
                </div>
                <h2 v-else class="text-sm font-semibold">Questões</h2>

                <div class="flex flex-wrap items-center gap-2">
                    <span
                        v-if="groupsVisible"
                        class="text-xs text-muted-foreground tabular-nums"
                    >
                        {{ groupTotals.get(groupIndex) ?? 0 }} pontos
                    </span>
                    <template v-if="groupsVisible && form.groups.length > 1">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :disabled="groupIndex === 0"
                            :aria-label="`Mover o grupo ${groupLabelFor(groupIndex)} para cima`"
                            title="Mover para cima"
                            @click="moveGroup(groupIndex, -1)"
                        >
                            <ArrowUp class="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :disabled="groupIndex === form.groups.length - 1"
                            :aria-label="`Mover o grupo ${groupLabelFor(groupIndex)} para baixo`"
                            title="Mover para baixo"
                            @click="moveGroup(groupIndex, 1)"
                        >
                            <ArrowDown class="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :disabled="!canRemoveGroup(groupIndex)"
                            :aria-label="`Remover o grupo ${groupLabelFor(groupIndex)}`"
                            :title="
                                canRemoveGroup(groupIndex)
                                    ? 'Remover grupo'
                                    : 'Este grupo contém questões. É preciso mover ou eliminar as questões antes de remover o grupo.'
                            "
                            @click="removeGroup(groupIndex)"
                        >
                            <Trash2 class="size-4" />
                        </Button>
                    </template>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :aria-label="
                            groupsVisible
                                ? `Adicionar questão ao grupo ${groupLabelFor(groupIndex)}`
                                : 'Adicionar questão'
                        "
                        @click="addItem(groupIndex)"
                    >
                        <Plus class="size-4" /> Adicionar questão
                    </Button>
                </div>
            </div>

            <InputError
                v-for="message in groupErrors(groupIndex)"
                :key="message"
                :message="message"
            />

            <InputError v-if="groupIndex === 0" :message="form.errors.items" />

            <div
                v-for="{ item, index } in itemsByGroup.get(groupIndex) ?? []"
                :key="item.ulid ?? `item-${index}`"
                class="space-y-3 rounded-lg border border-border bg-background p-3"
            >
                <div
                    class="grid items-end gap-3 sm:grid-cols-[6rem_1fr_7rem_auto]"
                >
                    <div class="grid gap-1.5">
                        <Label class="text-xs">Código</Label>
                        <Input
                            v-model="item.code"
                            placeholder="Ex.: Q1"
                            maxlength="16"
                            :aria-invalid="duplicateCodeIndexes.has(index) || codeProblems.has(index)"
                            :class="
                                duplicateCodeIndexes.has(index) || codeProblems.has(index)
                                    ? 'border-destructive'
                                    : undefined
                            "
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <Label class="text-xs">Conteúdo ou aprendizagem (opcional)</Label>
                        <Input
                            v-model="item.label"
                            maxlength="500"
                            placeholder="Ex.: Compreensão do texto"
                            :aria-label="`Conteúdo avaliado em ${item.code}`"
                            :list="contentSuggestionListId"
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <Label class="text-xs">Cotação</Label>
                        <Input
                            :model-value="item.points_possible ?? ''"
                            type="number"
                            min="0"
                            step="0.25"
                            @update:model-value="item.points_possible = $event === '' ? null : Number($event)"
                        />
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :disabled="form.items.length <= 1 || item.has_scores"
                        :aria-label="`Remover a questão ${item.code}`"
                        :title="
                            item.has_scores
                                ? 'Já tem notas lançadas — limpe as notas primeiro para poder remover.'
                                : 'Remover questão'
                        "
                        @click="removeItem(index)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>

                <p
                    v-if="codeProblems.has(index)"
                    class="text-xs text-destructive"
                    data-testid="item-code-problem"
                >
                    {{ codeProblems.get(index) }}
                </p>

                <p
                    v-if="duplicateCodeIndexes.has(index)"
                    class="text-xs text-destructive"
                >
                    Já existe uma questão com este código neste grupo.
                </p>

                <Textarea
                    v-model="item.criterion_note"
                    class="min-h-0 text-sm"
                    rows="2"
                    maxlength="10000"
                    placeholder="Critérios de correção (opcional). Indique os critérios de atribuição da pontuação, respostas aceitáveis, níveis de desempenho ou outras orientações de correção."
                    :aria-label="`Critérios de correção de ${item.code}`"
                    data-testid="item-criterion-note"
                />

                <div
                    v-if="groupsVisible && form.groups.length > 1"
                    class="flex flex-wrap items-center gap-2"
                >
                    <Label :for="`move-${index}`" class="text-xs"
                        >Mover para</Label
                    >
                    <select
                        :id="`move-${index}`"
                        class="h-8 rounded-md border border-border bg-background px-2 text-xs"
                        :value="item.group_index"
                        @change="
                            moveItemToGroup(
                                index,
                                Number(
                                    ($event.target as HTMLSelectElement).value,
                                ),
                            )
                        "
                    >
                        <option
                            v-for="(target, targetIndex) in form.groups"
                            :key="targetIndex"
                            :value="targetIndex"
                        >
                            {{ groupLabelFor(targetIndex) }}
                        </option>
                    </select>
                    <span
                        v-if="moveError && moveError.index === index"
                        class="text-xs text-destructive"
                        >{{ moveError.message }}</span
                    >
                </div>

                <InstrumentDomainAllocations
                    :item="item"
                    :domains="domains"
                    :selected-domain-ids="selectedDomainIds"
                />

                <InputError
                    v-for="message in itemErrors(index)"
                    :key="message"
                    :message="message"
                />
            </div>
        </section>
        </template>

        <div v-if="creationMode === 'detailed'" class="flex flex-wrap gap-2">
            <Button
                v-if="!groupsVisible"
                type="button"
                variant="outline"
                size="sm"
                @click="enableGroups"
            >
                Organizar por grupos/secções
            </Button>
            <Button
                v-else
                type="button"
                variant="outline"
                size="sm"
                @click="addGroup"
            >
                <Plus class="size-4" /> Adicionar grupo/secção
            </Button>
        </div>

        <section
            v-if="creationMode === 'detailed' && selectedDomainIds.length"
            class="space-y-2 rounded-lg border border-border p-3"
        >
            <h2 class="text-sm font-semibold">Resumo por domínio</h2>
            <p class="text-xs text-muted-foreground">
                Uma questão com mais do que um domínio contribui aqui só com a parte da cotação atribuída a cada um.
            </p>
            <ul class="space-y-1 text-sm">
                <li
                    v-for="domainId in selectedDomainIds"
                    :key="domainId"
                    class="flex items-center justify-between"
                >
                    <span>{{ domains.find((domain) => domain.id === domainId)?.label }}</span>
                    <span class="font-medium tabular-nums">{{ domainTotals.get(domainId) ?? 0 }} pts</span>
                </li>
            </ul>
        </section>

        <div
            v-if="creationMode === 'detailed'"
            class="flex items-center justify-between rounded-lg border px-4 py-2.5 text-sm"
            :class="
                totalMatches
                    ? 'border-emerald-300 bg-emerald-50 text-emerald-900'
                    : 'border-amber-300 bg-amber-50 text-amber-900'
            "
        >
            <span class="font-medium">Soma das cotações</span>
            <span class="font-semibold tabular-nums">
                {{ itemsTotal
                }}{{ form.total_points ? ` / ${form.total_points}` : '' }}
                {{ totalMatches ? '✓' : '' }}
            </span>
        </div>

        <p
            v-if="creationMode === 'detailed' && !canSubmit"
            class="rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
        >
            <template v-if="duplicateCodeIndexes.size > 0">
                Há questões com o mesmo código dentro de um grupo.
            </template>
            <template v-else>
                Há grupos por nomear.
            </template>
        </p>

        <div
            v-if="hasFormErrors"
            ref="errorSummary"
            tabindex="-1"
            role="alert"
            data-testid="form-error-summary"
            class="space-y-1.5 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive focus:outline-none"
        >
            <p v-if="errorMap.items" class="font-medium">{{ errorMap.items }}</p>
            <template v-if="detailedErrors.length">
                <p class="font-medium">
                    {{ detailedErrors.length === 1 ? 'Há 1 campo por corrigir:' : `Há ${detailedErrors.length} campos por corrigir:` }}
                </p>
                <ul class="list-disc space-y-0.5 pl-5">
                    <li v-for="entry in detailedErrors" :key="entry.key">{{ entry.where }}: {{ entry.message }}</li>
                </ul>
            </template>
        </div>

        <div
            v-if="saveBlockers.length || prepareBlockers.length"
            role="status"
            data-testid="prepare-blockers"
            class="space-y-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"
        >
            <div v-if="saveBlockers.length" data-testid="save-blockers" class="space-y-1">
                <p class="font-medium">Não é possível guardar nem preparar a grelha:</p>
                <ul class="list-disc space-y-0.5 pl-5">
                    <li v-for="reason in saveBlockers" :key="reason">{{ reason }}</li>
                </ul>
            </div>
            <div v-if="prepareBlockers.length" class="space-y-1">
                <p class="font-medium">
                    {{
                        alreadyPrepared
                            ? (saveBlockers.length ? 'E ainda:' : 'Não é possível guardar as alterações:')
                            : (saveBlockers.length ? 'E, para preparar a grelha:' : 'Ainda não é possível preparar a grelha (guardar continua possível):')
                    }}
                </p>
                <ul class="list-disc space-y-0.5 pl-5">
                    <li v-for="reason in prepareBlockers" :key="reason">{{ reason }}</li>
                </ul>
            </div>
        </div>

        <div
            v-if="structureImpact && !structureImpactOpen"
            role="status"
            data-testid="structure-impact-pending"
            class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"
        >
            As alterações ainda não foram guardadas: mudam resultados já lançados.
            <button type="button" class="font-medium underline" @click="structureImpactOpen = true">Ver o que muda</button>
        </div>

        <StructureImpactDialog
            v-model:open="structureImpactOpen"
            :impact="structureImpact"
            :processing="form.processing"
            @confirm="confirmStructureImpact"
        />

        <div class="flex flex-wrap justify-end gap-2">
            <Button
                type="button"
                variant="outline"
                :disabled="form.processing || saveBlockers.length > 0 || structureBlocksSave"
                @click="submit('save')"
            >
                {{ method === 'post' ? 'Guardar e continuar depois' : 'Guardar alterações' }}
            </Button>
            <Button
                type="submit"
                :disabled="form.processing || !canSubmit || !quickStructureValid || saveBlockers.length > 0 || prepareBlockers.length > 0"
            >
                Preparar grelha de correção
            </Button>
        </div>

        <Dialog v-model:open="confirmRecoverOpen">
            <DialogContent v-if="confirmRecoverMode === 'leave'">
                <DialogHeader>
                    <DialogTitle>Substituir o texto por guardar?</DialogTitle>
                    <DialogDescription data-test="offered-draft-leave-message">
                        {{ offeredDraftTime ? `Já existe um texto por guardar de ${offeredDraftTime}.` : 'Já existe um texto por guardar neste separador.' }}
                        Guardar o que escreveu agora substitui-o.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button type="button" variant="outline" class="min-h-11 sm:min-h-9" data-test="offered-draft-leave-recover" @click="applyOfferedDraft">
                        Recuperar o anterior
                    </Button>
                    <Button type="button" class="min-h-11 sm:min-h-9" data-test="offered-draft-leave-replace" @click="replaceOfferedAndLeave">
                        Substituir e continuar
                    </Button>
                </DialogFooter>
            </DialogContent>
            <DialogContent v-else>
                <DialogHeader>
                    <DialogTitle>Recuperar o texto por guardar?</DialogTitle>
                    <DialogDescription>
                        Recuperar substitui o que escreveu agora. Continuar?
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button type="button" variant="outline" class="min-h-11 sm:min-h-9" data-test="offered-draft-keep" @click="confirmRecoverOpen = false">
                        Manter o que escrevi
                    </Button>
                    <Button type="button" class="min-h-11 sm:min-h-9" data-test="offered-draft-replace" @click="applyOfferedDraft">
                        Recuperar e substituir
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <datalist v-if="contentSuggestionListId" :id="contentSuggestionListId" data-testid="instrument-content-suggestions">
            <option v-for="suggestion in contentSuggestions" :key="suggestion" :value="suggestion" />
        </datalist>
    </form>
</template>

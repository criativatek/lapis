<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

/**
 * «Aplicar a várias questões…»: escreve-se o conteúdo uma vez e escolhem-se as perguntas por intervalo,
 * por grupo inteiro ou uma a uma. Não grava nada: devolve (ids, conteúdo) a quem o abriu, que faz um só PUT.
 * Por omissão só preenche as perguntas vazias — nunca apaga o que o professor escreveu sem querer.
 */
export type BulkQuestion = { id: number; code: string; groupIndex: number; content: string };
export type BulkGroup = { index: number; label: string };

const props = defineProps<{
    open: boolean;
    questions: BulkQuestion[];
    groups: BulkGroup[];
    suggestions: string[];
    busy?: boolean;
}>();

const emit = defineEmits<{
    'update:open': [value: boolean];
    apply: [payload: { ids: number[]; content: string }];
}>();

type Mode = 'range' | 'group' | 'pick';

const content = ref('');
const mode = ref<Mode>('range');
const rangeFrom = ref<number | null>(null);
const rangeTo = ref<number | null>(null);
const groupIndex = ref<number | null>(null);
const picked = ref<number[]>([]);
const onlyEmpty = ref(true);

const hasGroups = computed(() => props.groups.length > 1);

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        content.value = '';
        mode.value = 'range';
        rangeFrom.value = props.questions[0]?.id ?? null;
        rangeTo.value = props.questions[props.questions.length - 1]?.id ?? null;
        groupIndex.value = props.groups[0]?.index ?? null;
        picked.value = [];
        onlyEmpty.value = true;
    },
    { immediate: true },
);

const selected = computed<BulkQuestion[]>(() => {
    if (mode.value === 'group') {
        return props.questions.filter((question) => question.groupIndex === groupIndex.value);
    }

    if (mode.value === 'pick') {
        return props.questions.filter((question) => picked.value.includes(question.id));
    }

    const from = props.questions.findIndex((question) => question.id === rangeFrom.value);
    const to = props.questions.findIndex((question) => question.id === rangeTo.value);

    if (from === -1 || to === -1) {
        return [];
    }

    return props.questions.slice(Math.min(from, to), Math.max(from, to) + 1);
});

const trimmed = computed(() => content.value.trim());

/** Perguntas com OUTRO conteúdo, que o novo substituiria. */
const withOther = computed(() => selected.value.filter((question) => question.content !== '' && question.content !== trimmed.value));

const targets = computed<BulkQuestion[]>(() =>
    selected.value.filter((question) => question.content !== trimmed.value && (!onlyEmpty.value || question.content === ''))
);

function describeCodes(list: BulkQuestion[]): string {
    if (list.length === 0) {
        return '';
    }

    const positions = list.map((question) => props.questions.findIndex((candidate) => candidate.id === question.id));
    const contiguous = positions.every((position, index) => index === 0 || position === positions[index - 1] + 1);

    if (list.length === 1) {
        return list[0].code;
    }

    if (contiguous && list.length > 2) {
        return `${list[0].code} a ${list[list.length - 1].code}`;
    }

    return list.length > 6 ? `${list.slice(0, 5).map((question) => question.code).join(', ')}… ${list[list.length - 1].code}` : list.map((question) => question.code).join(', ');
}

const preview = computed(() => {
    if (trimmed.value === '') {
        return 'Escreva o conteúdo a aplicar.';
    }

    if (selected.value.length === 0) {
        return 'Escolha pelo menos uma questão.';
    }

    const count = targets.value.length;

    if (count === 0) {
        return 'Nada a alterar: as questões escolhidas já têm este conteúdo ou mantêm o que tinham.';
    }

    const head = `Vai aplicar a ${count} ${count === 1 ? 'questão' : 'questões'} (${describeCodes(targets.value)}).`;

    if (onlyEmpty.value) {
        const kept = withOther.value.length;

        return kept > 0 ? `${head} ${kept} ${kept === 1 ? 'tem' : 'têm'} outro conteúdo e ${kept === 1 ? 'mantém-se' : 'mantêm-se'}.` : head;
    }

    const replaced = withOther.value.length;

    return replaced > 0 ? `${head} ${replaced} já ${replaced === 1 ? 'tem' : 'têm'} outro conteúdo e ${replaced === 1 ? 'será substituída' : 'serão substituídas'}.` : head;
});

const canApply = computed(() => !props.busy && trimmed.value !== '' && targets.value.length > 0);

function submit(): void {
    if (!canApply.value) {
        return;
    }

    emit('apply', { ids: targets.value.map((question) => question.id), content: trimmed.value });
}

const selectClass = 'h-8 rounded-md border border-input bg-transparent px-2 text-sm';
</script>

<template>
    <Dialog :open="open" @update:open="(value: boolean) => emit('update:open', value)">
        <DialogContent data-testid="content-bulk-dialog">
            <DialogHeader>
                <DialogTitle>Aplicar o conteúdo a várias questões</DialogTitle>
                <DialogDescription>Escreva o conteúdo uma vez e escolha as questões onde se aplica.</DialogDescription>
            </DialogHeader>

            <div class="space-y-4 text-sm">
                <div class="space-y-1">
                    <label for="content-bulk-text" class="font-medium">Conteúdo</label>
                    <input
                        id="content-bulk-text"
                        v-model="content"
                        type="text"
                        maxlength="500"
                        list="content-bulk-suggestions"
                        placeholder="Conteúdo…"
                        class="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                        data-testid="content-bulk-text"
                        @keydown.enter.prevent="submit"
                    >
                    <datalist v-if="suggestions.length > 0" id="content-bulk-suggestions" data-testid="content-bulk-suggestions">
                        <option v-for="suggestion in suggestions" :key="suggestion" :value="suggestion" />
                    </datalist>
                </div>

                <fieldset class="space-y-2">
                    <legend class="font-medium">Questões</legend>

                    <label class="flex items-center gap-2">
                        <input v-model="mode" type="radio" value="range" data-testid="content-bulk-mode-range">
                        Intervalo
                    </label>
                    <div v-if="mode === 'range'" class="ml-6 flex flex-wrap items-center gap-2">
                        <label for="content-bulk-from">da questão</label>
                        <select id="content-bulk-from" v-model="rangeFrom" :class="selectClass" data-testid="content-bulk-from">
                            <option v-for="question in questions" :key="question.id" :value="question.id">{{ question.code }}</option>
                        </select>
                        <label for="content-bulk-to">à questão</label>
                        <select id="content-bulk-to" v-model="rangeTo" :class="selectClass" data-testid="content-bulk-to">
                            <option v-for="question in questions" :key="question.id" :value="question.id">{{ question.code }}</option>
                        </select>
                    </div>

                    <template v-if="hasGroups">
                        <label class="flex items-center gap-2">
                            <input v-model="mode" type="radio" value="group" data-testid="content-bulk-mode-group">
                            Um grupo inteiro
                        </label>
                        <div v-if="mode === 'group'" class="ml-6">
                            <label for="content-bulk-group" class="sr-only">Grupo</label>
                            <select id="content-bulk-group" v-model="groupIndex" :class="selectClass" data-testid="content-bulk-group">
                                <option v-for="group in groups" :key="group.index" :value="group.index">{{ group.label }}</option>
                            </select>
                        </div>
                    </template>

                    <label class="flex items-center gap-2">
                        <input v-model="mode" type="radio" value="pick" data-testid="content-bulk-mode-pick">
                        Escolher uma a uma
                    </label>
                    <div v-if="mode === 'pick'" class="ml-6 flex flex-wrap gap-x-4 gap-y-1">
                        <label v-for="question in questions" :key="question.id" class="flex items-center gap-1.5">
                            <input v-model="picked" type="checkbox" :value="question.id" data-testid="content-bulk-pick">
                            {{ question.code }}
                        </label>
                    </div>
                </fieldset>

                <label class="flex items-center gap-2">
                    <input v-model="onlyEmpty" type="checkbox" data-testid="content-bulk-only-empty">
                    Só nas que estão vazias
                </label>

                <p class="text-muted-foreground" role="status" aria-live="polite" data-testid="content-bulk-preview">{{ preview }}</p>
            </div>

            <DialogFooter>
                <Button type="button" variant="outline" @click="emit('update:open', false)">Cancelar</Button>
                <Button type="button" :disabled="!canApply" data-testid="content-bulk-apply" @click="submit">Aplicar</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

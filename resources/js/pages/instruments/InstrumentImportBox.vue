<script setup lang="ts">
import { computed, useId } from 'vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type Candidate = {
    ulid: string;
    title: string;
    class_label: string;
    applied_on: string;
};

// Um elemento que um colega da escola partilhou: vem sem a turma dele, com a disciplina e quem partilhou.
type SharedCandidate = {
    share_ulid: string;
    title: string;
    shared_by_name: string;
    subject_label?: string | null;
    // De outro utilizador do Lapispro (fotografia do envio), noutra escola ou conta.
    share_kind?: 'account';
};

const props = withDefaults(
    defineProps<{
        instruments: Candidate[];
        shared?: SharedCandidate[];
        note?: string | null;
    }>(),
    { shared: () => [], note: null },
);

const selected = defineModel<string | null>({ default: null });

defineEmits<{ import: [] }>();

const selectId = useId();
const sharedCountId = useId();

/** O valor de uma opção partilhada no seletor: distingue-se das fontes próprias, que são a ulid do elemento. */
const SHARED_PREFIX = 'partilha:';

const sharedSelected = computed(
    () => selected.value?.startsWith(SHARED_PREFIX) ?? false,
);

// A partilha escolhida veio de outra conta: a ajuda diz que é a fotografia do envio.
const selectedAccountShare = computed(() => {
    if (!sharedSelected.value) {
        return null;
    }

    const ulid = selected.value?.slice(SHARED_PREFIX.length);
    const candidate = props.shared.find((item) => item.share_ulid === ulid);

    return candidate?.share_kind === 'account' ? candidate : null;
});
</script>

<template>
    <div
        class="flex flex-wrap items-end gap-3 rounded-lg border border-border p-3"
        data-testid="import-box"
    >
        <div class="grid w-full min-w-0 gap-1.5 sm:w-auto">
            <div class="flex flex-wrap items-baseline gap-x-2">
                <Label :for="selectId" class="text-xs"
                    >Importar de outro elemento de avaliação</Label
                >
                <span
                    v-if="props.shared.length > 0"
                    :id="sharedCountId"
                    class="text-xs font-medium text-blue-700 dark:text-blue-300"
                    data-testid="import-shared-count"
                    >{{
                        props.shared.length === 1
                            ? '1 elemento partilhado consigo'
                            : `${props.shared.length} elementos partilhados consigo`
                    }}</span
                >
            </div>
            <select
                :id="selectId"
                v-model="selected"
                :aria-describedby="
                    props.shared.length > 0 ? sharedCountId : undefined
                "
                class="h-11 w-full max-w-full rounded-md border border-input bg-transparent px-3 text-sm sm:h-9 dark:bg-input/30"
                data-testid="import-select"
            >
                <option :value="null">Nenhum</option>
                <template v-if="props.shared.length === 0">
                    <option
                        v-for="instrument in instruments"
                        :key="instrument.ulid"
                        :value="instrument.ulid"
                    >
                        {{ instrument.title }} · {{ instrument.class_label }} ·
                        {{ instrument.applied_on }}
                    </option>
                </template>
                <template v-else>
                    <optgroup
                        v-if="instruments.length > 0"
                        label="Os meus elementos"
                    >
                        <option
                            v-for="instrument in instruments"
                            :key="instrument.ulid"
                            :value="instrument.ulid"
                        >
                            {{ instrument.title }} ·
                            {{ instrument.class_label }} ·
                            {{ instrument.applied_on }}
                        </option>
                    </optgroup>
                    <optgroup
                        label="Partilhados comigo"
                        data-testid="import-shared-group"
                    >
                        <option
                            v-for="item in props.shared"
                            :key="item.share_ulid"
                            :value="`${SHARED_PREFIX}${item.share_ulid}`"
                        >
                            {{ item.title
                            }}{{
                                item.subject_label
                                    ? ` · ${item.subject_label}`
                                    : ''
                            }}
                            · partilhado por {{ item.shared_by_name }}
                        </option>
                    </optgroup>
                </template>
            </select>
        </div>
        <Button
            type="button"
            variant="outline"
            size="sm"
            class="min-h-11 sm:min-h-8"
            :disabled="!selected"
            data-testid="import-apply"
            @click="$emit('import')"
        >
            {{
                sharedSelected ? 'Copiar para esta turma' : 'Importar questões'
            }}
        </Button>
        <p
            v-if="selectedAccountShare"
            class="w-full text-xs text-muted-foreground"
            data-testid="import-account-shared-help"
        >
            Copia a fotografia que {{ selectedAccountShare.shared_by_name }}
            lhe enviou — título, cotação, questões, domínios e critérios de
            correção; nenhum dado de alunos. Os domínios correspondem-se aos
            desta turma pelo código e pelo nome. A cópia passa a ser sua e
            continua editável.
        </p>
        <p
            v-else-if="sharedSelected"
            class="w-full text-xs text-muted-foreground"
            data-testid="import-shared-help"
        >
            Copia só a estrutura que o colega partilhou — título, cotação,
            questões, domínios e critérios de correção; nenhum dado de alunos. A
            cópia passa a ser sua e continua editável. Tipo, data e período
            escolhem-se aqui.
        </p>
        <p v-else class="w-full text-xs text-muted-foreground">
            Copia o título, a cotação total, as questões, os conteúdos e os
            critérios de correção — nunca notas nem observações sobre alunos.
            Tipo, data e período escolhem-se aqui. Continua tudo editável depois
            de importar.
        </p>
        <p
            v-if="note"
            class="w-full text-xs font-medium text-amber-800 dark:text-amber-300"
            role="status"
            data-testid="import-note"
        >
            {{ note }}
        </p>
    </div>
</template>

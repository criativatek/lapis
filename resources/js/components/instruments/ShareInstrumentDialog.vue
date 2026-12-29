<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Share2 } from '@lucide/vue';
import { computed, ref, useId, watch } from 'vue';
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

export type InstrumentSharing = {
    colleagues: Array<{ id: number; name: string }>;
    shares: Array<{
        ulid: string;
        recipient_id: number;
        recipient_name: string;
        shared_on: string;
    }>;
};

const props = defineProps<{
    instrumentUlid: string;
    sharing: InstrumentSharing;
}>();

/**
 * «Partilhar com um colega»: escolher colegas da escola e ver/retirar as partilhas, num só diálogo.
 * Só a estrutura viaja (o servidor nunca envia alunos nem resultados); o colega faz uma cópia pela
 * importação de elementos. Retirar não pede confirmação: volta-se a partilhar com um gesto.
 */
const open = ref(false);
const selected = ref<number[]>([]);
const filter = ref('');
const error = ref<string | null>(null);
const sending = ref(false);
const revoking = ref<string | null>(null);
const filterId = useId();
const errorId = useId();

const FILTER_FROM = 8;

const sharedIds = computed(
    () => new Set(props.sharing.shares.map((share) => share.recipient_id)),
);
const available = computed(() =>
    props.sharing.colleagues.filter(
        (colleague) => !sharedIds.value.has(colleague.id),
    ),
);
const visible = computed(() => {
    const needle = filter.value.trim().toLocaleLowerCase('pt-PT');

    return needle === ''
        ? available.value
        : available.value.filter((colleague) =>
              colleague.name.toLocaleLowerCase('pt-PT').includes(needle),
          );
});

const triggerLabel = computed(() => {
    const count = props.sharing.shares.length;

    return count === 0
        ? 'Partilhar com um colega'
        : count === 1
          ? 'Partilhado com 1 colega'
          : `Partilhado com ${count} colegas`;
});

watch(open, (isOpen) => {
    if (isOpen) {
        selected.value = [];
        filter.value = '';
        error.value = null;
    }
});

function formatDate(iso: string): string {
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
}

function firstError(errors: Record<string, string>): string {
    return (
        errors.recipients ??
        Object.values(errors)[0] ??
        'Não foi possível partilhar. Tente novamente.'
    );
}

function share(): void {
    if (selected.value.length === 0 || sending.value) {
        return;
    }

    sending.value = true;
    error.value = null;
    router.post(
        `/instruments/${props.instrumentUlid}/partilhas`,
        { recipients: selected.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                open.value = false;
            },
            onError: (errors) => {
                error.value = firstError(errors as Record<string, string>);
            },
            onFinish: () => {
                sending.value = false;
            },
        },
    );
}

function revoke(shareUlid: string): void {
    if (revoking.value !== null) {
        return;
    }

    revoking.value = shareUlid;
    router.delete(
        `/instruments/${props.instrumentUlid}/partilhas/${shareUlid}`,
        {
            preserveScroll: true,
            onFinish: () => {
                revoking.value = null;
            },
        },
    );
}
</script>

<template>
    <Button
        type="button"
        variant="ghost"
        size="sm"
        class="min-h-11 px-2 text-sm font-normal text-muted-foreground sm:min-h-8"
        data-testid="share-instrument"
        @click="open = true"
    >
        <Share2 class="size-4" aria-hidden="true" />
        {{ triggerLabel }}
    </Button>

    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-lg">
            <DialogHeader class="space-y-2">
                <DialogTitle>Partilhar com um colega</DialogTitle>
                <DialogDescription>
                    <strong
                        class="font-semibold text-foreground"
                        data-testid="share-notice"
                        >Só a estrutura é partilhada; nenhum dado de
                        alunos.</strong
                    >
                    Questões, cotações, domínios e critérios de correção. O
                    colega encontra este elemento ao criar um elemento numa
                    turma sua, em «Importar de outro elemento», e faz uma cópia
                    que passa a ser dele.
                </DialogDescription>
            </DialogHeader>

            <section
                v-if="available.length > 0"
                class="space-y-3"
                aria-labelledby="share-colleagues-legend"
            >
                <h3 id="share-colleagues-legend" class="text-sm font-medium">
                    Colegas da escola
                </h3>
                <div v-if="available.length > FILTER_FROM" class="grid gap-1.5">
                    <label :for="filterId" class="text-xs text-muted-foreground"
                        >Procurar colega</label
                    >
                    <Input
                        :id="filterId"
                        v-model="filter"
                        type="search"
                        autocomplete="off"
                        data-testid="share-filter"
                    />
                </div>
                <ul
                    class="max-h-64 space-y-1 overflow-y-auto rounded-md border border-border p-1"
                    data-testid="share-colleagues"
                >
                    <li v-for="colleague in visible" :key="colleague.id">
                        <label
                            class="flex min-h-11 cursor-pointer items-center gap-3 rounded px-2 text-sm hover:bg-muted/60"
                        >
                            <input
                                v-model="selected"
                                type="checkbox"
                                class="size-4 accent-blue-600"
                                :value="colleague.id"
                                :aria-describedby="error ? errorId : undefined"
                                data-testid="share-colleague"
                            />
                            <span>{{ colleague.name }}</span>
                        </label>
                    </li>
                    <li
                        v-if="visible.length === 0"
                        class="px-2 py-3 text-sm text-muted-foreground"
                    >
                        Nenhum colega com esse nome.
                    </li>
                </ul>
            </section>
            <p
                v-else
                class="text-sm text-muted-foreground"
                data-testid="share-all-done"
            >
                Já está partilhado com todos os colegas da escola.
            </p>

            <p
                v-if="error"
                :id="errorId"
                class="text-sm text-destructive"
                role="alert"
                data-testid="share-error"
            >
                {{ error }}
            </p>

            <section
                v-if="sharing.shares.length > 0"
                class="space-y-2"
                aria-labelledby="share-current-heading"
            >
                <h3 id="share-current-heading" class="text-sm font-medium">
                    Partilhas
                </h3>
                <ul
                    class="divide-y divide-border rounded-md border border-border"
                    data-testid="share-list"
                >
                    <li
                        v-for="item in sharing.shares"
                        :key="item.ulid"
                        class="flex flex-wrap items-center justify-between gap-2 px-3 py-1.5"
                    >
                        <span class="text-sm">
                            {{ item.recipient_name }}
                            <span class="text-xs text-muted-foreground"
                                >· desde {{ formatDate(item.shared_on) }}</span
                            >
                        </span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            class="min-h-11 sm:min-h-8"
                            :disabled="revoking !== null"
                            :aria-label="`Retirar a partilha com ${item.recipient_name}`"
                            data-testid="share-revoke"
                            @click="revoke(item.ulid)"
                        >
                            Retirar
                        </Button>
                    </li>
                </ul>
                <p class="text-xs text-muted-foreground">
                    Retirar tira o elemento da lista do colega. As cópias que já
                    fez continuam a ser dele.
                </p>
            </section>

            <DialogFooter class="gap-2">
                <Button
                    type="button"
                    variant="secondary"
                    class="min-h-11 sm:min-h-9"
                    @click="open = false"
                    >Fechar</Button
                >
                <Button
                    v-if="available.length > 0"
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    :disabled="selected.length === 0 || sending"
                    data-testid="share-submit"
                    @click="share"
                >
                    {{
                        selected.length > 1
                            ? `Partilhar com ${selected.length} colegas`
                            : 'Partilhar'
                    }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

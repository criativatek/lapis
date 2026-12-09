<script setup lang="ts">
/**
 * «Adicionar medida» — registo manual de uma medida associada, a partir do
 * cartão de Caracterização pedagógica de um aluno.
 *
 * O CATÁLOGO NUNCA É DUPLICADO AQUI. `supportMeasureLevels` vem já resolvido
 * pelo servidor (o mesmo `InterventionLegalFramework::supportMeasureLevels()`
 * que Estratégias e Medidas usa) — este diálogo só o mostra, nunca decide o
 * nível de uma medida por si.
 *
 * Um POST simples, com o código escolhido; o servidor resolve o nível, faz a
 * deduplicação e cria a Intervention estruturada (ver
 * ClassCharacterisationController::storeMeasure()). Em erro, o diálogo fica
 * aberto e mostra a mensagem devolvida.
 */
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { boundaryNotice, frameworkForDate } from '@/lib/legalFrameworkVersions';
import type { FrameworkVersion } from '@/lib/legalFrameworkVersions';

type SupportMeasureLevel = {
    value: string;
    label: string;
    measures: { value: string; label: string }[];
};

const props = defineProps<{
    open: boolean;
    classUlid: string;
    enrollmentUlid: string;
    studentName: string;
    supportMeasureLevels: SupportMeasureLevel[];
    /** Todas as versões do enquadramento: a lista oferecida é a da data de início escolhida. */
    legalFrameworkVersions?: FrameworkVersion[];
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const selectedCode = ref('');
const submitting = ref(false);
const error = ref<string | null>(null);
const notice = ref<string | null>(null);

function todayIso(): string {
    const now = new Date();

    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

/**
 * Quando a medida começou. Por omissão, hoje — o que este diálogo sempre quis
 * dizer; mas a redação da lei que enquadra a medida é a do dia em que ela
 * COMEÇOU, e uma medida que começou em dezembro e se regista em janeiro é uma
 * medida de dezembro.
 */
const startedOn = ref(todayIso());

const activeVersion = computed(() => frameworkForDate(props.legalFrameworkVersions ?? [], startedOn.value));
/** Sem versões no payload fica a lista que a página trouxe. */
const activeLevels = computed(() => activeVersion.value?.supportMeasureLevels ?? props.supportMeasureLevels);

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            selectedCode.value = '';
            error.value = null;
            notice.value = null;
            startedOn.value = todayIso();
        }
    },
);

// Mudar a data de uma redação da lei para outra muda a lista; uma escolha que
// não existe na nova redação é limpa, e diz-se porquê.
watch(activeVersion, (next, previous) => {
    if (next === null || next.code === previous?.code) {
        return;
    }

    const stillOffered = next.supportMeasureLevels.some((level) => level.measures.some((measure) => measure.value === selectedCode.value));
    const removed =
        selectedCode.value !== '' && !stillOffered
            ? (previous?.supportMeasureLevels.flatMap((level) => level.measures).find((measure) => measure.value === selectedCode.value)?.label ?? selectedCode.value)
            : null;

    if (removed !== null) {
        selectedCode.value = '';
    }

    notice.value = boundaryNotice(next, removed === null ? [] : [removed]);
});

function close(): void {
    emit('update:open', false);
}

const hasMeasures = computed(() => activeLevels.value.some((level) => level.measures.length > 0));

function submit(): void {
    if (selectedCode.value === '') {
        return;
    }

    submitting.value = true;
    error.value = null;

    router.post(
        `/classes/${props.classUlid}/students/${props.enrollmentUlid}/characterisation/measures`,
        { support_measure_code: selectedCode.value, started_on: startedOn.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                close();
            },
            onError: (errors) => {
                error.value = errors.support_measure_code ?? errors.started_on ?? 'Não foi possível associar a medida.';
            },
            onFinish: () => {
                submitting.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Adicionar medida — {{ studentName }}</DialogTitle>
            </DialogHeader>

            <div class="space-y-3">
                <div class="grid gap-1.5">
                    <Label for="add-measure-started-on">Data de início</Label>
                    <input
                        id="add-measure-started-on"
                        v-model="startedOn"
                        type="date"
                        class="min-h-9 w-full rounded-md border border-border bg-background px-2 py-1.5 text-sm"
                    />
                    <p v-if="notice" class="text-xs text-muted-foreground" role="status" data-testid="framework-notice">{{ notice }}</p>
                </div>

                <div v-if="hasMeasures" class="grid gap-1.5">
                    <Label for="add-measure-code">Medida</Label>
                    <NativeSelect id="add-measure-code" v-model="selectedCode">
                        <option value="" disabled>Escolha uma medida…</option>
                        <optgroup v-for="level in activeLevels" :key="level.value" :label="level.label">
                            <option v-for="measure in level.measures" :key="measure.value" :value="measure.value">
                                {{ measure.label }}
                            </option>
                        </optgroup>
                    </NativeSelect>
                </div>

                <p v-if="!hasMeasures" class="text-sm text-muted-foreground">
                    Não há medidas disponíveis no enquadramento legal aplicável a esta data.
                </p>

                <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
            </div>

            <DialogFooter>
                <Button type="button" variant="outline" :disabled="submitting" @click="close">Cancelar</Button>
                <Button type="button" :disabled="submitting || selectedCode === '' || startedOn === ''" @click="submit">Associar</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

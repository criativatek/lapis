<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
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
import { placementUrl } from '@/composables/useActivityPlacement';
import { capitalizeFirst } from '@/lib/text';
import type { BusyTime, TimetableActivity } from './types';
import { WEEKDAYS } from './types';

/**
 * «MOVER…» e «COPIAR PARA…» (0.276.0): o pequeno diálogo de dia e hora que serve de alternativa ao
 * arrastar no telemóvel e por teclado. Mover muda a atividade a partir de uma data (hoje, por omissão) e
 * o que já aconteceu fica onde estava; copiar cria uma atividade igual, sem sessões nem registos.
 * O aviso de coincidências é o de sempre: avisa, nunca impede — quem recusa é o servidor.
 */
const props = defineProps<{
    open: boolean;
    mode: 'move' | 'copy';
    activity: TimetableActivity | null;
    /** Onde se guarda: o Horário ou a área do Acompanhamento. */
    endpoint?: string;
    /** Hoje (`Y-m-d`, do servidor): a data mínima de aplicação. */
    today: string;
    /** A data de aplicação proposta (hoje, ou o início de uma semana futura em consulta). */
    from?: string;
    busy?: BusyTime[];
}>();

const emit = defineEmits<{ 'update:open': [value: boolean] }>();

const form = useForm({ day_of_week: 1, starts_at: '', ends_at: '', effective_from: '' });

watch(
    () => [props.open, props.activity?.ulid, props.mode] as const,
    ([isOpen]) => {
        if (!isOpen || props.activity === null) {
            return;
        }

        form.clearErrors();
        form.day_of_week = props.activity.day_of_week;
        form.starts_at = props.activity.starts_at;
        form.ends_at = props.activity.ends_at;
        form.effective_from = props.from ?? props.today;
    },
    { immediate: true },
);

const clashes = computed(() =>
    form.starts_at === '' || form.ends_at === '' || form.ends_at <= form.starts_at
        ? []
        : (props.busy ?? []).filter(
              (entry) =>
                  (props.mode === 'copy' || entry.key !== `activity-${props.activity?.ulid}`) &&
                  entry.day_of_week === Number(form.day_of_week) &&
                  entry.starts_at < form.ends_at &&
                  form.starts_at < entry.ends_at,
          ),
);

const moving = computed(() => props.mode === 'move');

function submit(): void {
    if (props.activity === null) {
        return;
    }

    form.post(placementUrl(props.endpoint ?? '/timetable-activities', props.activity.ulid, props.mode), {
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
        <DialogContent class="max-w-md" data-testid="activity-place-dialog">
            <DialogHeader>
                <DialogTitle>{{ moving ? 'Mover' : 'Copiar' }} «{{ activity?.title }}»{{ moving ? '' : ' para…' }}</DialogTitle>
                <DialogDescription v-if="moving">
                    Basta escolher o novo dia e a nova hora. O que já aconteceu fica onde estava: a mudança vale a partir da data indicada.
                </DialogDescription>
                <DialogDescription v-else>
                    É criada uma atividade igual noutro dia e hora. Não leva sessões, presenças nem outros registos.
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-3 [&_button]:min-h-11 [&_input]:min-h-11 [&_select]:min-h-11 sm:[&_button]:min-h-9 sm:[&_input]:min-h-9 sm:[&_select]:min-h-9" @submit.prevent="submit">
                <div class="grid items-start gap-3 sm:grid-cols-3">
                    <div class="grid gap-1.5">
                        <Label for="place-day">Dia</Label>
                        <NativeSelect id="place-day" v-model="form.day_of_week">
                            <option v-for="(weekday, index) in WEEKDAYS" :key="weekday" :value="index + 1">{{ capitalizeFirst(weekday) }}</option>
                        </NativeSelect>
                        <InputError :message="form.errors.day_of_week" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="place-start">Início</Label>
                        <Input id="place-start" v-model="form.starts_at" type="time" required />
                        <InputError :message="form.errors.starts_at" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="place-end">Fim</Label>
                        <Input id="place-end" v-model="form.ends_at" type="time" required />
                        <InputError :message="form.errors.ends_at" />
                    </div>
                </div>

                <div class="grid gap-1.5">
                    <Label for="place-from">A partir de</Label>
                    <Input id="place-from" v-model="form.effective_from" type="date" :min="today" required />
                    <p class="text-xs text-muted-foreground">Nunca antes de hoje: o que já passou não se reescreve.</p>
                    <InputError :message="form.errors.effective_from" />
                </div>

                <div
                    v-if="clashes.length > 0"
                    class="space-y-1 rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
                    role="status"
                    data-testid="place-clash"
                >
                    <p class="font-medium">Nesta semana, a essa hora já há:</p>
                    <ul class="list-disc pl-4">
                        <li v-for="entry in clashes" :key="entry.key">{{ entry.label }} ({{ entry.starts_at }}–{{ entry.ends_at }})</li>
                    </ul>
                    <p v-if="clashes.some((entry) => entry.refused)">
                        Duas atividades suas não podem coincidir no mesmo dia e período: escolha outra hora.
                    </p>
                    <p v-else>Pode guardar na mesma, por exemplo se decorre durante a aula.</p>
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" @click="emit('update:open', false)">Cancelar</Button>
                    <Button type="submit" :disabled="form.processing">{{ moving ? 'Mover' : 'Copiar' }}</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

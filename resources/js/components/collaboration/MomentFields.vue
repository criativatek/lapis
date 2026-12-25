<script setup lang="ts">
import InputError from '@/components/InputError.vue';

/**
 * O MOMENTO de um pedido de colaboração (E14-3), opcional: o dia e, se quiser, o intervalo de horas.
 * O mesmo campo no pedido sobre um aluno e no pedido direto a um colega sem aluno.
 */
defineProps<{ today: string; error?: string }>();

const on = defineModel<string>('on', { required: true });
const startsAt = defineModel<string>('startsAt', { required: true });
const endsAt = defineModel<string>('endsAt', { required: true });
</script>

<template>
    <fieldset class="grid gap-2" data-testid="request-moment">
        <legend class="text-sm font-medium">Momento</legend>
        <div class="flex flex-wrap items-end gap-2">
            <div class="grid gap-1">
                <label for="request-moment-on" class="text-xs text-muted-foreground">Dia</label>
                <input id="request-moment-on" v-model="on" type="date" :min="today" class="h-11 w-44 rounded-md border border-border bg-transparent px-3 text-sm" data-testid="request-moment-on" />
            </div>
            <div class="grid gap-1">
                <label for="request-moment-starts" class="text-xs text-muted-foreground">Das (opcional)</label>
                <input id="request-moment-starts" v-model="startsAt" type="time" class="h-11 w-32 rounded-md border border-border bg-transparent px-3 text-sm" data-testid="request-moment-starts" />
            </div>
            <div class="grid gap-1">
                <label for="request-moment-ends" class="text-xs text-muted-foreground">Às</label>
                <input id="request-moment-ends" v-model="endsAt" type="time" class="h-11 w-32 rounded-md border border-border bg-transparent px-3 text-sm" data-testid="request-moment-ends" />
            </div>
        </div>
        <p class="text-xs text-muted-foreground">Quando a colaboração deve acontecer (por exemplo, a aula do elemento de avaliação). Quem recebe vê, em privado, se tem aula ou apoio nesse momento. O horário de quem recebe não é mostrado a quem envia o pedido.</p>
        <InputError :message="error" />
    </fieldset>
</template>

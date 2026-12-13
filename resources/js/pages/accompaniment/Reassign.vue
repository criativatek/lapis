<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';

/**
 * REATRIBUIR um acompanhamento (E13, EE19, D5; §10.19) — só o responsável de uma instituição.
 * Termina o atual e cria o mesmo para outro profissional, num só ato. O responsável lê aqui o
 * que já lê na lista das atribuições (quem, aluno, responsabilidade, datas) e nada do conteúdo.
 * O servidor valida tudo de novo (ReassignAccompaniment).
 */
export type ReassignableSupport = {
    ulid: string;
    modality_label: string;
    weekday_label: string;
    start_time: string;
    end_time: string;
    starts_on: string;
    ends_on: string | null;
};

export type Props = {
    accompaniment: {
        ulid: string;
        professional: string;
        identification: string;
        responsibility_label: string;
        starts_on: string;
        ends_on: string | null;
    };
    members: { id: number; name: string }[];
    /**
     * Os apoios do aluno com o profissional atual (§10.19): modalidade, dia e horas — o mínimo
     * para escolher os que passam. Nenhum vem escolhido.
     */
    supports?: ReassignableSupport[];
    today: string;
    area: { organization: boolean };
};

const props = defineProps<Props>();

const form = useForm<{ professional_id: number | null; starts_on: string; supports: string[] }>({
    professional_id: null,
    starts_on: props.today,
    supports: [],
});

const ready = computed(() => form.professional_id !== null && form.starts_on !== '');

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

function submit(): void {
    if (!ready.value) {
        return;
    }

    form.post(`/acompanhamento/${props.accompaniment.ulid}/reatribuir`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair desta página com o formulário mexido pergunta primeiro
// (a guarda única da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Reatribuir acompanhamento', submit });
</script>

<template>
    <Head title="Reatribuir acompanhamento" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader title="Reatribuir acompanhamento" description="Termina o acompanhamento atual e cria o mesmo para outro profissional, num só passo." />

        <AccompanimentTabs current="organization" :area="area" />

        <div class="space-y-1 rounded-xl border border-border p-4 text-sm" data-testid="reassign-current">
            <p class="font-medium">{{ accompaniment.identification }}</p>
            <p class="text-muted-foreground">
                {{ accompaniment.professional }} · {{ accompaniment.responsibility_label }} · desde {{ date(accompaniment.starts_on) }}
                <template v-if="accompaniment.ends_on"> até {{ date(accompaniment.ends_on) }}</template>
            </p>
        </div>

        <form class="space-y-6" @submit.prevent="submit">
            <div class="grid gap-2">
                <Label for="reassign-professional">Novo profissional</Label>
                <NativeSelect id="reassign-professional" v-model="form.professional_id" class="min-h-11" data-testid="reassign-professional">
                    <option :value="null" disabled>Escolha um membro da organização</option>
                    <option v-for="member in members" :key="member.id" :value="member.id">{{ member.name }}</option>
                </NativeSelect>
                <InputError :message="form.errors.professional_id" />
            </div>

            <div class="grid gap-2">
                <Label for="reassign-starts-on">A partir de</Label>
                <Input id="reassign-starts-on" v-model="form.starts_on" type="date" :min="today" class="h-11" data-testid="reassign-starts-on" />
                <InputError :message="form.errors.starts_on" />
                <p class="text-xs text-muted-foreground">
                    Hoje: o acompanhamento atual termina já. Um dia futuro: o atual vigora até à véspera e o novo começa nesse dia.
                </p>
            </div>

            <fieldset v-if="(supports?.length ?? 0) > 0" class="space-y-2" data-testid="reassign-supports">
                <legend class="text-sm font-medium">Apoios que passam com o aluno</legend>
                <p class="text-xs text-muted-foreground">
                    Escolha os apoios em que o aluno passa para o novo profissional. A participação no apoio atual termina no último dia do
                    acompanhamento atual e o histórico fica; o novo profissional agenda o apoio no seu horário — o dia, a hora e o local do
                    apoio atual não passam. Os apoios que não escolher ficam como estão.
                </p>
                <label
                    v-for="support in supports"
                    :key="support.ulid"
                    class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-border px-3 py-2 text-sm"
                    data-testid="reassign-support"
                >
                    <input v-model="form.supports" type="checkbox" :value="support.ulid" class="size-5 shrink-0" />
                    <span>
                        <span class="font-medium">{{ support.modality_label }}</span>
                        <span class="text-muted-foreground"> · {{ support.weekday_label }}, {{ support.start_time }}–{{ support.end_time }}</span>
                    </span>
                </label>
                <InputError :message="(form.errors as Record<string, string | undefined>).supports" />
            </fieldset>

            <div class="space-y-1 rounded-lg bg-muted/40 p-3 text-xs" data-testid="reassign-what-passes">
                <p class="font-medium">O que acontece</p>
                <p>
                    O novo profissional passa a acompanhar o aluno com as mesmas responsabilidades e vê o que fica dos acompanhamentos anteriores: medidas
                    por rever, objetivos, estratégias e sínteses finalizadas. Decide o que continua.
                </p>
                <p>
                    Não passam: lembretes e etiquetas pessoais, rascunhos de sínteses, o sumário das sessões e os próximos passos não partilhados, nem a finalidade
                    escrita pelo profissional anterior.
                </p>
                <p>Os objetivos em curso não ficam concluídos: ficam «Por rever» e o novo profissional decide se continuam.</p>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="!ready || form.processing" data-testid="reassign-submit">Reatribuir</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link href="/acompanhamento/organizacao">Voltar</Link></Button>
            </div>
        </form>
    </div>
</template>

<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * Ligação pessoal a um fornecedor de IA (ADR-0024). A chave nunca chega aqui:
 * o servidor só envia os últimos 4 caracteres. Só existe com o interruptor
 * ligado.
 */
const props = defineProps<{
    entitled: boolean;
    connection: {
        status: 'active' | 'invalid' | 'suspended';
        hint: string | null;
        connectedAt: string;
        lastVerifiedAt: string | null;
        defaultModel: string | null;
        isDefaultFunding: boolean;
        monthlyCapUsd: number | null;
        keyPageUrl: string | null;
    } | null;
    previousKeys: { hint: string | null; keyPageUrl: string }[];
    orphanKeyUrl: string | null;
    models: { id: string; label: string }[];
    verification: {
        limit: number | null;
        limitRemaining: number | null;
        usage: number | null;
        missingModels: string[];
    } | null;
    history: {
        at: string;
        feature: string;
        model: string;
        status: string;
        costUsd: number | null;
    }[];
}>();

const statusLabels = {
    active: 'Ligada',
    invalid: 'A chave foi recusada: volte a ligar',
    suspended: 'Suspensa por segurança: desligue e volte a ligar',
} as const;

const form = useForm({
    is_default_funding: props.connection?.isDefaultFunding ?? false,
    default_model: props.connection?.defaultModel ?? '',
    monthly_cap_usd: props.connection?.monthlyCapUsd ?? '',
});

const connect = () => router.post('/settings/ai/openrouter/connect');
const verify = () => router.post('/settings/ai/openrouter/verify');
const save = () =>
    form
        .transform((data) => ({
            ...data,
            default_model: data.default_model || null,
            monthly_cap_usd:
                data.monthly_cap_usd === '' ? null : data.monthly_cap_usd,
        }))
        .put('/settings/ai/openrouter/preferences', { preserveScroll: true });

function disconnect(): void {
    if (window.confirm('Desligar e apagar a chave guardada no Lapispro?')) {
        router.delete('/settings/ai/openrouter');
    }
}

const stopPaying = () =>
    router.put(
        '/settings/ai/openrouter/preferences',
        { is_default_funding: false },
        { preserveScroll: true },
    );

const when = (iso: string) => new Date(iso).toLocaleString('pt-PT');
</script>

<template>
    <Head title="Inteligência artificial" />

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Inteligência artificial"
            description="Pode usar a sua própria conta OpenRouter. Paga diretamente ao OpenRouter; nada passa a ser pago sem a sua escolha."
        />

        <p class="text-sm text-muted-foreground">
            É enviado texto pseudonimizado (nunca nomes de alunos) para o
            OpenRouter e os fornecedores aprovados, nos Estados Unidos. O
            Lapispro não vê nem controla a sua conta: mantenha desligados o
            registo e a partilha de dados nas definições do OpenRouter.
        </p>

        <template v-if="connection">
            <dl class="space-y-1 text-sm">
                <div>Estado: {{ statusLabels[connection.status] }}</div>
                <div>Chave: …{{ connection.hint }}</div>
                <div>Ligada em {{ when(connection.connectedAt) }}</div>
                <div v-if="connection.lastVerifiedAt">
                    Verificada em {{ when(connection.lastVerifiedAt) }}
                </div>
                <div v-if="verification">
                    Limite da chave (USD):
                    {{ verification.limit ?? 'sem limite' }}; restante:
                    {{ verification.limitRemaining ?? '—' }}
                </div>
                <div v-if="verification?.missingModels.length">
                    Modelos aprovados indisponíveis na sua conta:
                    {{ verification.missingModels.join(', ') }}
                </div>
            </dl>

            <form
                v-if="entitled"
                class="max-w-md space-y-4"
                @submit.prevent="save"
            >
                <label class="flex items-center gap-2 text-sm">
                    <input v-model="form.is_default_funding" type="checkbox" />
                    Usar a minha conta por omissão (sou eu que pago)
                </label>
                <div class="space-y-1">
                    <Label for="model">Modelo</Label>
                    <select
                        id="model"
                        v-model="form.default_model"
                        class="w-full rounded-md border bg-background p-2 text-sm"
                    >
                        <option value="">Predefinido</option>
                        <option
                            v-for="model in models"
                            :key="model.id"
                            :value="model.id"
                        >
                            {{ model.label }} ({{ model.id }})
                        </option>
                    </select>
                    <InputError :message="form.errors.default_model" />
                </div>
                <div class="space-y-1">
                    <Label for="cap"
                        >Limite mensal no Lapispro (USD, opcional)</Label
                    >
                    <Input
                        id="cap"
                        v-model="form.monthly_cap_usd"
                        type="number"
                        min="0"
                        step="0.5"
                    />
                    <InputError :message="form.errors.monthly_cap_usd" />
                    <p class="text-xs text-muted-foreground">
                        O limite que manda é o da sua conta OpenRouter.
                    </p>
                </div>
                <Button type="submit" :disabled="form.processing"
                    >Guardar</Button
                >
            </form>

            <div class="flex flex-wrap gap-2">
                <Button v-if="entitled" variant="outline" @click="verify">
                    Verificar ligação (sem consumo)
                </Button>
                <Button v-if="entitled" variant="outline" @click="connect">
                    Substituir
                </Button>
                <Button variant="destructive" @click="disconnect"
                    >Desligar</Button
                >
            </div>

            <Button
                v-if="!entitled && connection.isDefaultFunding"
                variant="outline"
                @click="stopPaying"
            >
                Deixar de usar a minha conta por omissão
            </Button>

            <p v-if="connection.keyPageUrl" class="text-sm">
                <a
                    class="underline"
                    :href="connection.keyPageUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    Abrir a página da chave no OpenRouter
                </a>
                (para a anular, apague-a lá).
            </p>
        </template>

        <div v-else-if="entitled" class="space-y-2">
            <Button @click="connect">Associar conta OpenRouter</Button>
            <p class="text-sm text-muted-foreground">
                Será levado ao site do OpenRouter para autorizar.
            </p>
        </div>

        <p v-for="old in previousKeys" :key="old.keyPageUrl" class="text-sm">
            A chave anterior (…{{ old.hint }}) já não está guardada no Lapispro,
            mas pode continuar ativa.
            <a
                class="underline"
                :href="old.keyPageUrl"
                target="_blank"
                rel="noopener noreferrer"
            >
                Apagar no OpenRouter
            </a>
        </p>

        <p v-if="orphanKeyUrl" class="text-sm">
            <a
                class="underline"
                :href="orphanKeyUrl"
                target="_blank"
                rel="noopener noreferrer"
            >
                Gerir a chave criada no OpenRouter
            </a>
        </p>

        <section v-if="history.length" class="space-y-2">
            <h3 class="text-sm font-medium">Utilização recente da sua conta</h3>
            <ul class="space-y-1 text-sm">
                <li v-for="(event, index) in history" :key="index">
                    {{ when(event.at) }} · {{ event.feature }} ·
                    {{ event.model }} ·
                    {{
                        event.status === 'succeeded'
                            ? 'concluído'
                            : 'não concluído'
                    }}
                    <span v-if="event.costUsd !== null">
                        · {{ event.costUsd }} USD</span
                    >
                </li>
            </ul>
        </section>
    </div>
</template>

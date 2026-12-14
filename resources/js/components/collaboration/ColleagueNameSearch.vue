<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { shortDate } from '@/lib/collaborationRequests';
import { searchColleagues } from '@/lib/colleagueSearch';
import type { FoundColleague } from '@/lib/colleagueSearch';

/**
 * «Procurar um colega pelo nome» e convidar quem se encontra (secção 16). Só aparece quem o
 * autorizou; a resposta nunca diz quantos são nem porque é que alguém não aparece. O convite é o de
 * sempre: a pessoa vê-o e decide se aceita.
 */
defineProps<{
    minLetters: number;
    introductionMax: number;
    dataNotice: string;
}>();

const id = useId();
const name = ref('');
const searching = ref(false);
const error = ref<string | null>(null);
const results = ref<FoundColleague[] | null>(null);
const more = ref(false);
/** A posição do resultado com o formulário do convite aberto. */
const inviting = ref<number | null>(null);

const list = ref<HTMLUListElement | null>(null);

/** O botão e o formulário trocam de lugar: o foco acompanha-os, para quem usa o teclado. */
async function focusIn(index: number, selector: string): Promise<void> {
    await nextTick();
    list.value?.children[index]?.querySelector<HTMLElement>(selector)?.focus();
}

const invite = useForm({ reference: '', introduction: '' });

/** Dois nomes iguais sem nada que os distinga: convida-se pela via que não deixa dúvidas. */
const ambiguous = computed(() => {
    const seen = new Set<string>();

    return (results.value ?? []).some((person) => {
        const key = `${person.name}|${person.info ?? ''}`.toLocaleLowerCase(
            'pt-PT',
        );
        const repeated = seen.has(key);
        seen.add(key);

        return repeated;
    });
});

async function search(): Promise<void> {
    if (searching.value) {
        return;
    }

    searching.value = true;
    error.value = null;

    const outcome = await searchColleagues(name.value);

    searching.value = false;
    inviting.value = null;

    if (outcome.kind === 'ok') {
        results.value = outcome.results;
        more.value = outcome.more;
    } else {
        results.value = null;
        more.value = false;
        error.value = outcome.message;
    }
}

function open(index: number, person: FoundColleague): void {
    invite.clearErrors();
    invite.introduction = '';
    invite.reference = person.reference ?? '';
    inviting.value = index;
    void focusIn(index, 'input');
}

function cancel(index: number): void {
    inviting.value = null;
    void focusIn(index, 'button');
}

function send(index: number, person: FoundColleague): void {
    invite.post('/colaboracao/colegas/convites/pessoa', {
        preserveScroll: true,
        onSuccess: () => {
            person.status = 'invited';
            person.reference = null;
            inviting.value = null;
            invite.reset();
            void focusIn(index, '[tabindex="-1"]');
        },
    });
}
</script>

<template>
    <section
        class="space-y-3 rounded-lg border border-border p-3"
        data-testid="name-search"
    >
        <h2 class="text-sm font-medium">Procurar um colega pelo nome</h2>
        <form
            class="flex flex-wrap items-end gap-2"
            role="search"
            @submit.prevent="search"
        >
            <div class="grid min-w-0 flex-1 basis-56 gap-1">
                <Label :for="`${id}-name`">Nome</Label>
                <input
                    :id="`${id}-name`"
                    v-model="name"
                    type="text"
                    maxlength="100"
                    required
                    autocomplete="off"
                    :aria-describedby="`${id}-help`"
                    :aria-invalid="error !== null"
                    class="h-11 w-full rounded-md border border-border bg-transparent px-3 text-sm"
                    data-testid="name-search-input"
                />
            </div>
            <Button
                type="submit"
                class="min-h-11"
                :disabled="searching"
                data-testid="name-search-submit"
                >{{ searching ? 'A procurar…' : 'Procurar' }}</Button
            >
        </form>
        <p :id="`${id}-help`" class="text-xs text-muted-foreground">
            Escreva pelo menos {{ minLetters }} letras. Só aparecem professores
            que autorizaram ser encontrados.
        </p>

        <div aria-live="polite" class="space-y-3">
            <InputError v-if="error" :message="error" />
            <p
                v-if="results !== null && results.length === 0"
                class="text-sm"
                data-testid="name-search-empty"
            >
                Não encontrámos ninguém com esse nome. Só aparecem professores
                que autorizaram ser encontrados; pode convidar por email ou com
                um código.
            </p>
            <ul
                v-if="results !== null && results.length > 0"
                ref="list"
                class="divide-y divide-border rounded-lg border border-border"
                aria-label="Resultados da pesquisa"
            >
                <li
                    v-for="(person, index) in results"
                    :key="index"
                    class="space-y-3 p-3"
                    data-testid="name-search-result"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <p class="min-w-0 text-sm break-words">
                            <span class="font-medium">{{ person.name }}</span>
                            <span
                                v-if="person.info"
                                class="block text-muted-foreground"
                                >{{ person.info }}</span
                            >
                        </p>
                        <span
                            v-if="person.status === 'colleague'"
                            class="text-sm text-muted-foreground"
                            >Já colaboram</span
                        >
                        <span
                            v-else-if="person.status === 'invited'"
                            tabindex="-1"
                            class="text-sm text-muted-foreground"
                            >Convite enviado</span
                        >
                        <span
                            v-else-if="person.status === 'waiting'"
                            class="text-sm text-muted-foreground"
                            >Pode voltar a convidar a partir de
                            {{ shortDate(person.available_from ?? '') }}</span
                        >
                        <Button
                            v-else-if="inviting !== index"
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            :aria-label="`Convidar ${person.name}${person.info ? `, ${person.info}` : ''}`"
                            data-testid="name-search-invite"
                            @click="open(index, person)"
                            >Convidar</Button
                        >
                    </div>
                    <form
                        v-if="inviting === index"
                        class="space-y-3"
                        data-testid="name-search-invite-form"
                        @submit.prevent="send(index, person)"
                    >
                        <div class="grid gap-1">
                            <Label :for="`${id}-introduction`"
                                >Apresentação (opcional, sem ligações)</Label
                            >
                            <input
                                :id="`${id}-introduction`"
                                v-model="invite.introduction"
                                type="text"
                                :maxlength="introductionMax"
                                placeholder="Por exemplo: Sou a professora de Português do 7.º B."
                                class="h-11 w-full rounded-md border border-border bg-transparent px-3 text-sm"
                                data-testid="name-search-introduction"
                            />
                            <InputError :message="invite.errors.introduction" />
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{ dataNotice }}
                        </p>
                        <InputError :message="invite.errors.reference" />
                        <div class="flex flex-wrap gap-2">
                            <Button
                                type="submit"
                                class="min-h-11"
                                :disabled="invite.processing"
                                data-testid="name-search-send"
                                >Enviar convite</Button
                            >
                            <Button
                                type="button"
                                variant="ghost"
                                class="min-h-11"
                                @click="cancel(index)"
                                >Cancelar</Button
                            >
                        </div>
                    </form>
                </li>
            </ul>
            <p
                v-if="ambiguous"
                class="text-xs text-muted-foreground"
                data-testid="name-search-ambiguous"
            >
                Há nomes iguais nesta lista. Na dúvida, convide por email ou com
                um código.
            </p>
            <p v-if="more" class="text-sm" data-testid="name-search-more">
                Há mais resultados. Escreva o nome mais completo.
            </p>
        </div>
    </section>
</template>

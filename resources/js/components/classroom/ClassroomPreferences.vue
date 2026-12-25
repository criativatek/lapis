<script setup lang="ts">
import { Play, Star } from '@lucide/vue';
import { computed, nextTick, ref, useId } from 'vue';
import { QUICK_DURATIONS } from '@/classroom/activities';
import {
    ambientBackground,
    AMBIENTS,
    FEATURED_AMBIENTS,
    findAmbient,
    MORE_AMBIENTS,
} from '@/classroom/ambients';
import type { Phrase, PhraseCategory } from '@/classroom/phrases';
import { PHRASE_CATEGORIES, PHRASES } from '@/classroom/phrases';
import type {
    ClassroomPreferences,
    ClassroomStore,
    InitialActivity,
} from '@/classroom/preferences';
import { MAX_OWN_PHRASES, parseMinutes } from '@/classroom/preferences';
import type { SoundPreference } from '@/classroom/sound';
import { playSound, SOUNDS, unlockAudio } from '@/classroom/sound';
import ClassroomPrivacyNote from '@/components/classroom/ClassroomPrivacyNote.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';

/**
 * As preferências essenciais da Sala de Aula. Ficam na conta do professor,
 * exceto a configuração do equipamento (volume, ecrã inteiro, contraste e
 * esconder os controlos), que fica neste navegador sem texto nenhum (opção C,
 * ver `preferences.ts`). Nada aqui é obrigatório.
 */
const props = defineProps<{ store: ClassroomStore }>();

const emit = defineEmits<{ preview: [ambient: string] }>();

const prefs = computed(() => props.store.state.prefs);
// O ecrã inteiro só existe se o navegador o permitir (o Safari no iPhone não).
const fullscreenAvailable =
    typeof document === 'undefined' ||
    (document.fullscreenEnabled !== false &&
        typeof document.documentElement.requestFullscreen === 'function');
const thumbnailId = `thumb-${useId() ?? 'prefs'}`;
const reading = computed(() => props.store.state.leitura);
const library = computed(() => props.store.state.frases);

function setPref<K extends keyof ClassroomPreferences>(
    key: K,
    value: ClassroomPreferences[K],
): void {
    props.store.updatePrefs({ [key]: value } as Partial<ClassroomPreferences>);
}

const INITIAL_OPTIONS: [InitialActivity, string][] = [
    ['leitura', 'Leitura individual'],
    ['autonomo', 'Trabalho autónomo'],
    ['personalizada', 'Uma atividade minha'],
    ['temporizador', 'Temporizador'],
    ['nenhuma', 'Nenhuma'],
];

const featured = FEATURED_AMBIENTS.map((id) => findAmbient(id));
const more = MORE_AMBIENTS.map((id) => findAmbient(id));
const moreOpen = ref(!FEATURED_AMBIENTS.includes(prefs.value.ambiente));

const soundOptions = computed(() => [
    ...Object.entries(SOUNDS).map(([id, recipe]) => ({
        id: id as SoundPreference,
        name: recipe.name,
        seconds: recipe.seconds.toFixed(1).replace('.', ','),
    })),
    { id: 'nenhum' as SoundPreference, name: 'Sem som', seconds: '' },
]);

async function preview(id: SoundPreference): Promise<void> {
    unlockAudio();
    await playSound(id, prefs.value.volume);
}

function setReadingDuration(value: unknown): void {
    const minutes = parseMinutes(value);

    if (minutes) {
        props.store.updateReading({ dur: minutes });
    }
}

// ── Frases ──────────────────────────────────────────────
type PhraseTab = PhraseCategory | 'proprias';

const phraseTab = ref<PhraseTab>('leitura');
const phraseQuery = ref('');
const newPhrase = ref('');
const phraseError = ref('');
const newPhraseCategory = ref<PhraseCategory>('leitura');
const categoryEntries = Object.entries(PHRASE_CATEGORIES) as [
    PhraseCategory,
    string,
][];

const visiblePhrases = computed<Phrase[]>(() => {
    const query = phraseQuery.value.trim().toLowerCase();
    const list =
        phraseTab.value === 'proprias'
            ? library.value.proprias
            : PHRASES.filter((phrase) => phrase.category === phraseTab.value);

    return query
        ? list.filter((phrase) => phrase.text.toLowerCase().includes(query))
        : list;
});

const toggleIn = (list: string[], id: string) =>
    list.includes(id) ? list.filter((item) => item !== id) : [...list, id];

function toggleFavourite(id: string): void {
    props.store.updatePhrases({ fav: toggleIn(library.value.fav, id) });
}

function toggleHidden(id: string): void {
    props.store.updatePhrases({ ocultas: toggleIn(library.value.ocultas, id) });
}

function isFixed(phrase: Phrase): boolean {
    return phrase.category === 'encerramento'
        ? prefs.value.fraseFimFixa === phrase.id
        : prefs.value.fraseModo === 'escolhida' &&
              prefs.value.fraseFixa === phrase.id;
}

function toggleFixed(phrase: Phrase): void {
    if (phrase.category === 'encerramento') {
        setPref(
            'fraseFimFixa',
            prefs.value.fraseFimFixa === phrase.id ? null : phrase.id,
        );

        return;
    }

    if (isFixed(phrase)) {
        props.store.updatePrefs({ fraseModo: 'sessao', fraseFixa: null });
    } else {
        props.store.updatePrefs({
            fraseModo: 'escolhida',
            fraseFixa: phrase.id,
        });
    }
}

function addPhrase(): void {
    const text = newPhrase.value.trim().replace(/^«|»$/g, '');

    if (!text) {
        return;
    }

    const added = props.store.updatePhrases({
        proprias: [
            ...library.value.proprias,
            {
                id: `P${Date.now().toString(36)}`,
                category: newPhraseCategory.value,
                text,
                origin: 'professor',
            },
        ],
    });

    if (!added) {
        phraseError.value = `Chegou ao limite de ${MAX_OWN_PHRASES} frases próprias: apague as que já não usa.`;

        return;
    }

    phraseError.value = '';
    newPhrase.value = '';
    phraseTab.value = 'proprias';
}

// Apagar uma frase própria é um toque, com «Anular» durante 8 s — aqui dentro,
// junto à lista (um aviso fora do diálogo não se alcançava: o primeiro clique
// só fechava o diálogo, e o teclado não chegava lá).
const removedPhrase = ref<{ undo: () => void } | null>(null);
const undoPhraseButton = ref<HTMLButtonElement | null>(null);
let removedPhraseTimer: ReturnType<typeof setTimeout> | null = null;

function removePhrase(id: string): void {
    const undo = props.store.removePhraseWithUndo(id);

    if (removedPhraseTimer) {
        clearTimeout(removedPhraseTimer);
    }

    removedPhrase.value = { undo };
    removedPhraseTimer = setTimeout(() => (removedPhrase.value = null), 8000);
    // O botão «Apagar» desapareceu com a frase: o foco vai para «Anular».
    void nextTick(() => undoPhraseButton.value?.focus());
}

function undoPhrase(): void {
    removedPhrase.value?.undo();
    removedPhrase.value = null;

    if (removedPhraseTimer) {
        clearTimeout(removedPhraseTimer);
        removedPhraseTimer = null;
    }
}
</script>

<template>
    <!-- Campos e listas com 44 px de altura: tocam-se bem num tablet ou telemóvel. -->
    <div
        class="space-y-8 text-sm [&_input:not([type=radio]):not([type=checkbox])]:h-11 [&_select]:h-11"
    >
        <!-- Atividade inicial -->
        <section class="space-y-3" aria-labelledby="pref-initial">
            <h3 id="pref-initial" class="text-base font-semibold">
                Começar com
            </h3>
            <div
                class="flex flex-wrap gap-x-5 gap-y-2"
                role="radiogroup"
                aria-labelledby="pref-initial"
            >
                <label
                    v-for="[value, text] in INITIAL_OPTIONS"
                    :key="value"
                    class="flex min-h-11 cursor-pointer items-center gap-2"
                >
                    <input
                        type="radio"
                        name="classroom-initial"
                        class="size-4 accent-primary"
                        :value="value"
                        :checked="prefs.inicial === value"
                        @change="setPref('inicial', value)"
                    />
                    {{ text }}
                </label>
            </div>
            <div class="flex min-h-11 items-center gap-2">
                <Checkbox
                    id="pref-initial-featured"
                    :model-value="prefs.inicialDestaque"
                    @update:model-value="
                        (value) => setPref('inicialDestaque', value === true)
                    "
                />
                <Label for="pref-initial-featured"
                    >Mostrar em destaque no ecrã de escolha</Label
                >
            </div>
            <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5">
                    <Label for="pref-reading-name">Nome da leitura</Label>
                    <Input
                        id="pref-reading-name"
                        :model-value="reading.nome"
                        maxlength="120"
                        @change="
                            (event: Event) =>
                                store.updateReading({
                                    nome: (event.target as HTMLInputElement)
                                        .value,
                                })
                        "
                    />
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-reading-eyebrow"
                        >Título discreto no palco (facultativo)</Label
                    >
                    <Input
                        id="pref-reading-eyebrow"
                        :model-value="reading.eyebrow"
                        maxlength="120"
                        placeholder="Ex.: Prazer de Ler para Aprender"
                        @change="
                            (event: Event) =>
                                store.updateReading({
                                    eyebrow: (event.target as HTMLInputElement)
                                        .value,
                                })
                        "
                    />
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-reading-duration"
                        >Duração da leitura</Label
                    >
                    <NativeSelect
                        id="pref-reading-duration"
                        :model-value="reading.dur"
                        @update:model-value="setReadingDuration"
                    >
                        <option
                            v-for="minutes in [
                                ...new Set([...QUICK_DURATIONS, reading.dur]),
                            ].sort((a, b) => a - b)"
                            :key="minutes"
                            :value="minutes"
                        >
                            {{ minutes }} min
                        </option>
                    </NativeSelect>
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-reading-ambient"
                        >Ambiente da leitura</Label
                    >
                    <NativeSelect
                        id="pref-reading-ambient"
                        :model-value="reading.amb"
                        @update:model-value="
                            (value) =>
                                store.updateReading({
                                    amb: findAmbient(String(value)).id,
                                })
                        "
                    >
                        <option
                            v-for="item in AMBIENTS"
                            :key="item.id"
                            :value="item.id"
                        >
                            {{ item.name }}
                        </option>
                    </NativeSelect>
                </div>
            </div>
            <p class="text-xs text-muted-foreground">
                Pode desligar e voltar a ligar quando quiser; nada se perde. O
                título discreto é só um exemplo personalizável.
            </p>
        </section>

        <!-- Ambiente -->
        <section class="space-y-3" aria-labelledby="pref-ambient">
            <h3 id="pref-ambient" class="text-base font-semibold">
                Ambiente por omissão
            </h3>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <button
                    v-for="item in featured"
                    :key="item.id"
                    type="button"
                    class="overflow-hidden rounded-lg border text-left transition-shadow aria-pressed:ring-3 aria-pressed:ring-primary"
                    :aria-pressed="prefs.ambiente === item.id"
                    :data-test="`pref-ambient-${item.id}`"
                    @click="setPref('ambiente', item.id)"
                >
                    <!-- eslint-disable-next-line vue/no-v-html -- SVG gerado em código -->
                    <div
                        class="pointer-events-none aspect-video w-full [&_svg]:size-full"
                        aria-hidden="true"
                        v-html="ambientBackground(item.id, thumbnailId)"
                    />
                    <div class="p-2">
                        <span class="block font-medium">{{ item.name }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            item.description
                        }}</span>
                    </div>
                </button>
            </div>
            <details
                :open="moreOpen"
                @toggle="moreOpen = ($event.target as HTMLDetailsElement).open"
            >
                <summary
                    class="flex min-h-11 cursor-pointer items-center font-medium"
                >
                    Mais ambientes
                </summary>
                <div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <button
                        v-for="item in more"
                        :key="item.id"
                        type="button"
                        class="overflow-hidden rounded-lg border text-left aria-pressed:ring-3 aria-pressed:ring-primary"
                        :aria-pressed="prefs.ambiente === item.id"
                        @click="setPref('ambiente', item.id)"
                    >
                        <!-- eslint-disable-next-line vue/no-v-html -- SVG gerado em código -->
                        <div
                            class="pointer-events-none aspect-video w-full [&_svg]:size-full"
                            aria-hidden="true"
                            v-html="ambientBackground(item.id, thumbnailId)"
                        />
                        <div class="p-2">
                            <span class="block font-medium">{{
                                item.name
                            }}</span>
                            <span class="text-xs text-muted-foreground">{{
                                item.description
                            }}</span>
                        </div>
                    </button>
                </div>
            </details>
            <div class="flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="min-h-11"
                    @click="emit('preview', prefs.ambiente)"
                >
                    Ver o escolhido em ecrã inteiro
                </Button>
                <div class="flex min-h-11 items-center gap-2">
                    <Checkbox
                        id="pref-contrast"
                        :model-value="prefs.contraste"
                        @update:model-value="
                            (value) => setPref('contraste', value === true)
                        "
                    />
                    <Label for="pref-contrast"
                        >Contraste reforçado (projetor fraco ou muita
                        luz)</Label
                    >
                </div>
            </div>
            <div class="space-y-1.5">
                <Label for="pref-marker"
                    >Encerramento no ambiente Marcador</Label
                >
                <NativeSelect
                    id="pref-marker"
                    :model-value="prefs.marcadorFecho"
                    @update:model-value="
                        (value) =>
                            setPref(
                                'marcadorFecho',
                                value as ClassroomPreferences['marcadorFecho'],
                            )
                    "
                >
                    <option value="atual">
                        Mensagem e frase na página direita
                    </option>
                    <option value="a">
                        Pequena ilustração à esquerda, mensagem à direita
                    </option>
                    <option value="b">
                        Agradecimento numa página, frase na outra
                    </option>
                </NativeSelect>
                <p class="text-xs text-muted-foreground">
                    Nenhum texto atravessa a lombada.
                </p>
            </div>
            <p class="text-xs text-muted-foreground">
                Sala com luz natural: os claros leem-se melhor. Os escuros
                (Imaginação, Minimalista escuro) são para sala escurecida.
            </p>
        </section>

        <div class="grid gap-8 md:grid-cols-2">
            <!-- Tempo e apresentação -->
            <section class="space-y-3" aria-labelledby="pref-time">
                <h3 id="pref-time" class="text-base font-semibold">
                    Tempo e apresentação
                </h3>
                <div class="flex min-h-11 items-center gap-2">
                    <Checkbox
                        id="pref-clock"
                        :model-value="prefs.mostrarHora"
                        @update:model-value="
                            (value) => setPref('mostrarHora', value === true)
                        "
                    />
                    <Label for="pref-clock"
                        >Mostrar a hora atual no canto</Label
                    >
                </div>
                <div class="flex min-h-11 items-center gap-2">
                    <Checkbox
                        id="pref-30"
                        :model-value="prefs.aviso30"
                        @update:model-value="
                            (value) => setPref('aviso30', value === true)
                        "
                    />
                    <Label for="pref-30"
                        >Nos últimos 30 s, a linha do tempo passa a âmbar
                        suave</Label
                    >
                </div>
                <div class="flex min-h-11 items-center gap-2">
                    <Checkbox
                        id="pref-fullscreen"
                        :model-value="fullscreenAvailable && prefs.ecraInteiro"
                        :disabled="!fullscreenAvailable"
                        aria-describedby="pref-fullscreen-unavailable"
                        @update:model-value="
                            (value) => setPref('ecraInteiro', value === true)
                        "
                    />
                    <Label for="pref-fullscreen">Abrir em ecrã inteiro</Label>
                </div>
                <p
                    v-if="!fullscreenAvailable"
                    id="pref-fullscreen-unavailable"
                    class="text-xs text-muted-foreground"
                    data-test="pref-fullscreen-unavailable"
                >
                    Este navegador não permite o ecrã inteiro (por exemplo, o
                    Safari no iPhone). A Sala de Aula funciona na mesma.
                </p>
                <div class="space-y-1.5">
                    <Label for="pref-idle"
                        >Esconder os controlos ao fim de</Label
                    >
                    <NativeSelect
                        id="pref-idle"
                        :model-value="prefs.esconderApos"
                        @update:model-value="
                            (value) =>
                                setPref(
                                    'esconderApos',
                                    Number(
                                        value,
                                    ) as ClassroomPreferences['esconderApos'],
                                )
                        "
                    >
                        <option
                            v-for="seconds in [2, 3, 5, 8]"
                            :key="seconds"
                            :value="seconds"
                        >
                            {{ seconds }} s sem mexer o rato
                        </option>
                    </NativeSelect>
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-after">Quando o tempo acaba</Label>
                    <NativeSelect
                        id="pref-after"
                        :model-value="prefs.depoisDoFim"
                        @update:model-value="
                            (value) =>
                                setPref(
                                    'depoisDoFim',
                                    value as ClassroomPreferences['depoisDoFim'],
                                )
                        "
                    >
                        <option value="manter">
                            Manter a mensagem de fim até decidir
                        </option>
                        <option value="neutro">
                            Depois de 12 s, ecrã neutro
                        </option>
                    </NativeSelect>
                    <p class="text-xs text-muted-foreground">
                        Nunca volta ao Painel nem a páginas com dados de alunos.
                    </p>
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-thanks">Mensagem final</Label>
                    <NativeSelect
                        id="pref-thanks"
                        :model-value="prefs.genero"
                        @update:model-value="
                            (value) =>
                                setPref(
                                    'genero',
                                    value as ClassroomPreferences['genero'],
                                )
                        "
                    >
                        <option value="o">
                            «Obrigado por este momento de leitura.»
                        </option>
                        <option value="a">
                            «Obrigada por este momento de leitura.»
                        </option>
                        <option value="neutro">
                            «Que bom partilharmos este momento de leitura!»
                        </option>
                        <option value="propria">Uma mensagem própria…</option>
                        <option value="nenhuma">Sem mensagem</option>
                    </NativeSelect>
                    <Input
                        v-if="prefs.genero === 'propria'"
                        :model-value="prefs.agradecimentoProprio"
                        maxlength="200"
                        aria-label="Mensagem final própria"
                        placeholder="Ex.: Obrigado, leitores!"
                        @change="
                            (event: Event) =>
                                setPref(
                                    'agradecimentoProprio',
                                    (event.target as HTMLInputElement).value,
                                )
                        "
                    />
                    <ClassroomPrivacyNote
                        v-if="prefs.genero === 'propria'"
                        :text="prefs.agradecimentoProprio"
                    />
                </div>
            </section>

            <!-- Sinal sonoro -->
            <section class="space-y-3" aria-labelledby="pref-sound">
                <h3 id="pref-sound" class="text-base font-semibold">
                    Sinal sonoro
                </h3>
                <p class="text-xs text-muted-foreground">
                    Toca uma vez, no fim. Nunca durante a contagem.
                </p>
                <ul
                    class="space-y-1"
                    role="radiogroup"
                    aria-labelledby="pref-sound"
                >
                    <li
                        v-for="option in soundOptions"
                        :key="option.id"
                        class="flex items-center justify-between gap-2"
                    >
                        <label
                            class="flex min-h-11 flex-1 cursor-pointer items-center gap-2"
                        >
                            <input
                                type="radio"
                                name="classroom-sound"
                                class="size-4 accent-primary"
                                :value="option.id"
                                :checked="prefs.som === option.id"
                                @change="setPref('som', option.id)"
                            />
                            {{ option.name }}
                            <span
                                v-if="option.seconds"
                                class="text-xs text-muted-foreground"
                                >{{ option.seconds }} s</span
                            >
                        </label>
                        <Button
                            v-if="option.id !== 'nenhum'"
                            type="button"
                            variant="outline"
                            size="icon-lg"
                            :aria-label="`Ouvir: ${option.name}`"
                            @click="preview(option.id)"
                        >
                            <Play aria-hidden="true" />
                        </Button>
                    </li>
                </ul>
                <div class="flex min-h-11 items-center gap-3">
                    <Label for="pref-volume">Volume</Label>
                    <input
                        id="pref-volume"
                        type="range"
                        min="0"
                        max="1"
                        step="0.05"
                        class="flex-1 accent-primary"
                        :value="prefs.volume"
                        @change="
                            (event: Event) =>
                                setPref(
                                    'volume',
                                    Number(
                                        (event.target as HTMLInputElement)
                                            .value,
                                    ),
                                )
                        "
                    />
                </div>
                <p class="text-xs text-muted-foreground">
                    Os navegadores só deixam tocar som depois de um clique: o
                    som prepara-se ao carregar em «Iniciar». Depois de
                    recarregar a página, aparece «Ativar o som do fim».
                </p>
            </section>
        </div>

        <!-- Frases -->
        <section class="space-y-3" aria-labelledby="pref-phrases">
            <h3 id="pref-phrases" class="text-base font-semibold">Frases</h3>
            <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5">
                    <Label for="pref-phrase-mode">Que frase aparece</Label>
                    <NativeSelect
                        id="pref-phrase-mode"
                        :model-value="prefs.fraseModo"
                        @update:model-value="
                            (value) =>
                                setPref(
                                    'fraseModo',
                                    value as ClassroomPreferences['fraseModo'],
                                )
                        "
                    >
                        <option value="sessao">
                            Uma diferente por sessão (sem repetir as recentes)
                        </option>
                        <option value="dia">A mesma durante o dia</option>
                        <option value="favoritas">Só entre as favoritas</option>
                        <option value="escolhida">Sempre a escolhida</option>
                        <option value="nenhuma">Nenhuma frase</option>
                    </NativeSelect>
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-phrase-rotation"
                        >Durante sessões longas</Label
                    >
                    <NativeSelect
                        id="pref-phrase-rotation"
                        :model-value="prefs.rotacao"
                        @update:model-value="
                            (value) =>
                                setPref(
                                    'rotacao',
                                    Number(
                                        value,
                                    ) as ClassroomPreferences['rotacao'],
                                )
                        "
                    >
                        <option :value="0">
                            A frase mantém-se (recomendado)
                        </option>
                        <option :value="5">
                            Trocar suavemente a cada 5 min
                        </option>
                        <option :value="10">
                            Trocar suavemente a cada 10 min
                        </option>
                    </NativeSelect>
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-phrase-tab">Ver</Label>
                    <NativeSelect
                        id="pref-phrase-tab"
                        :model-value="phraseTab"
                        @update:model-value="
                            (value) => (phraseTab = value as PhraseTab)
                        "
                    >
                        <option
                            v-for="[value, text] in categoryEntries"
                            :key="value"
                            :value="value"
                        >
                            {{ text }}
                        </option>
                        <option value="proprias">As minhas frases</option>
                    </NativeSelect>
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-phrase-search">Procurar</Label>
                    <Input
                        id="pref-phrase-search"
                        v-model="phraseQuery"
                        type="search"
                    />
                </div>
            </div>
            <p
                v-if="removedPhrase"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-1 text-sm"
                role="status"
                data-test="pref-phrase-removed"
            >
                <span>Frase apagada.</span>
                <button
                    ref="undoPhraseButton"
                    type="button"
                    class="inline-flex min-h-11 items-center rounded-md border px-3 text-sm font-medium hover:bg-accent"
                    data-test="pref-phrase-undo"
                    @click="undoPhrase"
                >
                    Anular
                </button>
            </p>
            <ul
                class="max-h-80 divide-y overflow-y-auto rounded-md border"
                data-test="pref-phrase-list"
            >
                <li
                    v-for="phrase in visiblePhrases"
                    :key="phrase.id"
                    class="flex flex-wrap items-center gap-2 px-2 py-1"
                >
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-lg"
                        :aria-pressed="library.fav.includes(phrase.id)"
                        aria-label="Favorita"
                        @click="toggleFavourite(phrase.id)"
                    >
                        <Star
                            aria-hidden="true"
                            :class="
                                library.fav.includes(phrase.id)
                                    ? 'fill-current text-primary'
                                    : 'text-muted-foreground'
                            "
                        />
                    </Button>
                    <span
                        class="min-w-48 flex-1"
                        :class="{
                            'text-muted-foreground line-through':
                                library.ocultas.includes(phrase.id),
                        }"
                        >«{{ phrase.text }}»</span
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="min-h-11"
                        :aria-pressed="isFixed(phrase)"
                        @click="toggleFixed(phrase)"
                    >
                        {{
                            phrase.category === 'encerramento'
                                ? isFixed(phrase)
                                    ? 'Usada sempre no fim'
                                    : 'Usar sempre no fim'
                                : isFixed(phrase)
                                  ? 'Usada sempre'
                                  : 'Usar sempre esta'
                        }}
                    </Button>
                    <Button
                        v-if="phraseTab === 'proprias'"
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="min-h-11"
                        @click="removePhrase(phrase.id)"
                    >
                        Apagar
                    </Button>
                    <Button
                        v-else
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="min-h-11"
                        @click="toggleHidden(phrase.id)"
                    >
                        {{
                            library.ocultas.includes(phrase.id)
                                ? 'Voltar a usar'
                                : 'Não usar'
                        }}
                    </Button>
                </li>
                <li
                    v-if="!visiblePhrases.length"
                    class="px-3 py-3 text-muted-foreground"
                >
                    Nenhuma frase.
                </li>
            </ul>
            <form
                class="flex flex-wrap items-end gap-2"
                @submit.prevent="addPhrase"
            >
                <div class="min-w-60 flex-1 space-y-1.5">
                    <Label for="pref-phrase-new">Uma frase própria</Label>
                    <Input
                        id="pref-phrase-new"
                        v-model="newPhrase"
                        maxlength="300"
                    />
                    <ClassroomPrivacyNote :text="newPhrase" />
                </div>
                <div class="space-y-1.5">
                    <Label for="pref-phrase-new-category">Categoria</Label>
                    <NativeSelect
                        id="pref-phrase-new-category"
                        :model-value="newPhraseCategory"
                        @update:model-value="
                            (value) =>
                                (newPhraseCategory = value as PhraseCategory)
                        "
                    >
                        <option
                            v-for="[value, text] in categoryEntries"
                            :key="value"
                            :value="value"
                        >
                            {{ text }}
                        </option>
                    </NativeSelect>
                </div>
                <Button type="submit" variant="outline">Acrescentar</Button>
            </form>
            <p
                v-if="phraseError"
                class="text-sm text-destructive"
                role="alert"
                data-test="classroom-phrase-error"
            >
                {{ phraseError }}
            </p>
            <p class="text-xs text-muted-foreground">
                Frases originais, exceto as dadas como exemplo pelo responsável
                pelo produto. Nenhuma é citação de autor. As frases são
                projetadas: não escrever nomes de alunos.
            </p>
        </section>
    </div>
</template>

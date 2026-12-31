<script setup lang="ts">
import {
    Check,
    Copy,
    Download,
    Eye,
    FileText,
    Mail,
    RotateCcw,
} from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import {
    composeMessage,
    copyPlainText,
    copyRichText,
    MESSAGE_SUBJECT,
    messageBody,
    replaceSignature,
    SIGNATURE_PLACEHOLDER,
} from '@/components/present-to-school/presentToSchool';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

/**
 * «Apresentar o Lapispro à minha escola» — as duas opções (a sugestão de
 * mensagem e a apresentação institucional), iguais no site público e nas
 * Configurações.
 *
 * FACULTATIVO E SEM RASTO. Nada aqui chama o servidor: a mensagem é montada,
 * alterada e copiada no navegador, em memória (sem `localStorage`), e
 * desaparece ao recarregar. O PDF é um ficheiro estático. Não há registo de
 * quem abriu, copiou ou descarregou, nem de a quem foi enviado — o envio é do
 * professor, pelo canal que escolher.
 */
const props = withDefaults(
    defineProps<{
        /** O endereço público do site (o canónico), para as ligações da mensagem. */
        siteUrl: string;
        pdfUrl: string;
        /** «38 KB», lido do ficheiro no servidor; nulo se não for possível. */
        pdfSize?: string | null;
        /** Na aplicação, o nome da conta: entra já na assinatura dentro da caixa, onde se pode alterar. */
        teacherName?: string | null;
        /** `public`: o tratamento do site público; `app`: o da aplicação. */
        variant?: 'public' | 'app';
        /** O nível dos títulos das secções: 2 debaixo do h1 da página, 3 debaixo de um h2. */
        headingLevel?: 2 | 3;
    }>(),
    { pdfSize: null, teacherName: null, variant: 'public', headingLevel: 2 },
);

const headingTag = computed(() => `h${props.headingLevel}`);

const initialName = (props.teacherName ?? '').trim();
/** A caixa mostra a mensagem inteira, assinatura incluída: o que se vê é o que se copia. */
const initialText = composeMessage(messageBody(props.siteUrl), initialName);

const subject = ref(MESSAGE_SUBJECT);
const text = ref(initialText);
const name = ref(initialName);

/** O campo do nome atualiza a linha da assinatura dentro da caixa. */
watch(name, (next, previous) => {
    text.value = replaceSignature(text.value, previous, next);
});

const messageOpen = ref(false);
const bodyStatus = ref<HTMLElement | null>(null);
const messageHeading = ref<HTMLElement | null>(null);
const bodyField = ref<InstanceType<typeof Textarea> | null>(null);

/**
 * Onde aparece o aviso visível: junto ao botão que o provocou (o cartão, o
 * assunto, o fundo do painel) ou, quando o texto ficou selecionado para cópia
 * manual, logo por baixo da caixa da mensagem — é para lá que vai o foco.
 */
type StatusPlace = 'card' | 'subject' | 'panel' | 'body';
type StatusTone = 'success' | 'warning' | 'error';

const status = ref<{
    text: string;
    where: StatusPlace;
    tone: StatusTone;
} | null>(null);
/**
 * O que o leitor de ecrã anuncia, numa região que existe sempre (a do painel
 * nasceria com ele). Esvazia-se antes de cada aviso para que a mesma frase,
 * repetida, volte a ser lida.
 */
const announcement = ref('');
let statusTimer: ReturnType<typeof setTimeout> | undefined;

const modified = computed(
    () =>
        subject.value !== MESSAGE_SUBJECT ||
        text.value !== initialText ||
        name.value !== initialName,
);

const isPublic = computed(() => props.variant === 'public');

/** No site público, as ações principais usam o azul de agir das páginas públicas. */
const primaryClass = computed(() =>
    isPublic.value
        ? 'rounded-full bg-blue-600 px-5 text-white hover:bg-blue-700 [&_svg]:text-white!'
        : '',
);
const secondaryClass = computed(() =>
    isPublic.value
        ? 'rounded-full border-blue-200 bg-white px-5 text-blue-800 shadow-none hover:border-blue-300 hover:bg-blue-50 hover:text-blue-900'
        : '',
);

/**
 * Um aviso que fica (vazio, nome em falta, falha) deixa de fazer sentido quando
 * o texto ou o assunto mudam: limpa-se. A confirmação simples apaga-se sozinha.
 */
watch([text, subject], () => {
    if (status.value !== null && status.value.tone !== 'success') {
        status.value = null;
    }
});

/** O aviso visível de um lugar, ou nada. */
function statusAt(where: StatusPlace) {
    return status.value?.where === where ? status.value : null;
}

const toneClass: Record<StatusTone, string> = {
    success: 'text-emerald-800 dark:text-emerald-300',
    warning: 'text-foreground',
    error: 'text-foreground',
};

async function announce(
    message: string,
    where: StatusPlace,
    tone: StatusTone = 'success',
): Promise<void> {
    status.value = { text: message, where, tone };
    announcement.value = '';
    clearTimeout(statusTimer);
    // Um intervalo curto (e não só o próximo ciclo) para os leitores de ecrã lerem de novo a mesma frase.
    await new Promise((resolve) => setTimeout(resolve, 50));
    announcement.value = message;

    // Só a confirmação simples se apaga; um aviso ou uma falha ficam até à ação seguinte.
    if (tone === 'success') {
        statusTimer = setTimeout(() => {
            if (status.value?.text === message) {
                status.value = null;
            }
        }, 5000);
    }
}

onBeforeUnmount(() => clearTimeout(statusTimer));

async function toggleMessage(): Promise<void> {
    messageOpen.value = !messageOpen.value;

    if (messageOpen.value) {
        await nextTick();
        messageHeading.value?.focus();
    }
}

function bodyElement(): HTMLTextAreaElement | null {
    return (bodyField.value?.$el ?? null) as HTMLTextAreaElement | null;
}

async function copyMessage(where: 'card' | 'panel'): Promise<void> {
    if (text.value.trim() === '') {
        await announce(
            'A mensagem está vazia. Escreva um texto ou reponha o original.',
            where,
            'error',
        );

        return;
    }

    if (await copyRichText(text.value)) {
        // Copiada, mas ainda com o marcador: diz-se, para não seguir sem nome.
        await announce(
            text.value.includes(SIGNATURE_PLACEHOLDER)
                ? 'Mensagem copiada. Falta o nome na assinatura.'
                : 'Mensagem copiada.',
            where,
            text.value.includes(SIGNATURE_PLACEHOLDER) ? 'warning' : 'success',
        );

        return;
    }

    // Sem área de transferência: abre-se a mensagem com o texto (todo) selecionado.
    messageOpen.value = true;
    await nextTick();
    // Sem deslocar a página para o fim da caixa: é o aviso, por cima dela, que tem de se ver.
    bodyElement()?.focus({ preventScroll: true });
    bodyElement()?.select();
    const announced = announce(
        'Não foi possível copiar automaticamente. O texto da mensagem ficou selecionado: use Ctrl+C, ou mantenha o dedo sobre o texto e escolha Copiar.',
        'body',
        'error',
    );
    await nextTick();
    // «center» e não «nearest»: vindo de cima, «nearest» deixava o aviso colado ao fundo do ecrã,
    // sem nada da caixa selecionada à vista.
    bodyStatus.value?.scrollIntoView?.({ block: 'center' });
    await announced;
}

async function copySubject(): Promise<void> {
    if (subject.value.trim() === '') {
        await announce('O assunto está vazio.', 'subject', 'error');

        return;
    }

    if (await copyPlainText(subject.value.trim())) {
        await announce('Assunto copiado.', 'subject');

        return;
    }

    subjectElement()?.focus();
    subjectElement()?.select();
    await announce(
        'Não foi possível copiar automaticamente. O assunto ficou selecionado: use Ctrl+C, ou mantenha o dedo sobre o texto e escolha Copiar.',
        'subject',
        'error',
    );
}

function subjectElement(): HTMLInputElement | null {
    return document.getElementById('escola-assunto') as HTMLInputElement | null;
}

async function reset(): Promise<void> {
    // O nome primeiro: o observador ainda troca a assinatura, e o texto é reposto a seguir.
    name.value = initialName;
    await nextTick();
    subject.value = MESSAGE_SUBJECT;
    text.value = initialText;
    // O botão fica desativado: o foco segue para a mensagem, em vez de se perder.
    bodyElement()?.focus();
    await announce('Texto original reposto.', 'panel');
}

const legalLinks = [
    { label: 'Segurança e proteção de dados', href: '/seguranca' },
    { label: 'Política de Privacidade', href: '/privacidade' },
    { label: 'Acordo de Tratamento de Dados', href: '/tratamento-de-dados' },
];
</script>

<template>
    <div class="@container space-y-8" data-testid="present-to-school">
        <div class="grid gap-5 @2xl:grid-cols-2">
            <!-- 1. A sugestão de mensagem. -->
            <section
                aria-labelledby="escola-mensagem-titulo"
                class="flex flex-col"
                :class="
                    isPublic
                        ? 'rounded-3xl bg-white p-6 card-soft sm:p-7'
                        : 'rounded-[14px] border border-border bg-card p-5'
                "
            >
                <span
                    aria-hidden="true"
                    class="flex size-11 items-center justify-center rounded-2xl bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-200"
                    :class="{ 'clay-disc': isPublic }"
                >
                    <Mail class="size-5" />
                </span>
                <component
                    :is="headingTag"
                    id="escola-mensagem-titulo"
                    class="mt-4 text-lg font-semibold tracking-tight text-balance"
                >
                    Sugestão de mensagem para a Direção
                </component>
                <p class="mt-2 leading-relaxed text-muted-foreground">
                    Um assunto e um texto que pode adaptar livremente e enviar
                    pelo seu email, com ligações para informação sobre a
                    plataforma e a proteção de dados.
                </p>
                <div class="mt-auto flex flex-wrap gap-3 pt-5">
                    <Button
                        variant="outline"
                        :class="secondaryClass"
                        :aria-expanded="messageOpen"
                        :aria-controls="
                            messageOpen ? 'escola-mensagem' : undefined
                        "
                        data-testid="present-to-school-view"
                        @click="toggleMessage"
                    >
                        <Eye aria-hidden="true" />
                        {{ messageOpen ? 'Ocultar mensagem' : 'Ver mensagem' }}
                    </Button>
                    <Button
                        :class="primaryClass"
                        data-testid="present-to-school-copy"
                        @click="copyMessage('card')"
                    >
                        <Copy aria-hidden="true" />
                        Copiar mensagem
                    </Button>
                </div>
                <p
                    aria-hidden="true"
                    class="mt-3 min-h-5 text-sm"
                    :class="
                        statusAt('card')
                            ? toneClass[statusAt('card')!.tone]
                            : ''
                    "
                    data-testid="present-to-school-card-status"
                >
                    <template v-if="statusAt('card')">
                        <Check
                            v-if="statusAt('card')!.tone === 'success'"
                            aria-hidden="true"
                            class="mr-1 inline size-4 align-[-3px]"
                        />{{ statusAt('card')!.text }}
                    </template>
                </p>
            </section>

            <!-- 2. A apresentação institucional (PDF estático). -->
            <section
                aria-labelledby="escola-pdf-titulo"
                class="flex flex-col"
                :class="
                    isPublic
                        ? 'rounded-3xl bg-white p-6 card-soft sm:p-7'
                        : 'rounded-[14px] border border-border bg-card p-5'
                "
            >
                <span
                    aria-hidden="true"
                    class="flex size-11 items-center justify-center rounded-2xl bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-200"
                    :class="{ 'clay-disc': isPublic }"
                >
                    <FileText class="size-5" />
                </span>
                <component
                    :is="headingTag"
                    id="escola-pdf-titulo"
                    class="mt-4 text-lg font-semibold tracking-tight text-balance"
                >
                    Apresentação institucional
                </component>
                <p class="mt-2 leading-relaxed text-muted-foreground">
                    Uma página A4 sobre as funcionalidades, a segurança e a
                    proteção de dados do Lapispro, para juntar à mensagem ou
                    entregar impressa.
                </p>
                <p class="mt-2 text-sm text-muted-foreground">
                    PDF · 1 página<template v-if="pdfSize">
                        · {{ pdfSize }}</template
                    >
                </p>
                <div class="mt-auto flex flex-wrap gap-3 pt-5">
                    <Button variant="outline" :class="secondaryClass" as-child>
                        <a
                            :href="pdfUrl"
                            target="_blank"
                            rel="noopener"
                            data-testid="present-to-school-preview"
                        >
                            <Eye aria-hidden="true" />
                            Pré-visualizar
                            <span class="sr-only"
                                >(abre num novo separador)</span
                            >
                        </a>
                    </Button>
                    <Button :class="primaryClass" as-child>
                        <a
                            :href="pdfUrl"
                            download
                            data-testid="present-to-school-download"
                        >
                            <Download aria-hidden="true" />
                            Descarregar PDF
                        </a>
                    </Button>
                </div>
                <p class="mt-3 min-h-5" aria-hidden="true"></p>
            </section>
        </div>

        <!-- A mensagem, para ler e adaptar antes de copiar. -->
        <section
            v-if="messageOpen"
            id="escola-mensagem"
            aria-labelledby="escola-mensagem-painel"
            class="space-y-5"
            :class="
                isPublic
                    ? 'rounded-3xl bg-white p-6 card-soft sm:p-8'
                    : 'rounded-[14px] border border-border bg-card p-5'
            "
            data-testid="present-to-school-message"
        >
            <div>
                <component
                    :is="headingTag"
                    id="escola-mensagem-painel"
                    ref="messageHeading"
                    tabindex="-1"
                    class="scroll-mt-28 text-lg font-semibold tracking-tight focus:outline-none"
                >
                    A mensagem
                </component>
                <p class="mt-1 text-sm leading-relaxed text-muted-foreground">
                    Pode alterar livremente o texto antes de o copiar. As
                    alterações ficam apenas nesta página: não são guardadas nem
                    enviadas, e desaparecem ao recarregar ou ao sair.
                </p>
            </div>

            <div class="space-y-2">
                <Label for="escola-assunto">Assunto</Label>
                <div class="flex flex-col gap-2 sm:flex-row">
                    <Input
                        id="escola-assunto"
                        v-model="subject"
                        class="flex-1 pointer-coarse:h-11"
                        data-testid="present-to-school-subject"
                    />
                    <Button
                        variant="outline"
                        :class="secondaryClass"
                        data-testid="present-to-school-copy-subject"
                        @click="copySubject"
                    >
                        <Copy aria-hidden="true" />
                        Copiar assunto
                    </Button>
                </div>
                <p
                    aria-hidden="true"
                    class="min-h-5 text-sm"
                    :class="
                        statusAt('subject')
                            ? toneClass[statusAt('subject')!.tone]
                            : ''
                    "
                    data-testid="present-to-school-subject-status"
                >
                    <template v-if="statusAt('subject')">
                        <Check
                            v-if="statusAt('subject')!.tone === 'success'"
                            aria-hidden="true"
                            class="mr-1 inline size-4 align-[-3px]"
                        />{{ statusAt('subject')!.text }}
                    </template>
                </p>
            </div>

            <div class="space-y-2">
                <Label for="escola-corpo">Mensagem</Label>
                <!-- Entre o rótulo e a caixa: por baixo de uma caixa alta, no telemóvel, o aviso não se via. -->
                <p
                    id="escola-corpo-aviso"
                    ref="bodyStatus"
                    aria-hidden="true"
                    class="scroll-mt-28 text-sm"
                    :class="
                        statusAt('body')
                            ? toneClass[statusAt('body')!.tone]
                            : ''
                    "
                    data-testid="present-to-school-body-status"
                >
                    <template v-if="statusAt('body')">
                        <Check
                            v-if="statusAt('body')!.tone === 'success'"
                            aria-hidden="true"
                            class="mr-1 inline size-4 align-[-3px]"
                        />{{ statusAt('body')!.text }}
                    </template>
                </p>
                <Textarea
                    id="escola-corpo"
                    ref="bodyField"
                    v-model="text"
                    :aria-describedby="
                        statusAt('body') ? 'escola-corpo-aviso' : undefined
                    "
                    rows="18"
                    spellcheck="true"
                    class="min-h-80 leading-relaxed"
                    data-testid="present-to-school-body"
                />
            </div>

            <!-- Só no site público: nas Configurações o nome da conta já vem na caixa. -->
            <div v-if="isPublic" class="space-y-2">
                <Label for="escola-nome">Nome a incluir na assinatura</Label>
                <Input
                    id="escola-nome"
                    v-model="name"
                    :placeholder="SIGNATURE_PLACEHOLDER"
                    autocomplete="name"
                    aria-describedby="escola-nome-ajuda"
                    class="sm:max-w-sm pointer-coarse:h-11"
                    data-testid="present-to-school-name"
                />
                <p id="escola-nome-ajuda" class="text-sm text-muted-foreground">
                    Substitui «{{ SIGNATURE_PLACEHOLDER }}» na última linha da
                    mensagem.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <Button
                    :class="primaryClass"
                    data-testid="present-to-school-copy-panel"
                    @click="copyMessage('panel')"
                >
                    <Copy aria-hidden="true" />
                    Copiar mensagem
                </Button>
                <Button
                    variant="ghost"
                    :disabled="!modified"
                    data-testid="present-to-school-reset"
                    @click="reset"
                >
                    <RotateCcw aria-hidden="true" />
                    Repor o texto original
                </Button>
            </div>
            <p
                aria-hidden="true"
                class="min-h-5 text-sm"
                :class="
                    statusAt('panel') ? toneClass[statusAt('panel')!.tone] : ''
                "
                data-testid="present-to-school-panel-status"
            >
                <template v-if="statusAt('panel')">
                    <Check
                        v-if="statusAt('panel')!.tone === 'success'"
                        aria-hidden="true"
                        class="mr-1 inline size-4 align-[-3px]"
                    />{{ statusAt('panel')!.text }}
                </template>
            </p>
        </section>

        <!-- A nota discreta e as ligações secundárias. -->
        <div class="space-y-3 text-sm leading-relaxed text-muted-foreground">
            <p data-testid="present-to-school-note">
                A utilização destes recursos é facultativa. Qualquer comunicação
                com a Direção é realizada diretamente pelo professor, sem
                intervenção do Lapispro.
            </p>
            <nav aria-label="Documentação legal e de segurança">
                <ul class="flex flex-wrap gap-x-5 gap-y-2">
                    <li v-for="link in legalLinks" :key="link.href">
                        <!-- Num novo separador: quem vai confirmar um documento não perde o texto adaptado. -->
                        <a
                            :href="link.href"
                            target="_blank"
                            rel="noopener"
                            class="inline-flex items-center text-blue-700 underline underline-offset-4 hover:text-blue-800 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none dark:text-blue-300 pointer-coarse:min-h-11"
                        >
                            {{ link.label }}
                            <span class="sr-only"
                                >(abre num novo separador)</span
                            >
                        </a>
                    </li>
                </ul>
            </nav>
        </div>

        <!-- O único anúncio para leitores de ecrã; as confirmações visíveis ficam escondidas deles. -->
        <p
            role="status"
            aria-live="polite"
            class="sr-only"
            data-testid="present-to-school-announcement"
        >
            {{ announcement }}
        </p>
    </div>
</template>

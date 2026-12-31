<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    Check,
    Copy,
    Download,
    Eye,
    FileText,
    Mail,
    RotateCcw,
} from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import {
    composeMessage,
    copyRichText,
    MESSAGE_SUBJECT,
    messageBody,
    SIGNATURE_PLACEHOLDER,
} from '@/components/present-to-school/presentToSchool';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

/**
 * «Apresentar o LÁPISPRO à minha escola» — as duas opções (a sugestão de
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
        /** Na aplicação, o nome da conta — só pré-preenche o campo, que é editável. */
        teacherName?: string | null;
        /** `public`: o tratamento do site público; `app`: o da aplicação. */
        variant?: 'public' | 'app';
        /** O nível dos títulos das secções: 2 debaixo do h1 da página, 3 debaixo de um h2. */
        headingLevel?: 2 | 3;
    }>(),
    { pdfSize: null, teacherName: null, variant: 'public', headingLevel: 2 },
);

const headingTag = computed(() => `h${props.headingLevel}`);

const initialBody = messageBody(props.siteUrl);
const initialName = (props.teacherName ?? '').trim();

const subject = ref(MESSAGE_SUBJECT);
const body = ref(initialBody);
const name = ref(initialName);

const messageOpen = ref(false);
const messageHeading = ref<HTMLElement | null>(null);
const bodyField = ref<InstanceType<typeof Textarea> | null>(null);

/** A confirmação aparece junto ao botão que copiou: no cartão ou no painel da mensagem. */
const status = ref<{
    text: string;
    where: 'card' | 'panel';
    failed: boolean;
} | null>(null);
let statusTimer: ReturnType<typeof setTimeout> | undefined;

const modified = computed(
    () =>
        subject.value !== MESSAGE_SUBJECT ||
        body.value !== initialBody ||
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

function announce(text: string, where: 'card' | 'panel', failed = false): void {
    status.value = { text, where, failed };
    clearTimeout(statusTimer);
    statusTimer = setTimeout(() => {
        status.value = null;
    }, 5000);
}

onBeforeUnmount(() => clearTimeout(statusTimer));

async function toggleMessage(): Promise<void> {
    messageOpen.value = !messageOpen.value;

    if (messageOpen.value) {
        await nextTick();
        messageHeading.value?.focus();
    }
}

async function copyMessage(where: 'card' | 'panel'): Promise<void> {
    const copied = await copyRichText(composeMessage(body.value, name.value));

    if (copied) {
        announce('Mensagem copiada.', where);

        return;
    }

    // Sem área de transferência: abre-se a mensagem com o texto selecionado.
    messageOpen.value = true;
    await nextTick();
    const element = (bodyField.value?.$el ??
        null) as HTMLTextAreaElement | null;
    element?.focus();
    element?.select();
    announce(
        'Não foi possível copiar automaticamente. O texto da mensagem ficou selecionado para copiar.',
        'panel',
        true,
    );
}

async function copySubject(): Promise<void> {
    const copied = await copyRichText(subject.value.trim());

    announce(
        copied
            ? 'Assunto copiado.'
            : 'Não foi possível copiar automaticamente. Selecione o assunto e copie-o.',
        'panel',
        !copied,
    );
}

function reset(): void {
    subject.value = MESSAGE_SUBJECT;
    body.value = initialBody;
    name.value = initialName;
    announce('Texto original reposto.', 'panel');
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
                    Um texto que pode adaptar livremente e enviar pelo seu
                    email, com ligações para a informação sobre a plataforma e a
                    proteção de dados.
                </p>
                <div class="mt-auto flex flex-wrap gap-3 pt-5">
                    <Button
                        variant="outline"
                        :class="secondaryClass"
                        :aria-expanded="messageOpen"
                        aria-controls="escola-mensagem"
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
                    role="status"
                    aria-live="polite"
                    class="mt-3 min-h-5 text-sm"
                    :class="
                        status?.failed
                            ? 'text-foreground'
                            : 'text-emerald-800 dark:text-emerald-300'
                    "
                    data-testid="present-to-school-card-status"
                >
                    <template v-if="status?.where === 'card'">
                        <Check
                            aria-hidden="true"
                            class="mr-1 inline size-4 align-[-3px]"
                        />{{ status.text }}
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
                    proteção de dados do LÁPISPRO, para juntar à mensagem ou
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
                    Pode alterar o texto à vontade antes de o copiar. As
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
                        class="flex-1"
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
            </div>

            <div class="space-y-2">
                <Label for="escola-corpo">Mensagem</Label>
                <Textarea
                    id="escola-corpo"
                    ref="bodyField"
                    v-model="body"
                    rows="18"
                    spellcheck="true"
                    class="min-h-80 leading-relaxed"
                    data-testid="present-to-school-body"
                />
            </div>

            <div class="space-y-2">
                <Label for="escola-nome">Nome que assina a mensagem</Label>
                <Input
                    id="escola-nome"
                    v-model="name"
                    :placeholder="SIGNATURE_PLACEHOLDER"
                    autocomplete="name"
                    aria-describedby="escola-nome-ajuda"
                    class="sm:max-w-sm"
                    data-testid="present-to-school-name"
                />
                <p id="escola-nome-ajuda" class="text-sm text-muted-foreground">
                    Fica na última linha, a seguir a «Com os melhores
                    cumprimentos,». Em branco, a mensagem leva «{{
                        SIGNATURE_PLACEHOLDER
                    }}».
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
                role="status"
                aria-live="polite"
                class="min-h-5 text-sm"
                :class="
                    status?.failed
                        ? 'text-foreground'
                        : 'text-emerald-800 dark:text-emerald-300'
                "
                data-testid="present-to-school-panel-status"
            >
                <template v-if="status?.where === 'panel'">
                    <Check
                        v-if="!status.failed"
                        aria-hidden="true"
                        class="mr-1 inline size-4 align-[-3px]"
                    />{{ status.text }}
                </template>
            </p>
        </section>

        <!-- A nota discreta e as ligações secundárias. -->
        <div class="space-y-3 text-sm leading-relaxed text-muted-foreground">
            <p data-testid="present-to-school-note">
                A utilização destes recursos é facultativa. Qualquer comunicação
                com a Direção é realizada diretamente pelo professor, sem
                intervenção do LÁPISPRO.
            </p>
            <nav aria-label="Documentação legal e de segurança">
                <ul class="flex flex-wrap gap-x-5 gap-y-2">
                    <li v-for="link in legalLinks" :key="link.href">
                        <Link
                            :href="link.href"
                            class="text-blue-700 underline underline-offset-4 hover:text-blue-800 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none dark:text-blue-300"
                        >
                            {{ link.label }}
                        </Link>
                    </li>
                </ul>
            </nav>
        </div>
    </div>
</template>

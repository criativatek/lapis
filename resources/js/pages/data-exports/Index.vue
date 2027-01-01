<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Download, KeyRound, Lock } from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Export = {
    ulid: string;
    created_at: string | null;
    expires_at: string | null;
    ready: boolean;
    evaluation_sheets_omitted: boolean;
    encrypted?: boolean;
    too_big_to_restore?: boolean;
};

const props = withDefaults(
    defineProps<{
        exports: Export[];
        organizationName: string;
        keepsHistory: boolean;
        protectionAvailable?: boolean;
        minPasswordLength?: number;
        restoreLimitLabel?: string;
        /** Só na resposta ao pedido de uma cópia protegida: a chave aparece uma vez. */
        sealed?: {
            recovery_key: string;
            reused: boolean;
            evaluation_sheets_omitted: boolean;
            too_big_to_restore?: boolean;
        } | null;
    }>(),
    { protectionAvailable: true, minPasswordLength: 12, sealed: null },
);

const page = usePage();
const exportError = computed(
    () => (page.props.errors as Record<string, string>)?.export ?? null,
);

// Protected by default: the copy carries data about students, most of them minors.
const form = useForm({
    protect: props.protectionAvailable,
    // Off by default: the photos of students, most of them minors, would travel in the file.
    include_images: false,
    backup_password: '',
    backup_password_confirmation: '',
    recovery_key: '',
});
const reuseKey = ref(false);

function requestExport(): void {
    form.transform((data) =>
        data.protect
            ? {
                  ...data,
                  recovery_key: reuseKey.value ? data.recovery_key : '',
              }
            : { protect: false, include_images: data.include_images },
    ).post('/data-exports', {
        preserveScroll: true,
        // A copy asked for WITHOUT protection: the panel of an earlier protected one must not
        // stay on screen as if it described this file. On a failure it stays (a key not yet saved).
        onSuccess: () => {
            if (!form.protect) {
                sealed.value = null;
            }
        },
        // Emptied by hand, never `form.reset()`: after a success `useForm` makes the values just
        // sent the new defaults, and a reset would put the password back in the fields.
        onFinish: () => {
            form.backup_password = '';
            form.backup_password_confirmation = '';
            form.recovery_key = '';
        },
    });
}

// The key lives only here, in the component: it is taken out of the page props (and so of
// the browser history entry) as soon as it is shown.
const sealed = ref(props.sealed);
const sealedPanel = ref<HTMLElement | null>(null);
const copied = ref<'idle' | 'done' | 'failed'>('idle');

async function showSealed(): Promise<void> {
    if (props.sealed === null) {
        return;
    }

    sealed.value = props.sealed;
    copied.value = 'idle';
    // On the next task: called during the page swap of the POST itself, the history write
    // would wait in Inertia's queue and the key would stay in `history.state`.
    setTimeout(() => router.replaceProp('sealed', null));
    await nextTick();
    sealedPanel.value?.scrollIntoView?.({ block: 'start', behavior: 'smooth' });
    sealedPanel.value?.focus({ preventScroll: true });
}

onMounted(showSealed);
watch(() => props.sealed, showSealed);

async function copyKey(): Promise<void> {
    if (sealed.value === null) {
        return;
    }

    try {
        await navigator.clipboard.writeText(sealed.value.recovery_key);
        copied.value = 'done';
    } catch {
        copied.value = 'failed';
    }
}
</script>

<template>
    <Head title="Exportar os meus dados" />

    <div class="mx-auto w-full max-w-2xl space-y-6 p-4">
        <Heading
            title="Exportar os meus dados"
            :description="`Os dados a que a sua conta tem acesso em ${props.organizationName}, num ficheiro que pode guardar.`"
        />

        <section
            v-if="sealed"
            ref="sealedPanel"
            tabindex="-1"
            class="space-y-3 rounded-lg border border-emerald-300 bg-emerald-50 p-4 text-sm dark:border-emerald-800 dark:bg-emerald-950"
            data-test="recovery-key"
            role="status"
        >
            <h2
                class="flex items-center gap-2 font-medium text-emerald-900 dark:text-emerald-200"
            >
                <KeyRound class="size-4" /> Cópia protegida pronta a transferir
            </h2>
            <template v-if="!sealed.reused">
                <p class="text-emerald-900 dark:text-emerald-200">
                    Guarde esta <strong>chave de recuperação</strong> num sítio
                    seguro, fora do computador onde guarda a cópia (por exemplo,
                    impressa). Se esquecer a palavra-passe, é a única forma de
                    abrir a cópia. Não volta a ser mostrada e o Lapispro não a
                    guarda.
                </p>
                <p
                    class="rounded-md border border-emerald-300 bg-white px-3 py-2 text-center font-mono text-base tracking-wider break-all text-foreground dark:border-emerald-800 dark:bg-background"
                    data-test="recovery-key-value"
                >
                    {{ sealed.recovery_key }}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="copyKey"
                >
                    {{ copied === 'done' ? 'Copiada' : 'Copiar a chave' }}
                </Button>
                <p
                    v-if="copied === 'failed'"
                    class="text-xs text-amber-900 dark:text-amber-200"
                >
                    Não foi possível copiar automaticamente: selecione a chave e
                    copie-a, ou escreva-a à mão.
                </p>
            </template>
            <template v-else>
                <p class="text-emerald-900 dark:text-emerald-200">
                    Esta cópia usa a chave de recuperação que já tinha guardado.
                    Confirme que é esta:
                </p>
                <p
                    class="rounded-md border border-emerald-300 bg-white px-3 py-2 text-center font-mono text-base tracking-wider break-all text-foreground dark:border-emerald-800 dark:bg-background"
                >
                    {{ sealed.recovery_key }}
                </p>
            </template>
            <p class="text-emerald-900 dark:text-emerald-200">
                Para abrir a cópia sem o Lapispro, use o 7-Zip (ou outro
                programa que leia ZIP com AES-256): o ficheiro LEIA-ME.txt,
                dentro da cópia, explica os passos.
                <Link href="/help/data.encrypted-backup" class="underline"
                    >Ver a ajuda</Link
                >.
            </p>
            <p
                v-if="sealed.too_big_to_restore"
                class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200"
                data-test="sealed-too-big"
            >
                Esta cópia é maior do que o que este servidor aceita no restauro
                (até {{ props.restoreLimitLabel }}): não poderá ser reposta pelo
                carregamento do Lapispro. Continua a abrir fora do Lapispro;
                para a poder repor aqui, exporte sem fotografias.
            </p>
            <p
                v-if="sealed.evaluation_sheets_omitted"
                class="text-amber-900 dark:text-amber-200"
            >
                Este ficheiro NÃO inclui o histórico das pautas guardadas nem
                dos momentos de consolidação: não cabia no tamanho que o
                restauro lê.
            </p>
        </section>

        <section class="space-y-4 rounded-lg border border-border p-4">
            <p
                v-if="!props.protectionAvailable"
                class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200"
                data-test="protection-unavailable"
            >
                Neste momento não é possível proteger a cópia com palavra-passe:
                a exportação sai sem proteção.
            </p>
            <p class="text-sm text-muted-foreground">
                Inclui as suas turmas e o que lhes está associado. Não inclui
                trabalho pedagógico de colegas, nem palavra-passe, autenticação
                de dois fatores ou outros dados de acesso à conta.
            </p>

            <div v-if="props.protectionAvailable" class="space-y-3">
                <div class="flex items-start gap-2">
                    <Checkbox
                        id="protect"
                        data-test="protect"
                        :model-value="form.protect"
                        @update:model-value="
                            (checked) => (form.protect = checked === true)
                        "
                    />
                    <Label for="protect" class="leading-snug">
                        Proteger a cópia com uma palavra-passe (recomendado)
                    </Label>
                </div>
                <p
                    v-if="!form.protect"
                    class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200"
                    data-test="unprotected-warning"
                >
                    Sem palavra-passe, quem tiver o ficheiro pode ler tudo o que
                    ele contém sobre os seus alunos.
                </p>
                <div v-else class="space-y-3">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="space-y-1.5">
                            <Label for="backup-password">Palavra-passe</Label>
                            <Input
                                id="backup-password"
                                v-model="form.backup_password"
                                type="password"
                                autocomplete="new-password"
                                :aria-describedby="
                                    form.errors.backup_password
                                        ? 'backup-password-error'
                                        : 'backup-password-hint'
                                "
                            />
                        </div>
                        <div class="space-y-1.5">
                            <Label for="backup-password-confirmation"
                                >Repita a palavra-passe</Label
                            >
                            <Input
                                id="backup-password-confirmation"
                                v-model="form.backup_password_confirmation"
                                type="password"
                                autocomplete="new-password"
                            />
                        </div>
                    </div>
                    <p
                        id="backup-password-hint"
                        class="text-xs text-muted-foreground"
                    >
                        Entre {{ props.minPasswordLength }} e 99 caracteres, sem
                        acentos nem «ç» (para a cópia abrir também no 7-Zip).
                        Uma frase que só conheça é mais segura do que uma
                        palavra curta. O Lapispro não guarda esta palavra-passe:
                        recebe uma chave de recuperação para o caso de a
                        esquecer.
                    </p>
                    <p
                        v-if="form.errors.backup_password"
                        id="backup-password-error"
                        class="text-sm text-destructive"
                    >
                        {{ form.errors.backup_password }}
                    </p>
                    <div class="flex items-start gap-2">
                        <Checkbox
                            id="reuse-key"
                            :model-value="reuseKey"
                            @update:model-value="
                                (checked) => (reuseKey = checked === true)
                            "
                        />
                        <Label for="reuse-key" class="leading-snug font-normal">
                            Usar a chave de recuperação que já guardei de uma
                            cópia anterior
                        </Label>
                    </div>
                    <div v-if="reuseKey" class="space-y-1.5">
                        <p class="text-xs text-muted-foreground">
                            Com a mesma chave em várias cópias, a palavra-passe
                            mais fraca de todas elas abre-as a todas.
                        </p>
                        <Label for="recovery-key">Chave de recuperação</Label>
                        <Input
                            id="recovery-key"
                            v-model="form.recovery_key"
                            autocomplete="off"
                            spellcheck="false"
                            placeholder="XXXXX-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX"
                        />
                        <p
                            v-if="form.errors.recovery_key"
                            class="text-sm text-destructive"
                        >
                            {{ form.errors.recovery_key }}
                        </p>
                    </div>
                </div>
            </div>

            <div class="space-y-2 border-t border-border pt-3">
                <div class="flex items-start gap-2">
                    <Checkbox
                        id="include-images"
                        data-test="include-images"
                        :model-value="form.include_images"
                        @update:model-value="
                            (checked) =>
                                (form.include_images = checked === true)
                        "
                    />
                    <Label
                        for="include-images"
                        class="leading-snug font-normal"
                    >
                        Incluir as fotografias dos alunos inscritos e o logótipo
                        da escola
                    </Label>
                </div>
                <p
                    v-if="form.include_images"
                    class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200"
                    data-test="images-warning"
                >
                    As fotografias dos alunos, muitos deles menores, passam a
                    circular no ficheiro, e o ficheiro fica maior.
                    <template v-if="form.protect"
                        >Vão protegidas com a mesma palavra-passe.</template
                    >
                    <strong v-else
                        >Sem palavra-passe, quem tiver o ficheiro vê as
                        fotografias.</strong
                    >
                    O logótipo só vai se for o responsável da conta.
                </p>
            </div>

            <Button :disabled="form.processing" @click="requestExport">
                <Lock v-if="form.protect" class="size-4" />
                {{
                    form.processing
                        ? 'A preparar…'
                        : form.protect
                          ? 'Pedir exportação protegida'
                          : 'Pedir exportação'
                }}
            </Button>
            <p v-if="exportError" class="text-xs text-red-600">
                {{ exportError }}
            </p>
        </section>

        <section
            v-if="props.exports.length > 0"
            class="space-y-3 rounded-lg border border-border p-4"
        >
            <h2 class="text-sm font-medium">
                {{
                    props.keepsHistory
                        ? 'Exportações recentes'
                        : 'Pronta a transferir'
                }}
            </h2>
            <ul class="divide-y divide-border text-sm">
                <li v-for="item in props.exports" :key="item.ulid" class="py-2">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-muted-foreground">
                            {{ item.created_at }}
                            <span
                                v-if="item.encrypted"
                                class="ml-1 inline-flex items-center gap-1 text-xs text-foreground"
                                ><Lock class="size-3" /> com palavra-passe</span
                            >
                        </span>
                        <a
                            v-if="item.ready"
                            :href="`/data-exports/${item.ulid}`"
                            class="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline"
                        >
                            <Download class="size-4" /> Descarregar
                        </a>
                        <span v-else class="text-xs text-muted-foreground"
                            >expirada</span
                        >
                    </div>
                    <p
                        v-if="item.too_big_to_restore"
                        class="mt-1 rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200"
                        data-test="too-big-to-restore"
                    >
                        Maior do que o que este servidor aceita no restauro (até
                        {{ props.restoreLimitLabel }}): não poderá ser reposta
                        pelo carregamento do Lapispro, mas abre-se fora dele.
                        Para a poder repor aqui, exporte sem fotografias.
                    </p>
                    <p
                        v-if="item.evaluation_sheets_omitted"
                        class="mt-1 rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200"
                        data-test="sheets-omitted"
                    >
                        Este ficheiro NÃO inclui o histórico das pautas
                        guardadas nem dos momentos de consolidação: não cabia no
                        tamanho que o restauro lê. Esses dados continuam na sua
                        conta; o resto restaura-se normalmente. Não o guarde
                        como cópia integral.
                    </p>
                </li>
            </ul>
            <p class="text-xs text-muted-foreground">
                Cada exportação fica disponível durante 24 horas.
            </p>
        </section>
    </div>
</template>

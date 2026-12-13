<script setup lang="ts">
/**
 * «TENS ALTERAÇÕES POR GUARDAR» — o aviso da navegação DENTRO da aplicação.
 *
 * Três saídas, e a segura é a que tem o foco: continuar a editar. «Guardar e
 * continuar» espera pela resposta do servidor com o diálogo bloqueado, e só
 * continua se a gravação foi aceite; se falhar (rede, validação, conflito com
 * outra janela), o diálogo fecha, fica-se onde se estava e o texto continua no
 * editor. Fechar o separador ou recarregar não passa por aqui: aí manda a
 * proteção nativa do browser (`beforeunload`), a única que ele permite.
 *
 * UM SÓ DIÁLOGO PARA A APLICAÇÃO INTEIRA. Nasceu nas Aulas e Sumários (0.158.0),
 * serviu a grelha do trabalho de casa (0.165.0) e, desde a proteção dos
 * formulários de «Educação Especial e Inclusão», vive aqui, fora da pasta das
 * aulas: as palavras por omissão são neutras e cada área diz as suas (`lead`,
 * `consequence`, `savingText`). Quando o que está por guardar não tem uma
 * gravação única (`canSave: false`), ficam só as duas saídas que nunca gravam.
 */
import { Save } from '@lucide/vue';
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';

const props = withDefaults(
    defineProps<{
        open: boolean;
        context: string | null;
        saving: boolean;
        lead?: string | null;
        consequence?: string;
        savingText?: string;
        /** Falso quando não há uma gravação única a oferecer: fica-se ou sai-se, nada se grava daqui. */
        canSave?: boolean;
    }>(),
    {
        lead: null,
        consequence: 'Se continuares sem guardar, perdes o que escreveste.',
        savingText: 'A guardar…',
        canSave: true,
    },
);
const emit = defineEmits<{ stay: []; leave: []; save: [] }>();

const stayButton = ref<InstanceType<typeof Button> | null>(null);

function onOpenChange(value: boolean): void {
    if (!value && !props.saving) {
        emit('stay');
    }
}

watch(
    () => props.open,
    (open) => {
        if (open) {
            setTimeout(
                () =>
                    (stayButton.value?.$el as HTMLElement | undefined)?.focus(),
                0,
            );
        }
    },
);
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogContent
            class="sm:max-w-lg"
            :show-close-button="false"
            data-testid="unsaved-changes-dialog"
            @escape-key-down="
                (event: Event) => saving && event.preventDefault()
            "
        >
            <DialogHeader class="space-y-2">
                <DialogTitle>Tens alterações por guardar</DialogTitle>
                <DialogDescription>
                    <!-- Os espaços vão dentro das interpolações: o compilador apara os que ficam
                         soltos no fim de um `template`, e as palavras colavam-se. -->
                    <template v-if="context"
                        ><template v-if="lead">{{ `${lead} ` }}</template
                        ><strong class="text-foreground">{{ context }}</strong
                        >{{ '. ' }}</template
                    >{{ consequence }}
                </DialogDescription>
            </DialogHeader>
            <p
                v-if="saving"
                role="status"
                class="flex items-center gap-2 text-sm text-muted-foreground"
            >
                <Spinner /> {{ savingText }}
            </p>
            <DialogFooter class="gap-2 sm:gap-2">
                <Button
                    ref="stayButton"
                    type="button"
                    variant="outline"
                    class="min-h-11 sm:min-h-9"
                    :disabled="saving"
                    data-testid="unsaved-stay"
                    @click="emit('stay')"
                >
                    Continuar a editar
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11 text-destructive sm:min-h-9"
                    :disabled="saving"
                    data-testid="unsaved-leave"
                    @click="emit('leave')"
                >
                    Sair sem guardar
                </Button>
                <Button
                    v-if="canSave"
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    :disabled="saving"
                    data-testid="unsaved-save"
                    @click="emit('save')"
                >
                    <Spinner v-if="saving" />
                    <Save v-else class="size-4" aria-hidden="true" />
                    {{ saving ? 'A guardar…' : 'Guardar e continuar' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

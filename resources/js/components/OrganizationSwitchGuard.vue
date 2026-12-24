<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    confirmOrganizationSwitch,
    organizationSwitchPrompt,
    stayInOrganization,
    unsavedWorkMessage,
} from '@/lib/organizationSwitchGuard';

/**
 * O diálogo de «Mudar de organização com trabalho por guardar?» (ver
 * lib/organizationSwitchGuard.ts). Montado uma vez, na pilha de faixas.
 */
onMounted(() => {
    organizationSwitchPrompt.hosts++;
});

onBeforeUnmount(() => {
    organizationSwitchPrompt.hosts--;
    stayInOrganization();
});

const open = computed({
    get: () => organizationSwitchPrompt.open,
    set: (value: boolean) => {
        if (!value) {
            stayInOrganization();
        }
    },
});

const message = computed(() =>
    unsavedWorkMessage(organizationSwitchPrompt.classLabel),
);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Mudar de organização?</DialogTitle>
                <DialogDescription data-test="organization-switch-message">
                    {{ message }}
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11 sm:min-h-9"
                    data-test="organization-switch-stay"
                    @click="stayInOrganization"
                    >Ficar</Button
                >
                <Button
                    type="button"
                    class="min-h-11 sm:min-h-9"
                    data-test="organization-switch-confirm"
                    @click="confirmOrganizationSwitch"
                    >Mudar na mesma</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

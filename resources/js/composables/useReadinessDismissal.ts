import type { Ref } from 'vue';
import { ref, watch } from 'vue';
import { readReadinessDismissed, writeReadinessDismissed } from '@/lib/readinessDismissal';

/**
 * Se a lista «Prepare o ano letivo» está dispensada neste ano letivo, e como a
 * dispensar ou repor. A chave muda com a pessoa, a organização ou o ano: outra
 * chave, outra preferência (um ano novo volta a mostrar a lista).
 */
export function useReadinessDismissal(storageKey: Ref<string>) {
    const dismissed = ref(readReadinessDismissed(storageKey.value));

    watch(storageKey, (key) => {
        dismissed.value = readReadinessDismissed(key);
    });

    function dismiss(): void {
        dismissed.value = true;
        writeReadinessDismissed(storageKey.value, true);
    }

    function restore(): void {
        dismissed.value = false;
        writeReadinessDismissed(storageKey.value, false);
    }

    return { dismissed, dismiss, restore };
}

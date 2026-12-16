import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import type { TimetableActivity } from '@/components/timetable/types';
import { toMinutes, toTime } from '@/lib/weekGrid';
import type { FreeCell } from '@/lib/weekGrid';

/**
 * COPIAR, COLAR E ARRASTAR NA GRELHA (0.276.0). Um só sítio para o que o Horário do Professor e
 * «Horários e apoios» fazem igual: a atividade copiada («área de transferência»), o «Colar aqui» nas
 * horas livres, soltar um bloco numa hora livre e o pedido ao servidor. Não decide nada: quem recusa,
 * versiona ou avisa é o servidor (`MoveTimetableActivity`, `CopyTimetableActivity`).
 *
 * O pedido leva sempre a data de aplicação: hoje, ou o início da semana em consulta quando é futura —
 * nunca o passado, e nunca reescreve o que já aconteceu.
 */

/** As rotas: o Horário usa `move`/`copy`; a área do Acompanhamento, `mover`/`copiar`. */
export function placementUrl(endpoint: string, ulid: string, mode: 'move' | 'copy'): string {
    const portuguese = endpoint.startsWith('/acompanhamento');
    const verb = mode === 'move' ? (portuguese ? 'mover' : 'move') : portuguese ? 'copiar' : 'copy';

    return `${endpoint}/${ulid}/${verb}`;
}

export function useActivityPlacement(options: {
    endpoint: string;
    today: () => string;
    /** A segunda-feira da semana em consulta. */
    weekStart: () => string;
    find: (key: string) => TimetableActivity | undefined;
}) {
    /** A atividade copiada: com ela, cada hora livre passa a «Colar aqui». */
    const clipboard = ref<TimetableActivity | null>(null);

    function effectiveFrom(): string {
        return options.weekStart() > options.today() ? options.weekStart() : options.today();
    }

    function copy(activity: TimetableActivity): void {
        clipboard.value = activity;
    }

    function cancel(): void {
        clipboard.value = null;
    }

    /** O fim de um bloco que começa em `startsAt` e dura o mesmo que a atividade, em minutos. */
    function endMinutes(activity: TimetableActivity, startsAt: string): number {
        return toMinutes(startsAt) + (toMinutes(activity.ends_at) - toMinutes(activity.starts_at));
    }

    function send(activity: TimetableActivity, mode: 'move' | 'copy', cell: FreeCell): void {
        const end = endMinutes(activity, cell.startsAt);
        const endsAt = toTime(end);

        // Uma hora que passa da meia-noite não cabe no dia.
        if (end > 23 * 60 + 59 || endsAt <= cell.startsAt) {
            toast.error('Esta hora não cabe no dia. Escolhe uma hora mais cedo.');

            return;
        }

        router.post(
            placementUrl(options.endpoint, activity.ulid, mode),
            { day_of_week: cell.weekday, starts_at: cell.startsAt, ends_at: endsAt, effective_from: effectiveFrom() },
            {
                preserveScroll: true,
                onError: (errors) => {
                    toast.error(Object.values(errors)[0] ?? 'Não foi possível guardar a mudança.');
                },
            },
        );
    }

    /** «Colar aqui»: copia a atividade copiada para a hora livre escolhida. */
    function pasteAt(cell: FreeCell): void {
        if (clipboard.value !== null) {
            send(clipboard.value, 'copy', cell);
        }
    }

    /** Soltar um bloco numa hora livre: move-o para lá, a partir de hoje. */
    function dropAt(cell: FreeCell, key: string): void {
        const activity = options.find(key);

        if (activity !== undefined) {
            send(activity, 'move', cell);
        }
    }

    // Esc cancela a cópia, em qualquer sítio da página (a menos que um diálogo o tenha apanhado).
    function onKeydown(event: KeyboardEvent): void {
        if (event.key === 'Escape' && clipboard.value !== null && !event.defaultPrevented) {
            cancel();
        }
    }

    onMounted(() => window.addEventListener('keydown', onKeydown));
    onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));

    return { clipboard, copy, cancel, pasteAt, dropAt, effectiveFrom };
}

/**
 * O estado de participação «faltou a tudo» (DEC-RESP-20261224-G), tal como o servidor o diz
 * (App\Services\Assessment\FullAbsence): só existe quando houve falta integral. Aqui só se escreve.
 */
export type FullAbsenceState = 'absent' | 'absent_justified';

/** «Faltou · 0%» quando há resultado, «Faltou» quando não há; sem falta integral, o resultado tal como veio. */
export function withFullAbsence(
    state: FullAbsenceState | null | undefined,
    result: string,
): string {
    if (!state) {
        return result;
    }

    return result === '' || result === '—' ? 'Faltou' : `Faltou · ${result}`;
}

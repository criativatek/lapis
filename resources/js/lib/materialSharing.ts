/**
 * Textos partilhados pela partilha de materiais entre contas (Materials.vue, Material.vue,
 * ShareWithAccountForm.vue): as consequências que as confirmações dizem e a linha de estado que
 * quem enviou lê. As datas chegam do servidor em AAAA-MM-DD (Lisboa).
 */

export function formatDay(iso: string): string {
    const [year, month, day] = iso.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}

/**
 * Retirar. `repeatFrom` só vem para uma partilha que ainda não foi aceite: retirá-la conta na regra
 * de repetição. Depois de aceite, volta-se a partilhar quando se quiser.
 */
export function revokeConsequences(
    repeatFrom: string | null | undefined,
): string[] {
    return repeatFrom
        ? [
              'A partilha é retirada e o conteúdo apagado.',
              `Só poderá voltar a partilhar este elemento com este endereço a partir de ${formatDay(repeatFrom)}.`,
          ]
        : [
              'A partilha é retirada e o conteúdo apagado: sai da lista da outra pessoa.',
              'As cópias que a pessoa já fez continuam a ser dela.',
          ];
}

/** Recusar (e, se escolhido, bloquear). Quem enviou nunca é avisado da recusa. */
export function declineConsequences(
    repeatFrom: string | null | undefined,
    block: boolean,
): string[] {
    const lines = [
        repeatFrom
            ? `Quem enviou só poderá voltar a enviar-lhe este elemento a partir de ${formatDay(repeatFrom)}, e não é avisado de que recusou.`
            : 'Quem enviou não é avisado de que recusou.',
    ];

    if (block) {
        lines.push(
            'Deixa também de receber materiais e convites desta pessoa. Pode desbloqueá-la em Colaboração › Colegas › Pessoas bloqueadas.',
        );
    }

    return lines;
}

/** A linha de estado de uma partilha enviada: até quando espera resposta, ou o estado e a data do envio. */
export function sentStatusLine(row: {
    status_label: string;
    sent_on: string;
    waiting_until?: string | null;
}): string {
    return row.waiting_until
        ? `À espera de resposta até ${formatDay(row.waiting_until)}`
        : `${row.status_label} · enviada a ${formatDay(row.sent_on)}`;
}

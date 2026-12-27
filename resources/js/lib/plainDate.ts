/**
 * Uma data do calendário («2026-11-16», como o servidor a manda) escrita à portuguesa,
 * «16/11/2026». Sem `Date` nem fuso: não há dia que mude. O valor enviado ao servidor
 * continua a ser o ISO.
 */
export function plainDate(iso: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso);

    return match ? `${match[3]}/${match[2]}/${match[1]}` : iso;
}

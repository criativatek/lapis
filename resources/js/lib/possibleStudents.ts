import {
    announceLegalAcceptanceRefusal,
    readLegalAcceptanceRefusal,
} from '@/lib/legalAcceptanceRefusal';

/**
 * «Já existe um aluno parecido?» — os alunos que já existem e se parecem com o que se vai criar.
 * O servidor sugere, nunca decide: dois alunos com o mesmo nome podem ser duas pessoas, e quem o
 * sabe é o professor. Por POST, para o nome do aluno não ficar em endereços nem em registos.
 */
export type PossibleStudent = {
    ulid: string;
    name: string;
    pseudonym: string;
    process_number: string | null;
    origins: { label: string; class_number: number | null }[];
    accompanied: boolean;
    already_in_class: boolean;
    likeness?: 'same' | 'similar';
};

function xsrfToken(): string {
    return decodeURIComponent(
        document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
    );
}

/**
 * Pede os candidatos. `null` quando o pedido falha: quem chama segue em frente, porque o servidor
 * volta a verificar antes de criar (nunca se cria um aluno novo sem esse passo).
 */
export async function findPossibleStudents(
    url: string,
    body: Record<string, string | null>,
): Promise<PossibleStudent[] | null> {
    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(body),
        });

        // As condições de utilização por aceitar: diz-se porquê e onde se resolve (criar, a seguir, também é recusado).
        const refusal = await readLegalAcceptanceRefusal(response);

        if (refusal) {
            announceLegalAcceptanceRefusal(refusal);

            return null;
        }

        if (!response.ok) {
            return null;
        }

        return ((await response.json()) as { data: PossibleStudent[] }).data;
    } catch {
        return null;
    }
}

/** «8.º A — n.º 12 · 8.º B» */
export function describeOrigins(
    student: Pick<PossibleStudent, 'origins'>,
): string {
    return student.origins
        .map((origin) =>
            origin.class_number === null
                ? origin.label
                : `${origin.label} — n.º ${origin.class_number}`,
        )
        .join(' · ');
}

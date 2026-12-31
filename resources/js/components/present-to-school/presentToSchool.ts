/**
 * «Apresentar o LÁPISPRO à minha escola» — a sugestão de mensagem e o que a copia.
 *
 * TUDO ACONTECE NO NAVEGADOR. O texto, as alterações do professor e a cópia
 * nunca vão ao servidor: não há pedido, não há registo e não há envio. A
 * comunicação com a Direção é feita pelo próprio professor, pelo canal que
 * escolher.
 *
 * A minuta é escrita PELO PROFESSOR, na 1.ª pessoa, para a Direção. É texto
 * para outra pessoa ler — não é a aplicação a falar com o professor.
 */

export const SIGNATURE_PLACEHOLDER = '[Nome do docente]';

export const MESSAGE_SUBJECT =
    'Utilização do LÁPISPRO como ferramenta de apoio à atividade docente';

/** As ligações da minuta, pela ordem em que aparecem. */
export function messageLinks(
    siteUrl: string,
): { label: string; url: string }[] {
    const site = siteUrl.replace(/\/+$/, '');

    return [
        { label: 'Apresentação do LÁPISPRO', url: site },
        { label: 'Segurança e proteção de dados', url: `${site}/seguranca` },
        { label: 'Política de Privacidade', url: `${site}/privacidade` },
        {
            label: 'Acordo de Tratamento de Dados',
            url: `${site}/tratamento-de-dados`,
        },
    ];
}

/**
 * O corpo da mensagem até à despedida, sem o nome (que é um campo à parte e
 * entra na cópia por `composeMessage`). Parágrafos separados por uma linha em
 * branco; as ligações uma por linha.
 */
export function messageBody(siteUrl: string): string {
    return [
        'Exmo.(a) Senhor(a) Diretor(a),',
        'No âmbito da minha atividade docente, pretendo utilizar o LÁPISPRO, uma plataforma portuguesa de apoio à organização do trabalho letivo, à avaliação das aprendizagens e ao acompanhamento pedagógico dos alunos.',
        'Com esta ferramenta, procuro melhorar a qualidade da minha prática pedagógica, através de uma análise mais sistemática da evolução das aprendizagens, da identificação atempada de dificuldades e de uma intervenção mais individualizada e fundamentada.',
        'A plataforma foi concebida tendo em consideração os requisitos legais aplicáveis ao tratamento de dados pessoais dos alunos, designadamente os previstos no Regulamento Geral sobre a Proteção de Dados (RGPD), incorporando mecanismos de cifragem, pseudonimização, controlo de acessos e autenticação de dois fatores. A sua utilização individual não implica qualquer encargo financeiro para a escola ou agrupamento.',
        'Neste enquadramento, e tendo presente o disposto no artigo 29.º do RGPD, solicito a anuência da Direção para a utilização do LÁPISPRO no âmbito das minhas funções docentes.',
        [
            'Para melhor conhecimento da plataforma, disponibilizo as seguintes ligações:',
            ...messageLinks(siteUrl).map(
                (link) => `${link.label} — ${link.url}`,
            ),
        ].join('\n'),
        'Com os melhores cumprimentos,',
    ].join('\n\n');
}

/** O nome que fecha a mensagem: o que o professor escreveu ou, em branco, o marcador. */
export function signatureFor(name: string): string {
    return name.trim() === '' ? SIGNATURE_PLACEHOLDER : name.trim();
}

/**
 * A mensagem inteira, como aparece na caixa e como é copiada: o corpo e, na
 * última linha, o nome. A caixa mostra exatamente o que a cópia leva.
 */
export function composeMessage(body: string, name: string): string {
    return `${body.replace(/\s+$/, '')}\n${signatureFor(name)}`;
}

/**
 * Troca o nome da assinatura no texto que o professor pode já ter alterado: a
 * última LINHA igual ao nome anterior passa a ter o novo (uma linha inteira,
 * para um nome curto não apanhar uma letra a meio do texto). Se o professor
 * apagou ou reescreveu a assinatura à mão, o texto fica como está — é dele.
 */
export function replaceSignature(
    text: string,
    previousName: string,
    nextName: string,
): string {
    const previous = signatureFor(previousName);
    const lines = text.split('\n');

    for (let index = lines.length - 1; index >= 0; index--) {
        if (lines[index].trim() === previous) {
            lines[index] = signatureFor(nextName);

            return lines.join('\n');
        }
    }

    return text;
}

function escapeHtml(text: string): string {
    return text
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;');
}

/**
 * A mesma mensagem em HTML, para quem cola num email com formatação (Gmail,
 * Outlook): um parágrafo por bloco, as quebras de linha preservadas e os
 * endereços como ligações. O texto é escapado antes de qualquer marcação — o
 * professor pode ter escrito o que quiser.
 */
export function messageHtml(text: string): string {
    const paragraphs = text
        .replace(/\r\n?/g, '\n')
        .split(/\n{2,}/)
        .map((block) => block.trim())
        .filter((block) => block !== '');

    return paragraphs
        .map((block) => {
            const lines = block.split('\n').map(linkify);

            return `<p style="margin:0 0 1em 0">${lines.join('<br>')}</p>`;
        })
        .join('');
}

/**
 * Os endereços procuram-se no texto CRU e cada pedaço é escapado à parte: um
 * endereço entre «<…>» ou aspas não leva consigo um `&gt;` ou um `&quot;`.
 */
function linkify(line: string): string {
    const pattern = /https?:\/\/[^\s<>"'«»“”‘’]+[^\s<>"'«»“”‘’.,;:!?)]/g;
    let html = '';
    let last = 0;

    for (const match of line.matchAll(pattern)) {
        const url = match[0];
        const start = match.index ?? 0;
        html += escapeHtml(line.slice(last, start));
        html += `<a href="${escapeHtml(url)}">${escapeHtml(url)}</a>`;
        last = start + url.length;
    }

    return html + escapeHtml(line.slice(last));
}

/**
 * Copia o texto para a área de transferência: texto simples e, quando o
 * navegador o permite, também HTML. Devolve se a cópia foi feita; sem acesso à
 * área de transferência, quem chama seleciona o texto para o professor copiar.
 */
export async function copyRichText(text: string): Promise<boolean> {
    const clipboard =
        typeof navigator === 'undefined' ? undefined : navigator.clipboard;

    if (clipboard?.write && typeof ClipboardItem !== 'undefined') {
        try {
            await clipboard.write([
                new ClipboardItem({
                    'text/plain': new Blob([text], { type: 'text/plain' }),
                    'text/html': new Blob([messageHtml(text)], {
                        type: 'text/html',
                    }),
                }),
            ]);

            return true;
        } catch {
            // Alguns navegadores recusam o HTML: tenta-se só o texto.
        }
    }

    if (clipboard?.writeText) {
        try {
            await clipboard.writeText(text);

            return true;
        } catch {
            // Sem permissão: segue para o método antigo.
        }
    }

    return legacyCopy(text);
}

/** Só texto simples (o assunto): sem HTML, que um campo de assunto não usa. */
export async function copyPlainText(text: string): Promise<boolean> {
    const clipboard =
        typeof navigator === 'undefined' ? undefined : navigator.clipboard;

    if (clipboard?.writeText) {
        try {
            await clipboard.writeText(text);

            return true;
        } catch {
            // Sem permissão: segue para o método antigo.
        }
    }

    return legacyCopy(text);
}

/**
 * O método antigo (`execCommand`), para ligações sem HTTPS e navegadores sem a
 * API de área de transferência: só texto simples, a partir de uma caixa
 * temporária fora do ecrã, que é retirada logo a seguir.
 */
function legacyCopy(text: string): boolean {
    if (
        typeof document === 'undefined' ||
        typeof document.execCommand !== 'function'
    ) {
        return false;
    }

    const active =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.top = '-1000px';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();

    let copied = false;

    try {
        copied = document.execCommand('copy');
    } catch {
        copied = false;
    }

    area.remove();
    active?.focus();

    return copied;
}

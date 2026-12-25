/// <reference types="node" />
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * DT-16/D7: o professor é tratado na 3.ª pessoa, de preferência com sujeito
 * subentendido — nunca por «tu» nem por «você».
 *
 * Percorre a árvore inteira, não uma lista de ficheiros: o ecrã
 * (`resources/js`), as mensagens do servidor (`app`), as traduções (`lang`) e
 * as vistas Blade (emails, PDF, impressão). Os comentários ao código ficam de
 * fora, e também os testes e o código gerado.
 *
 * O que é dirigido a outra pessoa está nas exceções, com o leitor: o aluno na
 * autoavaliação (é ele quem lê, e é tratado por «tu»), o modelo de IA nas
 * instruções que lhe são enviadas, e o rascunho que o professor envia a um
 * colega.
 */
const project = resolve(process.cwd());

const roots: { directory: string; extensions: RegExp }[] = [
    { directory: 'resources/js', extensions: /\.(vue|ts)$/ },
    { directory: 'app', extensions: /\.php$/ },
    { directory: 'lang', extensions: /\.(php|json)$/ },
    { directory: 'resources/views', extensions: /\.php$/ },
    // Os artigos do Centro de Ajuda.
    { directory: 'resources/help', extensions: /\.php$/ },
];

/** Código gerado (Wayfinder), tipos e testes: não têm texto para o professor. */
const skipped = /^resources\/js\/(actions|routes|wayfinder)\/|\.d\.ts$|\.test\.ts$/;

/** Ficheiros inteiros que falam com outra pessoa: ficheiro → leitor. */
const otherReaders: Record<string, string> = {
    'resources/js/pages/self-assessments/PublicAccess.vue': 'aluno',
    'resources/js/pages/self-assessments/PublicEdit.vue': 'aluno',
    'resources/js/pages/self-assessments/PublicDone.vue': 'aluno',
    'app/Http/Controllers/PublicSelfAssessmentController.php': 'aluno',
    'app/Services/Assessment/Ai/ClassAnalysisPrompt.php': 'modelo de IA',
    'app/Services/Assessment/Ai/ResultsAnalysisPrompt.php': 'modelo de IA',
    'app/Services/Evidence/Ai/IncidentRewritePrompt.php': 'modelo de IA',
    'app/Services/Help/Ai/HelpAssistantPrompt.php': 'modelo de IA',
    'app/Services/Interventions/Ai/InterventionSuggestionPrompt.php': 'modelo de IA',
    'app/Services/Progress/Ai/FollowupSynthesisPrompt.php': 'modelo de IA',
    'app/Services/Reporting/Writing/WritingPrompt.php': 'modelo de IA',
    'app/Services/Reporting/Writing/WritingGlossary.php': 'modelo de IA',
};

/** Linhas de ficheiros mistos que falam com outra pessoa: [ficheiro, excerto da linha, leitor]. */
const otherReaderLines: [string, string, string][] = [
    ['resources/js/components/SelfAssessmentBlocks.vue', "student: 'É a tua apreciação pessoal", 'aluno'],
    ['resources/js/components/SelfAssessmentReadOnlyNotice.vue', "audience === 'student'", 'aluno'],
    ['resources/js/pages/self-assessments/Links.vue', 'Este cartão é só teu', 'aluno (cartão de acesso)'],
    ['resources/js/pages/self-assessments/Links.vue', 'no computador da escola e escreve o código', 'aluno (cartão de acesso)'],
    ['resources/js/pages/self-assessments/Links.vue', 'e escreve o código</p>', 'aluno (cartão de acesso)'],
    ['app/Support/Assessment/SelfAssessmentAnswerScale.php', "'Escolhe um nível", 'aluno'],
    ['app/Support/Assessment/SelfAssessmentAnswerScale.php', "'Escreve uma percentagem", 'aluno'],
    ['app/Support/Assessment/SelfAssessmentAnswerScale.php', "'Escreve um valor", 'aluno'],
    ['app/Support/Assessment/SelfAssessmentAnswerScale.php', 'Avisa o teu professor', 'aluno'],
    ['app/Support/Assessment/SelfAssessmentAnswerScale.php', "'Indica uma percentagem", 'aluno'],
    ['app/Support/Assessment/SelfAssessmentAnswerScale.php', "'Indica um valor", 'aluno'],
    ['app/Services/Assessment/SelfAssessmentRecorder.php', 'Escolhe um dos níveis da escala', 'aluno'],
    // A pergunta antiga, na 2.ª pessoa: só serve para a reconhecer como vinda do modelo.
    ['app/Support/Assessment/ImprovementPrompt.php', "'O que precisas de melhorar no próximo período?'", 'aluno'],
    // Prefixo de título de secção do CHANGELOG (o que «Novidades» esconde), não texto dirigido a ninguém.
    ['app/Support/Changelog/ChangelogParser.php', "'guardas',", 'código'],
    // As instruções ao modelo de cada modo de escrita; a descrição do modo, que o professor lê, é verificada.
    ['app/Services/Reporting/Writing/WritingMode.php', "self::Clearer => 'Simplifica", 'modelo de IA'],
    ['app/Services/Reporting/Writing/WritingMode.php', "self::Concise => 'Reduz", 'modelo de IA'],
    ['app/Services/Reporting/Writing/WritingMode.php', "self::Pedagogical => 'Aproxima", 'modelo de IA'],
    ['app/Services/Reporting/Writing/WritingMode.php', "self::Formal => 'Usa", 'modelo de IA'],
    ['app/Services/Reporting/Writing/WritingMode.php', "self::Fluent => 'Melhora", 'modelo de IA'],
    ['app/Services/Reporting/Writing/WritingMode.php', "self::SameTone => 'Corrige apenas", 'modelo de IA'],
    ['app/Http/Controllers/Admin/AdminAiController.php', "instruction: 'Responde exclusivamente", 'modelo de IA'],
    // O rascunho que o professor envia, em seu nome, ao diretor de turma.
    ['app/Services/Evidence/Communication/RecordCommunicationDraft.php', "'Para teu conhecimento, '", 'colega'],
    // Sala de Aula: as frases projetadas falam à turma (no plural), não ao professor.
    ['resources/js/classroom/phrases.ts', 'E vocês, para ouvir?', 'turma (frase projetada)'],
    // O texto de origem de uma frase adaptada, guardado como referência; não se mostra.
    ['resources/js/classroom/phrases.ts', "original: 'Guarda contigo", 'referência (não se mostra)'],
];

/** Pronomes e possessivos de «tu» e de «você». */
const pronouns = String.raw`tu|teu|tua|teus|tuas|contigo|você|vocês|(?<=\b(?:para|por|a|de|sem|contra|em)\s)ti`;

/** Presente e conjuntivo de «tu» dos verbos que aparecem em interfaces. */
const present = String.raw`tens|podes|queres|estás|sabes|vês|precisas|consegues|deves|vais|trabalhas|lecionas|pretendes|consideras|possas|tenhas|queiras|estejas|partilhes|percas|esqueças|ficas|confirmas|escolhes|registas|guardas`;

/** Futuro do conjuntivo de «tu» («se indicares», «até confirmares»); em minúscula, para não apanhar apelidos («de Soares»). */
const future = String.raw`(?<=\b(?:[Ss]e|[Qq]uando|[Aa]té|[Ee]nquanto|[Pp]ara|[Ss]em|[Dd]epois de|[Aa]ntes de)\s)\p{Ll}\p{L}*(?:ares|eres|ires)`;
const futureForms = String.raw`confirmares|escolheres|precisares|quiseres|puderes|souberes|tiveres|fizeres|estiveres`;

/** Pretérito de «tu» («registaste», «não o adicionaste»). */
const past = String.raw`registaste|escreveste|observaste|escolheste|adicionaste|cotaste|recebeste|utilizaste|guardaste|confirmaste|indicaste|marcaste|criaste|apagaste|alteraste|abriste|fizeste|disseste|viste|estiveste|tiveste|pediste`;

/**
 * Imperativo de «tu» no início de uma frase (maiúscula depois de aspas, de «>»
 * ou de um ponto). Só verbos que, nesse lugar, não aparecem como descrição na
 * 3.ª pessoa («Volta a ser sugerido», «Descreve o que mudou» ficam).
 */
const sentenceStart = String.raw`Escolhe|Escreve o|Escreve um|Escreve a|Indica|Clica|Carrega no|Carrega o|Carrega a|Seleciona|Preenche o|Revê|Recarrega|Experimenta|Tenta|Usa|Abre-a|Abre-o|Abre cada|Pede primeiro|Pede-a|Copia-o|Copia-a|Cola|Arrasta|Desmarca|Adiciona|Corrige-a|Corrige-o|Descreve brevemente|Descreve a outra|Guarda primeiro|Define primeiro|Cria primeiro|Cria um|Cria uma|Reduz|Move|Avisa|Atribui|Dá um|Dá uma|Passa o|Põe`;

/** O mesmo imperativo, em minúscula, depois de dois pontos ou de um travessão. */
const afterColon = String.raw`escolhe|indica|clica|seleciona|revê|recarrega|experimenta|tenta outra|abre-a|abre-o|abre cada|pede-a|copia-o|copia-a|desmarca|adiciona|corrige-a|reduz|avisa|decide`;

const forms: RegExp[] = [
    // Fora de identificadores (`$tens`, `self::TENS`, `const TENS =`).
    new RegExp(String.raw`(?<![\p{L}\-$:_])(?:${pronouns}|${present}|${futureForms}|${past})(?![\p{L}\-_\[(])(?!\s*=[^=>])`, 'giu'),
    new RegExp(String.raw`(?<![\p{L}\-$:_])(?:${future})(?![\p{L}\-_\[(])`, 'gu'),
    new RegExp(String.raw`(?:(?<=["'\x60>«])|(?<=[.!?]\s+)|^\s*)(?:${sentenceStart})(?![\p{L}-])`, 'gu'),
    new RegExp(String.raw`(?<=[:—–]\s+)(?:${afterColon})(?![\p{L}-])`, 'gu'),
    // Clíticos de «tu» («lembrar-te», «dar-te»).
    /(?<=\p{L})-te(?![\p{L}-])/gu,
];

/** Palavras em -ares/-eres/-ires que não são verbos. */
const notAddress = /^(pares|lugares|escolares|extraescolares|curriculares|intercalares|disciplinares|titulares|regulares|irregulares|patamares|limiares|poderes|deveres|mulheres|prazeres|colheres|militares|familiares|similares|singulares|populares|particulares|modulares|celulares|exemplares|auxiliares|milhares|vulgares|polares)$/iu;

function matchesIn(line: string): string[] {
    return forms.flatMap((form) => line.match(form) ?? []).filter((match) => !notAddress.test(match.trim()));
}

function files(directory: string, extensions: RegExp): string[] {
    const base = resolve(project, directory);

    if (!existsSync(base)) {
        return [];
    }

    return readdirSync(base, { recursive: true, encoding: 'utf-8' })
        .map((file) => `${directory}/${file.replaceAll('\\', '/')}`)
        .filter((file) => extensions.test(file) && !skipped.test(file));
}

/**
 * Tira os comentários, mantendo o número das linhas.
 *
 * Os de linha só contam no início da linha. Os de bloco (`/* … *\/`, `<!-- -->`,
 * `{{-- --}}`) só contam fora de aspas: `'help/articles/*.php'` é texto, não o
 * início de um comentário.
 */
function withoutComments(text: string): string {
    const blank = (chunk: string): string => chunk.replace(/[^\n]/g, ' ');
    const lines = text.replace(/^\s*(?:\/\/|#(?!\[)).*$/gm, blank);
    const closers: [string, string][] = [
        ['/*', '*/'],
        ['<!--', '-->'],
        ['{{--', '--}}'],
    ];
    let result = '';
    let quote: string | null = null;
    let index = 0;

    while (index < lines.length) {
        const character = lines[index];

        if (quote !== null) {
            result += character;

            if (character === '\\') {
                result += lines[index + 1] ?? '';
                index += 2;

                continue;
            }

            // Uma linha nova fecha as aspas simples e duplas, que não atravessam linhas:
            // um apóstrofo solto no texto de um template não engole o resto do ficheiro.
            if (character === quote || (character === '\n' && quote !== '`')) {
                quote = null;
            }

            index += 1;

            continue;
        }

        const opener = closers.find(([open]) => lines.startsWith(open, index));

        if (opener !== undefined) {
            const end = lines.indexOf(opener[1], index + opener[0].length);
            const stop = end === -1 ? lines.length : end + opener[1].length;
            result += blank(lines.slice(index, stop));
            index = stop;

            continue;
        }

        if (character === "'" || character === '"' || character === '`') {
            quote = character;
        }

        result += character;
        index += 1;
    }

    return result;
}

function offenders(): string[] {
    const found: string[] = [];

    for (const { directory, extensions } of roots) {
        for (const file of files(directory, extensions)) {
            if (file in otherReaders) {
                continue;
            }

            withoutComments(readFileSync(resolve(project, file), 'utf-8'))
                .split('\n')
                .forEach((line, index) => {
                    const matches = matchesIn(line);

                    if (matches.length === 0 || otherReaderLines.some(([allowed, excerpt]) => allowed === file && line.includes(excerpt))) {
                        return;
                    }

                    found.push(`${file}:${index + 1} «${matches.join('», «')}»`);
                });
        }
    }

    return found;
}

/** Ler a árvore inteira demora alguns segundos com a bateria completa a correr ao lado. */
const scanning = { timeout: 60_000 };

describe('tratamento do professor em toda a aplicação (DT-16/D7)', () => {
    it('nenhum texto dirigido ao professor usa formas de «tu» nem «você»', scanning, () => {
        expect(offenders()).toEqual([]);
    });

    it('percorre a árvore inteira, não uma amostra', scanning, () => {
        const counted = roots.flatMap(({ directory, extensions }) => files(directory, extensions));

        expect(counted.length).toBeGreaterThan(1000);
        expect(counted).toContain('resources/js/pages/timetable/Index.vue');
        expect(counted).toContain('app/Actions/Timetable/SaveActivitySession.php');
        expect(counted.some((file) => file.startsWith('resources/views/'))).toBe(true);
        expect(counted.some((file) => file.startsWith('lang/'))).toBe(true);
    });

    it('as exceções apontam para ficheiros e linhas que existem', () => {
        for (const file of Object.keys(otherReaders)) {
            expect(existsSync(resolve(project, file)), file).toBe(true);
        }

        for (const [file, excerpt] of otherReaderLines) {
            expect(readFileSync(resolve(project, file), 'utf-8'), `${file}: ${excerpt}`).toContain(excerpt);
        }
    });

    it('um «/*» dentro de aspas não é o início de um comentário', () => {
        const source = "$paths = glob(resource_path('help/articles/*.php'));\n$text = 'Escolhe a turma.';\n/* Escolhe — comentário */";
        const lines = withoutComments(source).split('\n');

        expect(lines[1]).toContain('Escolhe a turma.');
        expect(lines[2].trim()).toBe('');
    });

    it.each([
        'Escolhe primeiro a turma.',
        'Só podes referir uma turma que lecionas.',
        'Ainda não tens registos.',
        'O teu texto continua aqui.',
        'Só você vê esta ligação.',
        'Nada é gravado até confirmares.',
        'Se indicares uma data, o horário termina.',
        'O que registaste em apoios',
        'Já existe uma sessão: escolhe outra data.',
        'O registo deixa de aparecer, para ti e para quem o lia.',
        'Dá um nome a este grupo.',
        'Passa o rato por cima para ver o detalhe.',
        'Se quiser usar uma, cria-a você.',
        'Ficou por guardar — tenta outra vez.',
    ])('apanha «%s»', (sample) => {
        expect(matchesIn(sample)).not.toEqual([]);
    });

    it.each([
        'É preciso escolher primeiro a turma.',
        'Só é possível referir uma turma que leciona.',
        'Já existe uma sessão desta atividade nesse dia.',
        'Neste teste, os lugares escolares são pares.',
        'O professor escreve o sumário. Volta a ser sugerido. Dá acesso ao painel. Abre a Pauta.',
        'Dê um nome a este grupo. Passe o rato por cima.',
        'Ana de Soares e Rui de Pires.',
    ])('deixa passar «%s»', (sample) => {
        expect(matchesIn(sample)).toEqual([]);
    });
});

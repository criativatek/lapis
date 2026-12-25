<?php

namespace App\Services\Assessment\Export;

use App\Services\Assessment\SelfAssessmentReading;
use RuntimeException;

/**
 * A pauta em CSV — a de hoje e a que ficou guardada, pelo mesmo escritor.
 *
 * UM FICHEIRO DE DADOS, NÃO UMA FOTOGRAFIA DO ECRÃ. Ao contrário da impressão,
 * que sai como o professor deixou o ecrã, aqui SAI SEMPRE TUDO: todos os
 * domínios, o quantitativo, as apreciações, o global, a autoavaliação quando o
 * documento a tem, a proposta e a decisão. Os toggles «Mostrar:» são
 * apresentação, vivem só no browser, e um ficheiro que omitisse colunas em
 * silêncio conforme o que estava no ecrã seria uma armadilha para quem o abre
 * uma semana depois.
 *
 * A PROPOSTA E A DECISÃO TÊM COLUNAS SEPARADAS, e isso não é zelo: num ficheiro
 * não há negrito nem itálico, e a distinção que o ecrã faz pela tipografia tem
 * de ser feita aqui pela estrutura. Uma proposta escrita na coluna da nota
 * seria exatamente o que §3.3 proíbe — o sistema a dar por decidido o que o
 * professor ainda não decidiu.
 *
 * O CABEÇALHO DIZ DE QUE PAUTA SE TRATA. Um CSV descarregado perde o contexto
 * no segundo seguinte: a turma, a disciplina, o momento e a data de referência
 * viajam no ficheiro, além do nome dele.
 */
class EvaluationSheetCsvWriter
{
    /** BOM UTF-8, para o Excel em Windows abrir os acentos em vez de mojibake. */
    public const BOM = "\xEF\xBB\xBF";

    public function write(EvaluationSheetDocument $document, CsvDialect $dialect = CsvDialect::Portuguese): string
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new RuntimeException('Não foi possível gerar o ficheiro CSV.');
        }

        foreach ($this->preamble($document) as $line) {
            fputcsv($handle, $line, $dialect->delimiter(), '"', '');
        }

        fputcsv($handle, $this->header($document), $dialect->delimiter(), '"', '');

        foreach ($document->students as $student) {
            fputcsv($handle, $this->row($document, $student, $dialect), $dialect->delimiter(), '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return self::BOM.$csv;
    }

    /**
     * Quem é esta pauta, antes da tabela.
     *
     * NADA AQUI É A HORA ATUAL. Duas exportações seguidas da mesma pauta viva
     * têm de produzir os mesmos bytes; um carimbo de «gerado em» tornaria
     * qualquer comparação entre dois ficheiros num exercício de ignorar a
     * primeira linha. A data que interessa — a do momento — é a do documento.
     *
     * @return list<list<string>>
     */
    protected function preamble(EvaluationSheetDocument $document): array
    {
        $lines = [
            ['Pauta de Avaliação', $document->momentLabel],
            ['Turma', $document->classLabel],
            ['Disciplina', $document->subject],
            ['Ano letivo', $document->academicYear],
            [$document->periodKindLabel, $document->periodLabel],
            ['Âmbito', $document->scopeLabel],
        ];

        if ($document->effectiveAt !== null) {
            $lines[] = ['Data de referência', EvaluationSheetCellText::date($document->effectiveAt)];
        }

        if ($document->isHistorical) {
            $lines[] = ['Pauta guardada em', EvaluationSheetCellText::dateTime($document->keptAt)];

            if ($document->authorName !== null) {
                $lines[] = ['Guardada por', $document->authorName];
            }

            $lines[] = ['Origem dos valores', 'Momento guardado — não reflete alterações posteriores.'];
        }

        $lines[] = [];

        return $lines;
    }

    /**
     * @return list<string>
     */
    protected function header(EvaluationSheetDocument $document): array
    {
        $withSelfAssessment = $document->hasSelfAssessment();
        $header = ['Nº', 'Aluno'];

        foreach ($document->domains as $domain) {
            $name = (string) $domain['name'];
            $header[] = "{$name} — Percentagem";
            // TRÊS COLUNAS, TRÊS AFIRMAÇÕES DIFERENTES. «Apreciação» é o que
            // vale — a decisão do professor quando existe, a proposta quando
            // não —, e as outras duas dizem de onde ela veio. Num ficheiro não
            // há itálico nem negrito, e a distinção que o ecrã faz pela
            // tipografia tem de ser feita aqui pela estrutura (§11).
            $header[] = "{$name} — Apreciação";
            $header[] = "{$name} — Proposta do Lapispro";
            $header[] = "{$name} — Origem da apreciação";

            if ($withSelfAssessment) {
                $header[] = "{$name} — Autoavaliação";
            }
        }

        // O global vem em TRÊS colunas, não nas duas do ecrã, e cada uma com a
        // sua unidade — quem lê «5» num ficheiro não sabe se são 5% ou um 5
        // numa escala de 1 a 5. Exportar mais nunca é o problema; exportar
        // ambíguo é.
        //
        // «Global — Percentagem» é a MESMA leitura que a coluna «Quant.» do
        // ecrã mostra, e a mesma que cada domínio mostra ao lado dela. Foi
        // assim que a divergência apareceu: durante algum tempo a grelha punha
        // o valor na escala nessa coluna quando ele existia, e um «3.000»
        // aparecia no meio de percentagens. O ficheiro estava certo e o ecrã é
        // que não — hoje as duas leituras são uma só.
        $header[] = 'Global — Percentagem';
        $header[] = 'Global — Valor na escala';
        $header[] = 'Global — Nível';

        if ($withSelfAssessment) {
            $header[] = 'Autoavaliação global';
        }

        // DUAS COLUNAS, DUAS COISAS. O que o Lapispro propôs, e o que o
        // professor decidiu. «Origem do nível» diz por palavras qual das duas
        // está preenchida, porque um ficheiro lido meses depois não tem o ecrã
        // ao lado para explicar a diferença.
        $header[] = 'Proposta do Lapispro';
        $header[] = 'Nível atribuído';
        $header[] = 'Origem do nível';

        // O que o toggle «Indicadores de cobertura» assinala no ecrã, dito em
        // texto: onde é que o valor assenta em elementos parciais ou ausentes.
        $header[] = 'Avisos de cobertura';

        if ($document->hasFullAbsence()) {
            $header[] = 'Participação';
        }

        return $header;
    }

    /**
     * @param  array<string, mixed>  $student
     * @return list<string>
     */
    protected function row(EvaluationSheetDocument $document, array $student, CsvDialect $dialect): array
    {
        $withSelfAssessment = $document->hasSelfAssessment();

        /** @var array<int, array<string, mixed>> $studentDomains */
        $studentDomains = $student['domains'] ?? [];
        $byDomainId = [];

        foreach ($studentDomains as $studentDomain) {
            $byDomainId[(int) $studentDomain['domain_id']] = $studentDomain;
        }

        $row = [
            ($student['class_number'] ?? null) === null ? '' : (string) $student['class_number'],
            (string) $student['name'],
        ];

        $warnings = [];

        foreach ($document->domains as $domain) {
            $domainId = (int) $domain['domain_id'];
            $studentDomain = $byDomainId[$domainId] ?? null;

            $row[] = EvaluationSheetCellText::percentage($studentDomain === null ? null : $studentDomain['normalized_value'], $dialect->decimalSeparator());

            $proposed = EvaluationSheetCellText::level($studentDomain);
            $decided = EvaluationSheetCellText::decidedLevel($studentDomain);

            // A apreciação que vale, a proposta sempre preservada ao lado, e a
            // origem dita por palavras — porque um ficheiro lido meses depois
            // não tem o ecrã ao lado para explicar a diferença.
            $row[] = $decided !== '' ? $decided : $proposed;
            $row[] = $proposed;
            $row[] = $decided !== ''
                ? 'Decisão do professor'
                : ($proposed !== '' ? 'Proposta do Lapispro' : '');

            if ($withSelfAssessment) {
                $row[] = SelfAssessmentReading::exportText($studentDomain['self_assessment'] ?? null);
            }

            if ($studentDomain !== null && ($studentDomain['has_coverage_warning'] ?? false) === true) {
                $warnings[] = (string) $domain['name'];
            }
        }

        /** @var array<string, mixed> $overall */
        $overall = $student['overall'];

        $row[] = EvaluationSheetCellText::percentage($overall['normalized_value'], $dialect->decimalSeparator());
        // Só o separador decimal muda; os dígitos são os de sempre.
        $row[] = EvaluationSheetCellText::scaleValue($overall['scale_value'] ?? null, $dialect->decimalSeparator());
        $row[] = EvaluationSheetCellText::level($overall);

        if ($withSelfAssessment) {
            $row[] = SelfAssessmentReading::exportText($student['self_assessment'] ?? null);
        }

        /** @var array<string, mixed>|null $classification */
        $classification = $student['classification'] ?? null;

        $row[] = EvaluationSheetCellText::proposed($classification);
        [$decided, $origin] = EvaluationSheetCellText::decided($classification);
        $row[] = $decided;
        $row[] = $origin;

        if (($overall['has_coverage_warning'] ?? false) === true) {
            array_unshift($warnings, 'Global');
        }

        $row[] = $warnings === [] ? '' : implode('; ', $warnings);

        if ($document->hasFullAbsence()) {
            $row[] = EvaluationSheetCellText::participation($student, $document->domains);
        }

        return $row;
    }
}

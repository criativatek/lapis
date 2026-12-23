<?php

namespace App\Services\Reporting;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\Report;
use App\Models\ReportTone;
use App\Services\Reporting\Narrative\Absence;
use App\Services\Reporting\Narrative\Scope;

/**
 * Everything a composer is allowed to look at, gathered once.
 *
 * A COMPOSER MAY NOT QUERY. It receives this and nothing else — the facts a
 * source already read, the teacher's own statements, the school's letterhead,
 * and what the plan permits. That is what keeps the module's central rule
 * enforceable rather than merely stated: a section cannot compute a result
 * because it cannot reach the database to compute one from (§1, §62).
 *
 * Built once per generation and reused across every section, so a class report
 * with fourteen sections still costs one pass over the read models.
 */
readonly class ReportContext
{
    /**
     * @param  array<string, mixed>  $facts  What a ReportSource read.
     * @param  array<string, mixed>  $identity  The school's letterhead (§39).
     * @param  \DateTimeInterface  $generatedOn  The day this text speaks from (§5).
     */
    public function __construct(
        public Report $report,
        public array $facts,
        public array $identity,
        public ReportCapabilities $capabilities,
        public \DateTimeInterface $generatedOn,
    ) {}

    /**
     * One fact by dotted path — `summary.success.rate`, `domains.0.label`.
     */
    public function fact(string $path, mixed $default = null): mixed
    {
        return data_get($this->facts, $path, $default);
    }

    /** Whether the source found anything to report on at all. */
    public function hasFacts(): bool
    {
        return (bool) ($this->facts['available'] ?? false);
    }

    /**
     * Whether the facts came from a kept photograph rather than live data.
     * Sections that would otherwise say «no momento atual» must not (§30).
     */
    public function readsSnapshot(): bool
    {
        return in_array($this->facts['origin'] ?? null, ['interim_snapshot', 'moment'], true);
    }

    /**
     * Whether this is a report on the «final do ano» moment: read from the facts the source
     * gathered (a moment of another kind answers `not_year_final`), never from a query.
     */
    public function isYearEnd(): bool
    {
        $yearEnd = $this->fact('year_end');

        return is_array($yearEnd) && ($yearEnd['reason'] ?? null) !== 'not_year_final';
    }

    /**
     * One of the teacher's own statements (§8). Absent means unanswered, which
     * is never the same as a neutral answer.
     */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->report->input($key, $default);
    }

    public function tone(): ReportTone
    {
        return $this->report->tone;
    }

    /** Whether this report may put an individual student's name in it (§28). */
    public function namesStudents(): bool
    {
        return $this->report->namesStudents();
    }

    /**
     * Whether a section is permitted here at all — the plan's answer, asked on
     * the server (§4).
     */
    public function allows(SectionKey $key): bool
    {
        $definition = SectionCatalogue::find($this->report->type, $key);

        return $definition !== null && $this->capabilities->allowsSection($definition);
    }

    /**
     * The temporal scope as a LABEL — «2.º Semestre», «Ano letivo até ao
     * momento». Right for a listing column and for a table caption.
     *
     * WRONG INSIDE A SENTENCE. «reporta-se a Ano letivo até ao momento» is
     * what pasting a label into prose produces. Use scopeClause() there (§4).
     */
    public function scopeLabel(): string
    {
        return $this->report->scope_label;
    }

    /**
     * The object of «O presente relatório reporta-se …», with its article and
     * with a real date where the scope has an open end (§4, §5).
     */
    public function scopeClause(): string
    {
        return Scope::clause($this->report, $this->generatedOn);
    }

    /**
     * The same stretch of time as a short adverbial, for sentences further
     * down: «no 2.º Semestre», «no período analisado».
     */
    public function whenClause(): string
    {
        return Scope::shortClause($this->report);
    }

    /**
     * O mesmo advérbio, para uma SECÇÃO ANUAL (registos, medidas, aulas, assiduidade): num relatório do fim
     * do ano a janela é o ano letivo inteiro, por isso «no ano letivo» — nunca «à data deste momento
     * consolidado», que não diz que período de dados se leu. Nos outros relatórios, como antes.
     */
    public function annualWhenClause(): string
    {
        return $this->isYearEnd() ? 'no '.Scope::ACADEMIC_YEAR : $this->whenClause();
    }

    /**
     * O NOME DO PERÍODO DE DADOS DE UMA SECÇÃO ANUAL (registos, medidas, aulas, assiduidade), sem preposição:
     * «ano letivo» num relatório do fim do ano, cuja janela é o ano inteiro (MomentReportBasis::window),
     * e «período analisado» em todos os outros, que ficam como estavam.
     */
    public function annualWindow(): string
    {
        return $this->isYearEnd() ? Scope::ACADEMIC_YEAR : Absence::ANALYSED_PERIOD;
    }

    /**
     * O NOME DO PERÍODO DE UMA SECÇÃO DE LEITURA ESTATÍSTICA: num relatório do fim do ano, o do último
     * período («2.º Semestre») — nunca «período analisado», que sugeriria o ano; nos outros, como antes.
     */
    public function periodWindow(): string
    {
        if (! $this->isYearEnd()) {
            return Absence::ANALYSED_PERIOD;
        }

        $label = $this->fact('period_label') ?? $this->fact('year_end.provenance.period_label');

        return is_string($label) && $label !== '' ? $label : 'último período';
    }
}

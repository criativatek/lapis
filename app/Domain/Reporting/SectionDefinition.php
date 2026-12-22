<?php

namespace App\Domain\Reporting;

/**
 * What one section IS, before any data has been read: its identity, its
 * heading, what a school must be entitled to in order to have it at all, and
 * whether it exists only because the teacher filled something in.
 *
 * Deliberately inert. It holds no data and generates no text — it is what the
 * creation screen offers, what the capability gate reads, and what the composer
 * walks. The content lives in ReportSection rows.
 */
readonly class SectionDefinition
{
    /**
     * @param  string|null  $module  The capability required, or null for Base.
     * @param  bool  $defaultIncluded  Whether it is ticked before the teacher chooses (§45).
     * @param  bool  $needsTeacherInput  Whether it says nothing at all until the teacher speaks (§8).
     * @param  bool  $mayNameStudents  Whether including it can put an individual's name on a class-wide document (§28, §57).
     * @param  bool  $yearEndOnly  Whether it only exists in a report based on a «final do ano» moment: in any other report no row is created for it.
     * @param  bool|null  $yearEndIncluded  Whether it is ticked in a year-end report, when that differs from `$defaultIncluded` (null: the same).
     * @param  string|null  $yearEndHeading  The heading in a year-end report, with `{period}` for the label of the last period (null: the same heading).
     * @param  bool  $periodStatistics  Whether it presents the statistical reading of a period: in a year-end report its text says so, and that it is not the annual continuous assessment.
     */
    public function __construct(
        public SectionKey $key,
        public string $heading,
        public ?string $module = null,
        public bool $defaultIncluded = true,
        public bool $needsTeacherInput = false,
        public bool $mayNameStudents = false,
        public bool $yearEndOnly = false,
        public ?bool $yearEndIncluded = null,
        public ?string $yearEndHeading = null,
        public bool $periodStatistics = false,
    ) {}

    /** Whether it is ticked before the teacher chooses, in a report that is (or is not) a year-end one. */
    public function includedFor(bool $yearEnd): bool
    {
        return $yearEnd ? ($this->yearEndIncluded ?? $this->defaultIncluded) : $this->defaultIncluded;
    }

    /** The heading in a report that is (or is not) a year-end one; `{period}` becomes the period's label. */
    public function headingFor(bool $yearEnd, ?string $periodLabel): string
    {
        if (! $yearEnd || $this->yearEndHeading === null) {
            return $this->heading;
        }

        return str_replace('{period}', $periodLabel ?? 'último período', $this->yearEndHeading);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key->value,
            'heading' => $this->heading,
            'module' => $this->module,
            'default_included' => $this->defaultIncluded,
            'needs_teacher_input' => $this->needsTeacherInput,
            'may_name_students' => $this->mayNameStudents,
            'year_end_only' => $this->yearEndOnly,
            'year_end_included' => $this->yearEndIncluded,
            'year_end_heading' => $this->yearEndHeading,
            'period_statistics' => $this->periodStatistics,
        ];
    }
}

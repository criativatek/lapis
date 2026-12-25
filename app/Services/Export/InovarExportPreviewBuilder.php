<?php

namespace App\Services\Export;

use App\Domain\Export\InovarTemplate;
use App\Models\AcademicPeriod;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ContinuousAssessment;
use App\Services\Assessment\CoverageExplanation;
use App\Services\Assessment\DomainAppreciationDecisions;
use App\Support\Export\InovarColumnMapping;
use App\Support\Export\InovarHeaderName;
use Illuminate\Support\Collection;

/**
 * What would be written, and everything standing in the way of writing it.
 *
 * NOTHING IS CALCULATED HERE. The mentions come from ContinuousResultsSource —
 * the continuous assessment by domain up to the unit being exported, the same
 * reading the Pauta and the Quadro Síntese build on — so what a school uploads
 * to INOVAR is what the teacher already read on screen, and there is no second
 * opinion about anybody's marks.
 *
 * The teacher sees this before anything is filled in, which is the point: a
 * grid that came back subtly wrong would be uploaded, and nobody would find out
 * until the marks were.
 *
 * QUEM É CADA LINHA já não se decide aqui. `InovarStudentMatcher` responde a
 * essa pergunta por confiança — identificador, nome, ou nem um nem outro — e
 * este construtor limita-se a usar a resposta. A separação não é arrumação: o
 * que decide de quem é uma nota é a coisa mais perigosa deste fluxo, e tem de
 * ser legível e testável sozinha.
 */
class InovarExportPreviewBuilder
{
    public function __construct(
        protected InovarCodeResolver $codes,
        protected ClassResultsCalculator $calculator,
        protected CoverageExplanation $coverage,
        protected ContinuousAssessment $continuous,
        protected InovarStudentMatcher $matcher,
        protected DomainAppreciationDecisions $decisions,
    ) {}

    /**
     * @param  array<int, int>  $resolutions  linha da grelha → matrícula que o professor escolheu
     * @param  array<string, int|string>  $columnMappings  coluna da grelha → domínio que o professor escolheu, ou `InovarColumnMapping::IGNORE`
     * @param  bool  $manualMapping  se o ecrã que chama deixa associar colunas à mão; só muda o que a mensagem de bloqueio manda fazer
     * @return array<string, mixed>
     */
    public function build(
        SchoolClass $class,
        AcademicPeriod $period,
        InovarTemplate $template,
        ?InovarExportSource $source = null,
        array $resolutions = [],
        array $columnMappings = [],
        bool $manualMapping = false,
    ): array {
        // A avaliação contínua até esta unidade (product-direction §3.10). Uma
        // fonte à parte só se entrega a quem a queira substituir — nenhum
        // caminho de produção o faz: nem a fotografia de um momento guardado
        // nem o desempenho acumulado são fonte do que se exporta.
        $source ??= new ContinuousResultsSource(
            $class, $period, $this->calculator, $this->coverage, $this->continuous, $this->codes, $this->decisions,
        );

        $enrollments = $this->enrollments($class);

        [$domains, $profileDomains] = $this->domainRows($class, $template, $columnMappings, $manualMapping);
        // QUEM É CADA LINHA é decidido por um serviço próprio, por confiança e
        // não por uma única chave — ver InovarStudentMatcher. O construtor
        // deixa de saber como se reconhece uma pessoa; sabe apenas o que fazer
        // com o que lhe respondem.
        $students = $this->matcher->match($template, $enrollments, $resolutions);
        $values = $this->valueRows($source, $students, $domains);

        $blocking = $this->blockingErrors($students, $domains, $source);
        $warnings = $this->warnings($students, $values, $enrollments);

        return [
            'students' => $students,
            'domains' => $domains,
            // Os domínios do perfil, para o professor associar uma coluna que
            // o Lapispro não soube reconhecer sozinho.
            'profile_domains' => $profileDomains,
            'values' => $values,
            // Os candidatos que o professor pode escolher, para as linhas que
            // lhe são devolvidas por decidir. Uma lista só, para a página
            // inteira: as linhas apontam para ela por id.
            'candidates' => $this->candidates($enrollments),
            'source' => [
                'label' => $source->label(),
                'reference_label' => $source->referenceLabel(),
                // QUE LEITURA se escreve, dita por palavras e pelas unidades que
                // entraram — é o que o ecrã de preparação afirma e o que o
                // registo guarda (§3.10).
                'reading' => $source->reading(),
            ],
            'summary' => [
                'matched_students' => count(array_filter($students, fn (array $row): bool => $row['matched'])),
                'unmatched_students' => count(array_filter($students, fn (array $row): bool => ! $row['matched'])),
                'students_needing_teacher' => count(array_filter($students, fn (array $row): bool => $row['needs_teacher'])),
                'mapped_domains' => count(array_filter($domains, fn (array $row): bool => $row['mapped'])),
                // Por associar: colunas à espera do professor. As que ele
                // mandou não preencher não estão por associar — estão decididas.
                'unmapped_domains' => count(array_filter($domains, fn (array $row): bool => $row['needs_mapping'])),
                'ignored_domains' => count(array_filter($domains, fn (array $row): bool => $row['ignored'])),
                'ready_cells' => count(array_filter($values, fn (array $row): bool => $row['writable'])),
                'partial_coverage' => $this->partialCoverage($values),
                'warnings' => $warnings,
                'blocking_errors' => $blocking,
            ],
        ];
    }

    /**
     * Os alunos desta turma, como uma lista para escolher.
     *
     * O N.º de processo viaja porque é o que distingue dois homónimos numa
     * lista de escolha — e porque, quando o Lapispro não tem nenhum, dizê-lo é
     * a informação de que o professor precisa para perceber a linha.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @return list<array<string, mixed>>
     */
    protected function candidates(Collection $enrollments): array
    {
        return array_values($enrollments->map(fn (Enrollment $enrollment): array => [
            'enrollment_id' => (int) $enrollment->getKey(),
            'class_number' => $enrollment->class_number,
            'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
            'process_number' => $enrollment->student->processNumber(),
        ])->all());
    }

    /**
     * The grid's columns matched to the profile's domains, by their names.
     *
     * EXACT, after `InovarHeaderName::normalize` (accents, case, spaces and
     * punctuation) — never fuzzy. A column is matched on its own only when
     * EXACTLY ONE domain of the profile has that name, and no other column
     * claims the same domain. Anything else — none, several, or a rival column —
     * is a question for the teacher, who maps it to a domain or tells the
     * Lapispro to leave it alone. Until every such column is answered the
     * export is blocked.
     *
     * THE ANSWER IS NOT TRUSTED. A mapping only counts if it points at a domain
     * OF THIS CLASS'S PROFILE, a domain is taken by at most one column, and the
     * column is one that really was left open by the file. Whatever fails that
     * is dropped and the column stays open, with the reason.
     *
     * @param  array<string, int|string>  $mappings
     * @param  bool  $manualMapping  se o ecrã oferece a associação manual
     * @return array{0: list<array<string, mixed>>, 1: list<array{id: int, name: string}>}
     */
    protected function domainRows(SchoolClass $class, InovarTemplate $template, array $mappings, bool $manualMapping = false): array
    {
        $version = $class->profileVersion;
        $domainIds = $version === null ? collect() : $version->domains()->pluck('domain_id');

        /** @var array<int, Domain> $profile */
        $profile = [];
        /** @var array<string, list<Domain>> $byName */
        $byName = [];

        foreach (Domain::whereIn('id', $domainIds)->orderBy('name')->get() as $domain) {
            $profile[(int) $domain->id] = $domain;
            $key = InovarHeaderName::normalize($domain->name);

            if ($key !== null) {
                $byName[$key][] = $domain;
            }
        }

        // PASS 1 — what the names alone say.
        /** @var array<string, Domain> $named */
        $named = [];
        /** @var array<string, string> $open the columns the names leave open → why */
        $open = [];
        /** @var array<int, list<string>> $claims */
        $claims = [];

        foreach ($template->domainColumns as $column => $header) {
            $key = InovarHeaderName::normalize($header);
            $found = $key === null ? [] : ($byName[$key] ?? []);

            if (count($found) === 1) {
                $named[$column] = $found[0];
                $claims[(int) $found[0]->id][] = $column;
            } elseif ($found === []) {
                $open[$column] = "A coluna «{$header}» ({$column}) não corresponde a nenhum domínio do perfil desta turma.";
            } else {
                $open[$column] = "A coluna «{$header}» ({$column}) corresponde a mais do que um domínio do perfil desta turma.";
            }
        }

        // Two columns with the same name would both fill the same domain: neither
        // is taken on trust.
        foreach ($claims as $domainId => $columns) {
            if (count($columns) < 2) {
                continue;
            }

            foreach ($columns as $column) {
                unset($named[$column]);
                $open[$column] = "A coluna «{$template->domainColumns[$column]}» ({$column}) tem o mesmo nome que outra coluna da grelha, e as duas corresponderiam ao domínio «{$profile[$domainId]->name}».";
            }
        }

        // PASS 2 — what the teacher said, checked against all of the above.
        $takenByName = [];

        foreach ($named as $domain) {
            $takenByName[(int) $domain->id] = true;
        }

        $chosen = [];
        $wanted = [];

        foreach ($open as $column => $reason) {
            $choice = $mappings[$column] ?? null;

            if (is_int($choice)) {
                $wanted[$choice][] = $column;
            }
        }

        foreach ($open as $column => $reason) {
            $choice = $mappings[$column] ?? null;

            if ($choice === InovarColumnMapping::IGNORE) {
                $chosen[$column] = InovarColumnMapping::IGNORE;
            } elseif (is_int($choice)) {
                if (! isset($profile[$choice])) {
                    $open[$column] = $reason.' A associação escolhida não é um domínio do perfil desta turma.';
                } elseif (isset($takenByName[$choice]) || count($wanted[$choice]) > 1) {
                    $open[$column] = $reason.' O domínio escolhido já está associado a outra coluna: cada domínio só pode ter uma.';
                } else {
                    $chosen[$column] = $choice;
                }
            }
        }

        $rows = [];

        foreach ($template->domainColumns as $column => $header) {
            $domain = $named[$column] ?? (isset($chosen[$column]) && is_int($chosen[$column]) ? $profile[$chosen[$column]] : null);
            $ignored = ($chosen[$column] ?? null) === InovarColumnMapping::IGNORE;
            $needsMapping = $domain === null && ! $ignored;

            $rows[] = [
                'inovar_column' => $column,
                'inovar_header' => $header,
                'lapis_domain' => $domain?->name,
                'lapis_domain_id' => $domain?->id,
                'mapped' => $domain !== null,
                'ignored' => $ignored,
                'needs_mapping' => $needsMapping,
                'mapped_by_teacher' => $domain !== null && ! isset($named[$column]),
                'issues' => $needsMapping
                    ? [$open[$column].($manualMapping
                        ? ' Associe-a a um domínio ou escolha «Não preencher esta coluna» antes de exportar.'
                        : ' Para a associar manualmente, prepare a exportação a partir da Pauta de Avaliação.')]
                    : [],
            ];
        }

        return [
            $rows,
            array_values(array_map(
                fn (Domain $domain): array => ['id' => (int) $domain->id, 'name' => (string) $domain->name],
                $profile,
            )),
        ];
    }

    // Quem é cada linha da grelha mudou de casa: vive em InovarStudentMatcher,
    // que responde por confiança em vez de por uma única chave. O N.º de
    // processo deixou de ser requisito — passou a ser um sinal forte entre
    // outros —, e por isso também desapareceu daqui a lista de alunos «sem N.º
    // de processo»: já não é uma coisa que impeça uma exportação (§29).

    /**
     * One row per (matched student × mapped domain): the band, its INOVAR code,
     * and whether the cell can be written.
     *
     * @param  list<array<string, mixed>>  $students
     * @param  list<array<string, mixed>>  $domains
     * @return list<array<string, mixed>>
     */
    protected function valueRows(InovarExportSource $source, array $students, array $domains): array
    {
        // Whatever the source is, it answers the same question: for this
        // enrolment and this domain, which mention, which code, and why was it
        // partial. The builder never asks how it knows.
        $cells = $source->cells();

        $rows = [];

        foreach ($students as $student) {
            if (! $student['matched']) {
                continue;
            }

            foreach ($domains as $domain) {
                if (! $domain['mapped']) {
                    continue;
                }

                $cell = $cells[$student['enrollment_id']][$domain['lapis_domain_id']] ?? null;
                $code = $cell['inovar_code'] ?? null;

                $rows[] = [
                    'row' => $student['row'],
                    'column' => $domain['inovar_column'],
                    'student' => $student['display_name'],
                    'enrollment_id' => (int) $student['enrollment_id'],
                    'domain' => $domain['lapis_domain'],
                    'domain_id' => (int) $domain['lapis_domain_id'],
                    'qualitative_band' => $cell['band_label'] ?? null,
                    'inovar_code' => $code,
                    // Se aquela menção é a DECISÃO do professor sobre o domínio
                    // ou a leitura do Lapispro. Não muda o que é escrito — muda
                    // o que o ecrã de preparação diz sobre a célula.
                    'decided_by_teacher' => (bool) ($cell['decided_by_teacher'] ?? false),
                    // De que decisão se trata: a final do ano ou a de período.
                    'decision_kind' => $cell['decision_kind'] ?? null,
                    'coverage_warning' => (bool) ($cell['coverage_warning'] ?? false),
                    // The elements the engine itself named as the reason: their
                    // instrument, its date and the state that was RECORDED
                    // against them. Never a state inferred from a missing score
                    // — a cell nobody has graded yet says nothing about whether
                    // anybody was there.
                    'coverage_elements' => $cell['coverage_elements'] ?? [],
                    // As unidades formais cujo resultado entrou nesta banda.
                    'units' => $cell['units'] ?? [],
                    // No mention is no mark. The cell is left exactly as the
                    // grid had it — never an F, never a zero (§10).
                    'writable' => $code !== null,
                    // D-6: «Faltou» ao lado da menção (ou da célula por preencher). Não muda o que se escreve.
                    'full_absence' => isset($cell['full_absence']) ? (string) $cell['full_absence'] : null,
                ];
            }
        }

        return $rows;
    }

    // Reading the mentions and resolving a band's code lives in the source
    // (ContinuousResultsSource). The builder never asks how it knows.

    /**
     * O QUE IMPEDE A EXPORTAÇÃO DE AVANÇAR — e apenas isso.
     *
     * TRÊS COISAS, e nenhuma delas é «falta informação». Uma coluna que não
     * corresponde, sem ambiguidade, a um só domínio — e que o professor ainda
     * não associou nem mandou deixar —, uma escala sem correspondência INOVAR, e
     * um ficheiro com o mesmo N.º de processo repetido: escrever neles seria
     * escrever no sítio errado. A coluna resolve-se com a escolha do professor
     * (associar ou «não preencher»); os outros dois, com nenhuma.
     *
     * UMA LINHA POR IDENTIFICAR NÃO ESTÁ AQUI, e é uma mudança deliberada. Uma
     * correspondência provável ou ambígua é uma PERGUNTA ao professor, e a
     * exportação espera pela resposta dela noutro sítio (`needsTeacher`) —
     * chamar-lhe erro seria dizer que alguém se enganou quando ninguém se
     * enganou. E uma linha sem correspondência nenhuma não impede nada: fica em
     * branco, que é o resultado correto para um aluno que não é desta turma.
     *
     * O N.º DE PROCESSO DEIXOU DE SER REQUISITO. Uma turma escrita à mão não
     * tem nenhum, e bloquear a exportação inteira por causa disso era exigir
     * uma informação que a escola já tem no ficheiro que acabou de carregar
     * (§29).
     *
     * @param  list<array<string, mixed>>  $students
     * @param  list<array<string, mixed>>  $domains
     * @return list<string>
     */
    protected function blockingErrors(array $students, array $domains, InovarExportSource $source): array
    {
        $errors = [];

        foreach ($students as $student) {
            if (($student['blocking'] ?? false) !== true) {
                continue;
            }

            foreach ($student['reasons'] as $reason) {
                $errors[] = $reason;
            }
        }

        foreach ($domains as $domain) {
            foreach ($domain['issues'] as $issue) {
                $errors[] = $issue;
            }
        }

        if (! $source->isExportable()) {
            $missing = $source->missingBands();

            $errors[] = $missing === []
                ? 'A escala de classificação desta turma não tem correspondência INOVAR configurada.'
                : 'Esta escala não tem correspondência INOVAR configurada para todas as menções: '.implode(', ', $missing).'.';
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  list<array<string, mixed>>  $students
     * @param  list<array<string, mixed>>  $values
     * @param  Collection<int, Enrollment>  $enrollments
     * @return list<string>
     */
    protected function warnings(array $students, array $values, Collection $enrollments): array
    {
        $warnings = [];

        // A PERGUNTA POR RESPONDER, dita primeiro: é a única coisa aqui que
        // ainda espera pelo professor, e a que decide se a exportação avança.
        $pending = count(array_filter($students, fn (array $row): bool => $row['needs_teacher']));

        if ($pending > 0) {
            $warnings[] = $pending === 1
                ? '1 linha da grelha ainda não tem o aluno confirmado.'
                : "{$pending} linhas da grelha ainda não têm o aluno confirmado.";
        }

        // Alunos DESTA TURMA que nenhuma linha da grelha reclamou. Não é um
        // erro — a grelha da escola pode ser de outra disciplina ou estar
        // incompleta —, mas é a informação que um professor quer ver antes de
        // exportar, porque significa que esse aluno não leva nota nenhuma.
        // SÓ QUEM AINDA ESTÁ NA TURMA: um aluno que saiu, foi transferido ou
        // concluiu não costuma constar da grelha da escola, e avisar que «não
        // leva menção» seria ruído no momento em que o professor confere quem
        // falta. Continua a poder ser reconhecido, se a grelha o trouxer.
        $claimed = array_filter(array_column($students, 'enrollment_id'), fn (?int $id): bool => $id !== null);
        $missing = [];

        foreach ($enrollments as $enrollment) {
            if (! $enrollment->status->isCurrent()) {
                continue;
            }

            if (! in_array((int) $enrollment->getKey(), $claimed, true)) {
                $missing[] = optional($enrollment->student->identity)->display_name ?? '(sem identidade)';
            }
        }

        if ($missing !== []) {
            $warnings[] = count($missing) === 1
                ? "{$missing[0]} não tem linha nesta grelha e por isso não leva nenhuma menção."
                : count($missing).' alunos não têm linha nesta grelha e por isso não levam menção nenhuma: '.implode(', ', $missing).'.';
        }

        $partial = count(array_filter($values, fn (array $row): bool => $row['writable'] && $row['coverage_warning']));

        if ($partial > 0) {
            // «1 resultado foi», «4 resultados foram» — a teacher reading «1
            // menções» learns that nobody read the sentence.
            $warnings[] = $partial === 1
                ? '1 resultado foi calculado com informação parcial.'
                : "{$partial} resultados foram calculados com informação parcial.";
        }

        $blank = count(array_filter($values, fn (array $row): bool => ! $row['writable']));

        if ($blank > 0) {
            $warnings[] = $blank === 1
                ? '1 célula fica por preencher por não haver menção — nunca é preenchida com Fraco.'
                : "{$blank} células ficam por preencher por não haver menção — nunca são preenchidas com Fraco.";
        }

        return $warnings;
    }

    /**
     * Which results were partial, whose they are, and what is behind each.
     *
     * One entry per (student, domain) that will be written from partial
     * evidence — a value that exists and rests on less than everything that was
     * expected. A cell with no mention at all is not here: there is nothing for
     * the coverage to be partial OF.
     *
     * @param  list<array<string, mixed>>  $values
     * @return list<array<string, mixed>>
     */
    protected function partialCoverage(array $values): array
    {
        $rows = [];

        foreach ($values as $value) {
            if (! $value['writable'] || ! $value['coverage_warning']) {
                continue;
            }

            $rows[] = [
                'student' => $value['student'],
                'domain' => $value['domain'],
                // Already grouped by instrument and carrying its date: a student
                // absent from a three-question test is one occurrence, not three.
                'elements' => $value['coverage_elements'],
            ];
        }

        return $rows;
    }

    /**
     * @return Collection<int, Enrollment>
     */
    protected function enrollments(SchoolClass $class): Collection
    {
        return Enrollment::query()
            ->where('class_id', $class->id)
            ->with('student.identity')
            ->inClassOrder()
            ->get();
    }
}

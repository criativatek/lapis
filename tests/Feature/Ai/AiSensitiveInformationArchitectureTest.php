<?php

namespace Tests\Feature\Ai;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * CLINICAL AND SPECIALLY SENSITIVE INFORMATION CANNOT REACH AN ENGINE BY
 * ARCHITECTURE, NOT BY A TEACHER'S ATTENTION.
 *
 * `AiContext` already makes it impossible to dump a record into a prompt. What it
 * cannot stop is a context that NAMES the wrong field: a measure's designation, an
 * objective, an accompaniment, a pedagogical profile. Those are application
 * data, not free text, and they reveal a need as surely as a diagnosis does. So
 * this test reads every file that builds AI content and fails when one of them
 * reaches for a model, a service or a column of the special-education,
 * accompaniment, collaboration, notebook or measures areas — including the
 * STRUCTURED data that reveals them indirectly (a measure's name, a legal level,
 * an adaptation of the assessment process).
 *
 * The only door is `MeasureDisclosure`, which classifies every catalogue item
 * (see `MeasureDisclosureTest`). A file that needs something else from those
 * areas has to be added to an allowlist below, in review, with the reason.
 *
 * COMMENTS ARE STRIPPED BEFORE SCANNING: a docblock that explains what is NOT
 * sent has to be able to say its name. Plain token scanning, like
 * `AiArchitectureTest` — deliberately not static analysis.
 */
class AiSensitiveInformationArchitectureTest extends TestCase
{
    /**
     * Model name patterns that belong to the special-education, accompaniment,
     * collaboration, notebook, objectives, pedagogical-profile and measures
     * areas.
     */
    private const SENSITIVE_MODEL_PATTERN = '/(Accompaniment|Goal|Collaboration|Pedagogical|Notebook|Intervention|Measure|Adaptation|Characteris|LegalMapping|CatalogueFamily|EvidenceRecord|RecordFollowup)/';

    /**
     * The models inside that pattern that an AI context may name, and why.
     *
     * `InterventionPurpose` is the teacher's own choice of what a suggestion is
     * FOR (recuperação, consolidação, melhoria): a pedagogical intent, not a
     * need.
     */
    private const MODEL_ALLOWED = [
        'InterventionPurpose',
    ];

    /** Namespaces of services and actions that read those areas. */
    private const SENSITIVE_NAMESPACES = [
        'App\\Services\\Accompaniment\\',
        'App\\Services\\Characterisation\\',
        'App\\Services\\Collaboration\\',
        'App\\Services\\Interventions\\',
        'App\\Support\\Accompaniment\\',
        'App\\Support\\Interventions\\',
        'App\\Actions\\Accompaniments\\',
        'App\\Actions\\Interventions\\',
        'App\\Actions\\Characterisation\\',
        'App\\Actions\\Collaboration\\',
    ];

    /**
     * Columns and keys that carry what a measure is, why it exists, how it is
     * framed in law, or what it is for. A context that reads one of these as a
     * string is reading the thing itself and not a classification of it.
     */
    private const SENSITIVE_KEYS = [
        'objective', 'motive', 'tracking_indicator', 'frequency', 'strategy_label', 'intervention_type',
        'intervention_type_label', 'support_measure_code', 'support_measure_level', 'evaluation_adaptation_code',
        'legal_mapping_source', 'legal_framework_code', 'type_code', 'diagnosis', 'diagnostic', 'needs',
        'pedagogical_profile', 'goal', 'goals', 'notebook', 'collaboration', 'accompaniment',
    ];

    /**
     * File → the keys it is allowed to name, and why. Each entry is a file that
     * names the word without READING it from a record.
     *
     * @var array<string, list<string>>
     */
    private const KEY_ALLOWED = [
        // The three fields of what the ENGINE ANSWERS: a suggestion's own
        // objective, frequency and indicator, parsed from the reply. Nothing
        // here is read from a stored intervention.
        'app/Services/Interventions/Ai/StrategySuggestion.php' => ['objective', 'frequency', 'tracking_indicator'],
        // Lists of words an ANSWER may not introduce (an invented diagnosis).
        'app/Services/Evidence/Ai/IncidentRewriteGuard.php' => ['diagnostic'],
        'app/Services/Reporting/Writing/RewriteGuard.php' => ['diagnostic'],
    ];

    #[Test]
    public function no_ai_context_reaches_for_a_model_of_the_sensitive_areas(): void
    {
        $offenders = [];

        foreach ($this->aiFiles() as $path => $code) {
            foreach ($this->importedModels($code) as $model) {
                if (preg_match(self::SENSITIVE_MODEL_PATTERN, $model) === 1 && ! in_array($model, self::MODEL_ALLOWED, strict: true)) {
                    $offenders[] = "{$path} uses App\\Models\\{$model}";
                }
            }
        }

        $this->assertSame([], $offenders, "An AI context must not touch the sensitive areas. Offenders:\n".implode("\n", $offenders));
    }

    #[Test]
    public function no_ai_context_reaches_for_a_service_of_the_sensitive_areas(): void
    {
        $offenders = [];

        foreach ($this->aiFiles() as $path => $code) {
            foreach (self::SENSITIVE_NAMESPACES as $namespace) {
                if (! str_contains($code, $namespace)) {
                    continue;
                }

                // A feature's own `Ai` namespace is itself, not a dependency
                // (`App\Services\Interventions\Ai\…` imports its siblings).
                $own = $namespace.'Ai\\';
                $stripped = (string) preg_replace('/namespace\s+[^;]+;/', '', str_replace($own, '', $code));

                if (str_contains($stripped, $namespace)) {
                    $offenders[] = "{$path} uses {$namespace}";
                }
            }
        }

        $this->assertSame([], $offenders, "An AI context must not touch the sensitive areas. Offenders:\n".implode("\n", $offenders));
    }

    #[Test]
    public function no_ai_context_reads_a_column_that_names_what_a_measure_is(): void
    {
        $offenders = [];

        foreach ($this->aiFiles() as $path => $code) {
            foreach ($this->stringLiterals($code) as $literal) {
                if (in_array($literal, self::SENSITIVE_KEYS, strict: true) && ! in_array($literal, self::KEY_ALLOWED[$path] ?? [], strict: true)) {
                    $offenders[] = "{$path} reads «{$literal}»";
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "A context may be handed what `MeasureDisclosure` decided, never the column itself. Offenders:\n".implode("\n", $offenders),
        );
    }

    /**
     * The scan has to be looking at something. A move that emptied the list of
     * files would turn the three tests above into ones that always pass.
     */
    #[Test]
    public function the_scan_covers_every_known_ai_context(): void
    {
        $paths = array_keys($this->aiFiles());

        foreach ([
            'app/Services/Progress/Ai/FollowupContext.php',
            'app/Services/Interventions/Ai/InterventionStrategySuggester.php',
            'app/Services/Assessment/Ai/ClassAnalysisContext.php',
            'app/Services/Assessment/Ai/ResultsAnalysisContext.php',
            'app/Services/Help/Ai/HelpAssistant.php',
            'app/Services/Evidence/Ai/IncidentDescriptionAssistant.php',
            'app/Services/Reporting/Writing/ReportWritingAssistant.php',
            'app/Services/Ai/Gateway/AiGateway.php',
        ] as $expected) {
            $this->assertContains($expected, $paths, "{$expected} is not scanned.");
        }
    }

    /**
     * REPORT SECTIONS THAT COMPOSE MEASURES, ACCOMPANIMENT OR HANDOVER ARE NEVER
     * HANDED TO A REWRITE. A rewrite sends the section's text; the section's text
     * IS the measures.
     */
    #[Test]
    public function no_section_that_composes_measures_accompaniment_or_handover_is_rewritable(): void
    {
        $offenders = [];

        foreach (SectionKey::cases() as $key) {
            $sensitive = preg_match('/^(Synthesis|Handover)/', $key->name) === 1
                || str_contains($key->name, 'Measures')
                // Contam e nomeiam medidas, incluindo as que nenhum contexto de IA pode
                // dizer que existem; o texto composto não permite separá-las.
                || in_array($key, [
                    SectionKey::InterventionsSummary, SectionKey::StudentRecords,
                    SectionKey::ClassRecords, SectionKey::RecordsSummary, SectionKey::RecordsDistribution,
                    // Texto livre do professor sobre um aluno concreto, ligado ao nome.
                    SectionKey::RecordsTimeline, SectionKey::StudentsRequiringAttention,
                ], strict: true);

            if ($sensitive && SectionCatalogue::isRewritable($key)) {
                $offenders[] = $key->value;
            }
        }

        $this->assertSame([], $offenders, 'These sections would send measures or accompaniment to an engine: '.implode(', ', $offenders));
    }

    /**
     * Every file that builds, asks or serves AI content, keyed by its
     * repo-relative path, with comments removed.
     *
     * @return array<string, string>
     */
    private function aiFiles(): array
    {
        $files = [];

        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
            $raw = File::get($file->getPathname());

            $isAi = str_starts_with($relative, 'app/Services/Ai/')
                || str_contains($relative, '/Ai/')
                || str_starts_with($relative, 'app/Services/Reporting/Writing/')
                || str_contains($raw, 'AiContext::')
                || str_contains($raw, 'new AiAsk');

            // The classification itself and the guard are the doors: they
            // are allowed to know every catalogue.
            if (! $isAi || str_starts_with($relative, 'app/Support/Privacy/')) {
                continue;
            }

            $files[$relative] = $this->withoutComments($raw);
        }

        $this->assertNotEmpty($files);

        return $files;
    }

    private function withoutComments(string $code): string
    {
        $out = '';

        foreach (token_get_all($code) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $out .= $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }

    /**
     * @return list<string> short names of the `App\Models\…` classes the code names
     */
    private function importedModels(string $code): array
    {
        preg_match_all('/App\\\\Models\\\\([A-Za-z]+)/', $code, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return list<string>
     */
    private function stringLiterals(string $code): array
    {
        $literals = [];

        foreach (token_get_all($code) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literals[] = trim($token[1], '\'"');
            }
        }

        return $literals;
    }
}

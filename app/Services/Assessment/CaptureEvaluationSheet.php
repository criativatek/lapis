<?php

namespace App\Services\Assessment;

use App\Domain\Export\GeneratedExportFile;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentMomentKind;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Support\Assessment\AssessmentInterval;
use App\Support\Assessment\CoverageWording;
use App\Support\Assessment\DomainColorPalette;
use App\Support\Assessment\EvaluationSheetException;
use App\Support\Hashing\CanonicalPayload;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Takes the photograph of a Pauta de Avaliação.
 *
 * NOTHING IS CALCULATED HERE. The numbers come from BuildEvaluationSheet — the
 * very same read model, the very same figures the teacher was looking at when
 * they pressed the button. What this adds is the act of keeping it, and the
 * historical identity that keeps it readable after the live configuration has
 * moved on.
 *
 * THE PAYLOAD HAS TO BE ENOUGH ON ITS OWN. Opening a snapshot must never join
 * anything live: not the class, not the period, not the domains, not the
 * colours. That is why the labels travel as literal copies (§15). A school that
 * renames «1.º Semestre» to «1.º Período» in February has not changed what
 * December's pauta said, and the record must go on saying it.
 *
 * The colour travels for the same reason. It is presentation, but it is the
 * presentation that was on screen; a snapshot repainted by today's palette is
 * a different document from the one the teacher kept.
 */
class CaptureEvaluationSheet
{
    /**
     * A forma que este escritor produz. Só cresce.
     *
     * v1 → v2: o momento passou a dizer QUAL DOS DOIS momentos estruturais é —
     * intercalar ou final. Uma fotografia v1 não o diz, e não lhe é atribuído
     * nenhum: era tirada de um ecrã onde a distinção não existia, e decidir
     * agora que foi «final» seria escrever no passado uma afirmação que
     * ninguém fez. Quem lê mostra o que lá está, e cala o que lá não está.
     *
     * As decisões por domínio entraram no mesmo momento, mas dentro de
     * `students[].domains[]`, onde a sua ausência já significa exatamente o que
     * significa: não houve nenhuma.
     *
     * v2 → v3: a escala (nome, tipo e níveis por ordem) passou a viajar na
     * fotografia, para que os gráficos por nível de um momento guardado se leiam
     * dela e não da escala de hoje. Uma fotografia anterior não a traz, e não lhe
     * é atribuída nenhuma: o documento diz que esses gráficos não estão disponíveis
     * em vez de adivinhar uma ordem.
     */
    public const CURRENT_VERSION = 3;

    /**
     * v3 → v4, SÓ PARA A LEITURA DE UM INTERVALO PERSONALIZADO: o payload ganha
     * a chave `interval` (as datas literais, qual das duas leituras é e se
     * atravessa unidades) e a versão passa a 4. As pautas da unidade continuam
     * a sair exatamente como saíam — versão 3, sem a chave —, para que nenhuma
     * fotografia, existente ou futura, mude de hash por este acrescento. Quem
     * lê trata a ausência de `interval` como «não é de um intervalo».
     */
    public const INTERVAL_VERSION = 4;

    public function __construct(
        protected BuildEvaluationSheet $builder,
    ) {}

    /**
     * ONE PLACE TAKES THE PHOTOGRAPH, whatever the occasion.
     *
     * Pressing «Consolidar este momento» (antes «Guardar esta pauta») and exporting a grid to INOVAR are the same
     * act seen twice: both freeze what was on screen at a moment, and both have
     * to go on saying it afterwards. So the export does not build a second
     * payload — it calls this, and adds three things:
     *
     *  - `$adapter` — WHAT produced the record («snapshot», «inovar»);
     *  - `$extraWarnings` — what was incomplete ABOUT THE EXPORT itself, in the
     *    same sentences the rest of the payload speaks, so `warning_count` goes
     *    on being exactly `count($payload['warnings'])` and history has nothing
     *    to reconcile. One exception: when a personal account is closed,
     *    `AnonymiseClosedAccount` empties `payload.warnings` (each warning names
     *    a student) and keeps `warning_count`, so the two no longer match on a
     *    reduced sheet (`payload.erased`);
     *  - `$file` — where the produced file lives and the checksum of its bytes.
     *
     * @param  list<string>  $extraWarnings
     * @param  array<string, mixed>  $extraPayload
     */
    public function capture(
        SchoolClass $class,
        AcademicPeriod $period,
        ClassificationScope $scope,
        string $momentLabel,
        Carbon $effectiveAt,
        User $author,
        string $adapter = 'snapshot',
        array $extraWarnings = [],
        ?GeneratedExportFile $file = null,
        SheetMomentKind $moment = SheetMomentKind::Final,
        ?AssessmentInterval $interval = null,
        array $extraPayload = [],
    ): EvaluationSheetExport {
        // O INTERVALO PRÓPRIO manda: a unidade é a que contém a data final, e a
        // data de referência é a data final. O que o chamador passou para estes
        // dois não conta.
        $engineScope = $scope;
        $cutoff = null;
        $crossesUnits = false;

        if ($interval !== null) {
            $this->guardTheInterval($class, $interval);
            [$period, $crossesUnits] = $this->intervalUnit($class, $interval);
            $effectiveAt = Carbon::parse($interval->endsOn->toDateString());

            // A REGRA DAS DUAS LEITURAS (documentada em docs/domain-model.md §10.8):
            //  - acumulada: do início do ano até à data final — o âmbito
            //    acumulado da unidade que a contém, com corte superior nela;
            //  - circunscrita: só os elementos aplicados entre as duas datas. Se
            //    o intervalo cabe numa unidade lê-se no âmbito do PERÍODO dessa
            //    unidade; se atravessa unidades, com as regras do ACUMULADO do
            //    perfil até à unidade da data final — limitado à janela.
            if ($scope === ClassificationScope::Accumulated) {
                $engineScope = ClassificationScope::Accumulated;
                $cutoff = $interval->upTo();
            } else {
                $engineScope = $crossesUnits ? ClassificationScope::Accumulated : ClassificationScope::Period;
                $cutoff = $interval->window();
            }
        } else {
            $this->guardTheDate($class, $period, $effectiveAt);
        }

        // ONE build, exactly as the screen does it, with the colour resolved
        // through the single seam both sides share.
        //
        // SEM A PROPOSTA DE «HOJE», e é a única diferença deliberada face ao
        // ecrã: `current_*` e `proposal_is_stale` respondem a «isto ainda
        // corresponde aos dados?», e uma fotografia não tem hoje. Congelados,
        // seriam uma afirmação sobre o presente feita no passado — e a primeira
        // cotação corrigida a seguir tornava-a falsa sem ninguém dar por isso.
        // O que a fotografia guarda é o que estava escrito naquele momento: a
        // proposta e a decisão.
        $sheet = $interval === null
            ? $this->builder->for($class, $period, $scope, withProposalBasis: false)
            // Acompanhamento, não a pauta oficial da unidade: sem classificação.
            : $this->builder->for($class, $period, $engineScope, withProposalBasis: false, cutoff: $cutoff, official: false);
        $domains = DomainColorPalette::decorate($sheet['domains']);
        $students = $sheet['students'];

        // The sheet's own incompleteness first, then whatever the occasion
        // added. Deduplicated because the two can land on the same sentence and
        // a teacher reading the same line twice learns nothing the second time.
        $warnings = array_values(array_unique([
            ...$this->warnings($domains, $students, official: $interval === null),
            ...$extraWarnings,
        ]));

        $payload = [
            'version' => $interval === null ? self::CURRENT_VERSION : self::INTERVAL_VERSION,
            'scope' => $scope->value,
            'class' => [
                'label' => (string) $class->label,
                'subject' => (string) $class->subject->name,
                'academic_year' => (string) $class->academicYear->label,
            ],
            // CRITICAL. Read once, here, and never again: the history screen
            // must not go looking up what this period is called today.
            'period' => [
                'label' => (string) $period->label,
                'kind_label' => $period->kind->label(),
            ],
            'moment' => [
                'label' => $momentLabel,
                'effective_at' => $effectiveAt->toDateString(),
                // QUAL DOS DOIS momentos estruturais. O título é editável e
                // pode acabar a dizer qualquer coisa; isto é a identidade
                // pedagógica do momento, e não muda por alguém reescrever o
                // título (§21).
                'kind' => $moment->value,
            ],
            'author' => ['name' => (string) $author->name],
            'domains' => $domains,
            'students' => $students,
            'scale' => $sheet['scale'],
            'warnings' => $warnings,
        ];

        // O que a ocasião acrescenta ao documento congelado (a leitura que a
        // grelha do Inovar escreveu). Só chaves novas: nunca sobrepõe o que a
        // pauta já diz.
        $payload = [...$extraPayload, ...$payload];

        if ($interval !== null) {
            $payload['interval'] = [
                ...$interval->toPayload(),
                'reading' => $scope === ClassificationScope::Accumulated ? 'accumulated' : 'circumscribed',
                'crosses_units' => $crossesUnits,
            ];
        }

        return EvaluationSheetExport::create([
            'class_id' => $class->id,
            'academic_period_id' => $period->id,
            'scope' => $scope,
            // WHAT produced the record. «snapshot» when nothing was exported
            // anywhere — the default, and the act of simply keeping it.
            'adapter' => $adapter,
            'moment_label' => $momentLabel,
            'effective_at' => $effectiveAt->toDateString(),
            'interval_starts_on' => $interval?->startsOn->toDateString(),
            'interval_ends_on' => $interval?->endsOn->toDateString(),
            'payload' => $payload,
            'payload_hash' => CanonicalPayload::hash($payload),
            'warning_count' => count($warnings),
            'exported_with_warnings' => $warnings !== [],
            // The column is NOT NULL with a default; a record without a file
            // still names the disk it would have used.
            'file_disk' => $file->disk ?? 'local',
            'file_path' => $file?->path,
            'file_checksum' => $file?->checksum,
            'original_extension' => $file?->extension,
            'exported_by' => $author->id,
            'exported_at' => now(),
        ]);
    }

    /**
     * The label to offer, which the teacher then confirms or replaces.
     *
     * Built from the period's OWN configuration — «1.º Semestre», «Intercalar
     * 2.º Período» — so nothing anywhere hardcodes what a school calls its own
     * units of time (§6).
     *
     * WHICH OF THE TWO STRUCTURAL MOMENTS is part of the label, because it is
     * part of what is being kept: a photograph taken halfway through a period
     * and one taken to close it are different documents, and a history where
     * both read the same would make them indistinguishable months later.
     *
     * É O MESMO NOME QUE O SEPARADOR NO TOPO DA PAUTA, e passou a sê-lo quando
     * o título deixou de ser um campo livre e passou a ser uma escolha entre os
     * momentos estruturais do ano (§20). Duas razões, e a segunda é a que
     * obriga: uma lista em que as quatro opções começassem todas por «Semestre
     * — » teria o prefixo repetido em todas e a informação — qual delas — no
     * fim; e uma sugestão que não coincidisse com nenhuma das opções abriria
     * sempre em «Outro…», que é o contrário do que a lista existe para fazer.
     *
     * AS FOTOGRAFIAS JÁ GUARDADAS NÃO MUDAM. Mantêm o título com que foram
     * guardadas; o que muda é a sugestão para as próximas (§15).
     *
     * `momentLabel()` continua a existir e continua a ser a frase mais longa —
     * é ela que o cabeçalho do ecrã e o painel «Preparar fecho» usam, onde há
     * espaço para dizer de que momento se trata por extenso.
     *
     * A SUGGESTION AND NOTHING MORE. It arrives in an editable field and is
     * only saved once somebody presses the button.
     */
    public function suggestedLabel(AcademicPeriod $period, SheetMomentKind $moment = SheetMomentKind::Final): string
    {
        return $moment->tabLabel($period);
    }

    /**
     * OS TÍTULOS ESTRUTURAIS QUE A LISTA OFERECE — para cada unidade temporal do
     * ano, o intercalar e o final, por ordem cronológica (§20).
     *
     * A LISTA É A DO ANO INTEIRO, e não só a do momento aberto. Um professor
     * numa reunião de fim de semestre pode estar a olhar para o separador do
     * intercalar; obrigá-lo a trocar de separador só para escrever o título
     * certo seria fazê-lo perder o que tinha no ecrã.
     *
     * E O TÍTULO É SÓ UM TÍTULO (§22). Escolher «2.º Semestre» na lista não muda
     * o período de que a fotografia é, nem qual dos dois momentos estruturais
     * ela guarda, nem a data de referência: essas três coisas viajam à parte, e
     * é por isso que nada aqui as infere do texto escolhido.
     *
     * @param  Collection<int, AcademicPeriod>  $periods
     * @return list<string>
     */
    public function structuralTitles(Collection $periods): array
    {
        $titles = [];

        foreach ($periods as $period) {
            foreach (SheetMomentKind::inOrder() as $kind) {
                $titles[] = $this->suggestedLabel($period, $kind);
            }
        }

        return $titles;
    }

    /**
     * O TÍTULO ESTRUTURAL DO FINAL DO ANO LETIVO — «Final do ano letivo
     * 2026/2027» —, derivado do rótulo que a escola deu ao ano (§6).
     *
     * É o único sítio que o escreve: a lista de títulos oferecida na última
     * unidade e a decisão de que uma pauta guardada é `year_final` comparam com
     * esta mesma função, para nunca divergirem.
     */
    public function yearFinalTitle(AcademicYear $year): string
    {
        return AssessmentMomentKind::YearFinal->label().' '.$year->label;
    }

    /**
     * Se esta unidade temporal é a ÚLTIMA do ano (a de maior `sequence`).
     *
     * O final do ano letivo só se consolida nela: noutra unidade o título do
     * final de ano é apenas um título personalizado.
     */
    public function closesTheYear(AcademicPeriod $period): bool
    {
        return ! AcademicPeriod::query()
            ->where('academic_year_id', $period->academic_year_id)
            ->where('sequence', '>', $period->sequence)
            ->exists();
    }

    /** What the teacher typed, tidied — never silently replaced. */
    public function labelFor(?string $given, AcademicPeriod $period, SheetMomentKind $moment = SheetMomentKind::Final): string
    {
        $given = $given === null ? '' : trim(preg_replace('/\s+/u', ' ', $given) ?? '');

        return $given !== '' ? $given : $this->suggestedLabel($period, $moment);
    }

    /**
     * Today when today is inside the period, otherwise the nearest edge of it.
     *
     * A period already finished gets its last day — which is the ordinary case
     * for a grid that closes it, and the reason this is not simply «today». One
     * that has not started yet gets its first, and that one is then refused on
     * save, because a photograph of a moment that has not arrived is a
     * photograph of nothing; the refusal says so in words rather than a screen
     * guessing a date belonging to another period.
     *
     * Nothing is inferred from the period's NAME — only from the dates it
     * actually carries (§6). It lives here, beside the guard that enforces the
     * same boundaries, so the suggestion and the refusal can never drift apart.
     */
    public function defaultEffectiveDate(AcademicPeriod $period): CarbonInterface
    {
        $today = now()->startOfDay();

        if ($today->lessThan($period->starts_on->copy()->startOfDay())) {
            return $period->starts_on->copy()->startOfDay();
        }

        if ($today->greaterThan($period->ends_on->copy()->startOfDay())) {
            return $period->ends_on->copy()->startOfDay();
        }

        return $today;
    }

    /**
     * A unidade temporal que responde por um intervalo — a que CONTÉM a data
     * final — e se o intervalo atravessa unidades (a data inicial cai noutra).
     *
     * Lê as datas do próprio calendário da turma, nunca o nome das unidades
     * (§6). Uma data que cai num intervalo entre duas unidades (férias) pertence
     * à última que já tinha começado; antes da primeira, à primeira.
     *
     * @return array{0: AcademicPeriod, 1: bool}
     */
    public function intervalUnit(SchoolClass $class, AssessmentInterval $interval): array
    {
        /** @var Collection<int, AcademicPeriod> $periods */
        $periods = AcademicPeriod::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->orderBy('sequence')
            ->get();

        $first = $periods->first();

        if ($first === null) {
            throw EvaluationSheetException::periodOutsideClass();
        }

        $unitOf = function (CarbonInterface $day) use ($periods, $first): AcademicPeriod {
            $unit = $periods->last(fn (AcademicPeriod $period): bool => $period->starts_on->copy()->startOfDay()->lessThanOrEqualTo($day));

            return $unit ?? $first;
        };

        $end = $unitOf($interval->endsOn);

        return [$end, $unitOf($interval->startsOn)->id !== $end->id];
    }

    /**
     * O intervalo tem de caber no ano letivo da turma, ter início ≤ fim e fim
     * não futuro. As datas são as do ano, e nunca inferidas de nomes (§6).
     */
    public function guardTheInterval(SchoolClass $class, AssessmentInterval $interval): void
    {
        if ($interval->startsOn->greaterThan($interval->endsOn)) {
            throw EvaluationSheetException::intervalInverted();
        }

        $year = $class->academicYear;

        if ($interval->startsOn->lessThan($year->starts_on->copy()->startOfDay())) {
            throw EvaluationSheetException::intervalOutsideYear($year, 'interval_starts_on');
        }

        if ($interval->endsOn->greaterThan($year->ends_on->copy()->endOfDay())) {
            throw EvaluationSheetException::intervalOutsideYear($year, 'interval_ends_on');
        }

        if ($interval->endsOn->greaterThan(now()->endOfDay())) {
            throw EvaluationSheetException::intervalInTheFuture();
        }
    }

    /**
     * The date has to be a date this period actually contains.
     *
     * READ FROM THE PERIOD'S OWN starts_on/ends_on, never inferred from its
     * name — the same rule CaptureInterimAssessment applies, for the same
     * reason (§6).
     */
    protected function guardTheDate(SchoolClass $class, AcademicPeriod $period, Carbon $effectiveAt): void
    {
        if ((int) $period->academic_year_id !== (int) $class->academic_year_id) {
            throw EvaluationSheetException::periodOutsideClass();
        }

        $date = $effectiveAt->copy()->startOfDay();

        if ($date->lessThan($period->starts_on->copy()->startOfDay())) {
            throw EvaluationSheetException::beforePeriodStart($period);
        }

        if ($date->greaterThan($period->ends_on->copy()->endOfDay())) {
            throw EvaluationSheetException::afterPeriodEnd($period);
        }

        // A photograph of a moment that has not arrived would be a photograph
        // of nothing — and would look identical to today's, which is worse.
        if ($date->greaterThan(now()->endOfDay())) {
            throw EvaluationSheetException::inTheFuture();
        }
    }

    /**
     * What was incomplete at the moment the photograph was taken, in words.
     *
     * SENTENCES, NOT RAW PAYLOAD. These are read months later by a teacher and
     * possibly by somebody who was not in the room; a dump of flags and ids
     * would be evidence of nothing. Every line is derived from what the read
     * model already states — no new judgement is made here, and in particular
     * a missing element is never reported as a zero (§13.3).
     *
     * @param  list<array<string, mixed>>  $domains
     * @param  list<array<string, mixed>>  $students
     * @return list<string>
     */
    protected function warnings(array $domains, array $students, bool $official = true): array
    {
        $warnings = [];

        if ($domains === []) {
            $warnings[] = 'O perfil de avaliação desta turma não tem domínios definidos.';
        }

        if ($students === []) {
            $warnings[] = 'Não há alunos com resultados nesta pauta.';

            return $warnings;
        }

        foreach ($students as $student) {
            $name = (string) $student['name'];
            $overall = $student['overall'];
            $coverage = $student['coverage'];

            // OS TRÊS ESTADOS, DITOS PELO MESMO SÍTIO que «Preparar fecho» e o
            // ⚠ do ecrã usam (§17). A distinção que interessa é entre não ter
            // havido avaliação nenhuma e ter havido avaliação incompleta: uma
            // fotografia que dissesse a segunda coisa sobre a primeira estaria
            // a afirmar, para sempre, que houve uma avaliação que não houve.
            if (($overall['full_absence'] ?? null) !== null && $overall['normalized_value'] === null) {
                $warnings[] = "{$name}: faltou — a pauta não mostra qualquer resultado.";
            } elseif (($coverage['no_elements'] ?? false) === true) {
                $warnings[] = "{$name}: sem elementos avaliados — a pauta não mostra qualquer resultado.";
            } elseif (($overall['has_coverage_warning'] ?? false) === true) {
                $state = CoverageWording::state(true, $overall['normalized_value'] !== null);

                if ($state === CoverageWording::PARTIAL) {
                    $warnings[] = "{$name}: ".lcfirst(CoverageWording::partial('overall'));
                } else {
                    $warnings[] = "{$name}: ".lcfirst(CoverageWording::none('overall'));
                }
            }

            // A leitura de um intervalo não carrega classificação (§3.3): dizer
            // «sem classificação registada» seria acusar a falta de algo que
            // ela nunca teve por missão trazer. Os avisos de cobertura ficam.
            if (! $official) {
                continue;
            }

            $classification = $student['classification'];

            if ($classification === null) {
                $warnings[] = "{$name}: sem classificação registada.";

                continue;
            }

            // A proposal is not a decision (§3.3): a row that only carries the
            // system's suggestion is still a decision the teacher has not made.
            if ($classification['final_value'] === null && $classification['final_scale_level_id'] === null) {
                $warnings[] = "{$name}: classificação ainda não decidida pelo professor.";
            }
        }

        return $warnings;
    }
}

<?php

namespace App\Services\Assessment\Moments;

use App\Domain\Export\GeneratedExportFile;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\AssessmentInterval;
use App\Support\Assessment\AssessmentMomentException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Faz de um fluxo de confirmação que já existe um MOMENTO de consolidação.
 *
 * SEM SEGUNDA OPERAÇÃO (product-direction §3.2.5). Guardar a pauta, exportar a
 * grelha do Inovar ou guardar uma avaliação intercalar já são a confirmação do
 * professor; este serviço só acrescenta o cabeçalho que as junta.
 *
 * AS DUAS LEITURAS. O professor guarda a pauta no âmbito que escolheu; aqui
 * captura-se a COMPANHEIRA no outro âmbito, pelo mesmo `CaptureEvaluationSheet`,
 * com o mesmo título, data e autor. Cada momento preserva assim a leitura
 * circunscrita ao período e a acumulada (§3.3), sem um segundo motor.
 *
 * ATOMICIDADE. Os chamadores abrem a transação à volta da captura que fazem e
 * desta chamada; aqui abre-se outra, que se junta a essa. Se a companheira
 * falhar, falha tudo e nada fica a meio.
 *
 * NÃO FECHA NADA. Nenhum bloqueio é escrito: a pauta viva, as classificações e
 * os elementos continuam exatamente como estavam (§3.4).
 */
class ConsolidateAssessmentMoment
{
    public function __construct(
        protected CaptureEvaluationSheet $sheets,
        protected AssessmentMomentBasis $basis,
        protected AuditLog $audit,
        protected CaptureYearSynthesis $synthesis,
        protected CaptureMomentStatistics $statistics,
    ) {}

    /**
     * O CAMINHO DOS FLUXOS: captura as duas pautas e cria o cabeçalho, tudo
     * numa transação.
     *
     * A COMPANHEIRA CAPTURA-SE PRIMEIRO e a pauta que o professor pediu a
     * seguir, de modo que a pauta pedida continua a ser a de `id` mais alto:
     * é o que o resto do produto sempre assumiu de «a que acabei de guardar»,
     * e o que os registos de utilização e as leituras por data e `id` leem.
     *
     * Os argumentos são os de `CaptureEvaluationSheet::capture()`: a pauta
     * pedida é capturada pelo MESMO serviço, com o ficheiro e os avisos que a
     * ocasião acrescenta (a grelha do Inovar).
     *
     * @param  list<string>  $extraWarnings
     * @param  array<string, mixed>  $extraPayload  chaves acrescentadas ao documento da pauta pedida (a leitura do Inovar)
     * @param  string|null  $alsoLabel  título estrutural do OUTRO final a consolidar na mesma transação
     * @return array{0: EvaluationSheetExport, 1: AssessmentMoment} a pauta pedida e o momento
     */
    public function captureAndConsolidate(
        SchoolClass $class,
        AcademicPeriod $period,
        ClassificationScope $scope,
        string $momentLabel,
        Carbon $effectiveAt,
        User $author,
        SheetMomentKind $moment,
        AssessmentMomentOrigin $origin,
        string $adapter = 'snapshot',
        array $extraWarnings = [],
        ?GeneratedExportFile $file = null,
        ?string $alsoLabel = null,
        ?AssessmentInterval $interval = null,
        array $extraPayload = [],
    ): array {
        return DB::transaction(function () use ($class, $period, $scope, $momentLabel, $effectiveAt, $author, $moment, $origin, $adapter, $extraWarnings, $file, $alsoLabel, $interval, $extraPayload): array {
            // OPERAÇÃO ÚNICA (final do ano + final da última unidade): o outro
            // momento nasce primeiro, com o seu título estrutural, a mesma data,
            // autor e origem. A pauta pedida continua a ser a de `id` mais alto.
            // Um intervalo personalizado nunca é um final: não há «outro» a consolidar.
            if ($alsoLabel !== null && $interval === null) {
                $alsoCompanion = $this->sheets->capture($class, $period, $this->otherScope($scope), $alsoLabel, $effectiveAt, $author, moment: $moment);
                $alsoPrimary = $this->sheets->capture($class, $period, $scope, $alsoLabel, $effectiveAt, $author, moment: $moment);
                $this->header($alsoPrimary, $alsoCompanion, $moment, $origin, $author);
            }

            $companion = $this->sheets->capture(
                $class,
                $period,
                $this->otherScope($scope),
                $momentLabel,
                $effectiveAt,
                $author,
                moment: $moment,
                interval: $interval,
            );

            $primary = $this->sheets->capture(
                $class,
                $period,
                $scope,
                $momentLabel,
                $effectiveAt,
                $author,
                adapter: $adapter,
                extraWarnings: $extraWarnings,
                file: $file,
                moment: $moment,
                interval: $interval,
                extraPayload: $extraPayload,
            );

            return [$primary, $this->header($primary, $companion, $moment, $origin, $author)];
        });
    }

    /**
     * Para uma pauta que JÁ foi guardada: captura a companheira no outro
     * âmbito (mesmo título, data e autor) e cria o cabeçalho.
     *
     * @param  EvaluationSheetExport  $primary  a pauta já guardada, no âmbito escolhido
     */
    public function fromEvaluationSheet(
        EvaluationSheetExport $primary,
        SheetMomentKind $moment,
        AssessmentMomentOrigin $origin,
        User $author,
    ): AssessmentMoment {
        return DB::transaction(function () use ($primary, $moment, $origin, $author): AssessmentMoment {
            $companion = $this->sheets->capture(
                $primary->schoolClass,
                $primary->academicPeriod,
                $this->otherScope($primary->scope),
                $primary->moment_label,
                Carbon::parse($primary->effective_at->toDateString()),
                $author,
                moment: $moment,
            );

            return $this->header($primary, $companion, $moment, $origin, $author);
        });
    }

    /**
     * PUBLICAR AS CLASSIFICAÇÕES de um período é uma confirmação formal do
     * professor (§3.2.5): se a unidade já está na fase final e o seu final
     * ainda não está consolidado, consolida-se aqui, sem segunda operação.
     *
     * A MEIO DA UNIDADE NÃO. Publicar classificações antes de a unidade chegar
     * à fase final (a mesma regra de `SuggestFormalMoments`) não é, por si, dar
     * o final por consolidado: só consolida quando o professor o pede
     * expressamente (`$confirmedEarly`). O servidor decide: unidade fechada
     * consolida sempre; não fechada só com a confirmação.
     *
     * Título estrutural do período, data de referência por omissão, âmbito do
     * período como pauta pedida e a acumulada como companheira. Se já existe um
     * momento VÁLIDO (nativo) de final de período para a turma e o período, não faz
     * nada: o professor retifica quando quiser.
     *
     * NUNCA IMPEDE NEM REVERTE A PUBLICAÇÃO. Chama-se DEPOIS de a transação da
     * publicação ter sido confirmada, tem a sua própria transação (a captura das
     * duas pautas e o cabeçalho nascem juntos ou não nascem) e engole qualquer
     * falha — uma data que não cabe no período, uma turma sem perfil, um erro
     * inesperado —, que fica só no registo técnico. O professor publicou; o
     * momento fica por consolidar e continua a ser sugerido.
     *
     * @return AssessmentMoment|null o momento criado; null se já havia um válido, não era caso disso ou não foi possível
     */
    public function onClassificationsPublished(SchoolClass $class, AcademicPeriod $period, User $author, bool $confirmedEarly = false): ?AssessmentMoment
    {
        try {
            if (! in_array($this->finalOnPublish($class, $period)['state'] ?? null, ['automatic', 'optional'], true)) {
                return null;
            }

            if (! SheetMomentKind::Final->closes($period, now()) && ! $confirmedEarly) {
                return null;
            }

            [, $moment] = $this->captureAndConsolidate(
                $class,
                $period,
                ClassificationScope::Period,
                $this->sheets->suggestedLabel($period, SheetMomentKind::Final),
                Carbon::parse($this->sheets->defaultEffectiveDate($period)->toDateString()),
                $author,
                SheetMomentKind::Final,
                AssessmentMomentOrigin::ClassificationPublish,
            );

            return $moment;
        } catch (Throwable $exception) {
            // Sem nomes nem dados de alunos: só onde e porquê.
            Log::warning('O momento final não foi consolidado ao publicar as classificações.', [
                'class_id' => (int) $class->id,
                'academic_period_id' => (int) $period->id,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * O que publicar as classificações deste período faz ao momento final,
     * calculado no servidor: `consolidated` (já há um válido), `automatic` (a
     * unidade está na fase final: publicar consolida) ou `optional` (ainda não
     * está: só se o professor o pedir). Null sem perfil de avaliação.
     *
     * @return array{state: string, unit_label: string}|null
     */
    public function finalOnPublish(SchoolClass $class, AcademicPeriod $period): ?array
    {
        if ($class->assessment_profile_version_id === null) {
            return null;
        }

        // Um momento convertido de registos antigos é história, não uma
        // consolidação feita agora: publicar cria o nativo ao lado dele.
        $already = $this->nativeValid($class, AssessmentMomentKind::PeriodFinal, $period)->exists();

        return [
            'state' => match (true) {
                $already => 'consolidated',
                SheetMomentKind::Final->closes($period, now()) => 'automatic',
                default => 'optional',
            },
            'unit_label' => (string) $period->label,
        ];
    }

    /**
     * O TÍTULO DO OUTRO MOMENTO FINAL, quando guardar este também o consolida.
     *
     * Na última unidade o final do ano e o final dessa unidade são dois
     * momentos distintos. Se o título que se guarda é um dos dois estruturais
     * e o outro ainda não tem momento válido, devolve o título do outro; senão
     * null. É o servidor quem decide: o pedido só diz que o professor quer.
     */
    public function companionFinalLabel(SchoolClass $class, AcademicPeriod $period, string $label, SheetMomentKind $moment): ?string
    {
        if ($moment !== SheetMomentKind::Final || ! $this->sheets->closesTheYear($period)) {
            return null;
        }

        $periodTitle = $this->sheets->suggestedLabel($period, SheetMomentKind::Final);
        $yearTitle = $this->sheets->yearFinalTitle($class->academicYear);

        [$other, $otherKind] = match ($label) {
            $periodTitle => [$yearTitle, AssessmentMomentKind::YearFinal],
            $yearTitle => [$periodTitle, AssessmentMomentKind::PeriodFinal],
            default => [null, null],
        };

        if ($other === null || $periodTitle === $yearTitle) {
            return null;
        }

        $exists = AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->where('kind', $otherKind)
            ->when($otherKind === AssessmentMomentKind::PeriodFinal, fn ($query) => $query->where('academic_period_id', $period->id))
            ->where('status', AssessmentMomentStatus::Valid)
            ->exists();

        return $exists ? null : $other;
    }

    /**
     * O FINAL ESTRUTURAL QUE ESTE TÍTULO REPRESENTARIA, se já está consolidado.
     *
     * Guardar a Pauta com o título de um final (da unidade, ou do ano na última
     * unidade) quando já existe um momento VÁLIDO desse tipo para a turma não
     * cria um segundo em silêncio: o professor retifica o que existe. Só conta o
     * momento nativo — um convertido de registos antigos é história, e guardar
     * cria o momento nativo ao lado dele. Não se aplica à intercalar (várias por
     * unidade são legítimas), aos títulos personalizados nem aos intervalos
     * próprios; e quem chama decide quando perguntar (a grelha do Inovar nunca).
     */
    public function alreadyConsolidated(SchoolClass $class, AcademicPeriod $period, string $label, SheetMomentKind $moment): bool
    {
        if ($moment !== SheetMomentKind::Final) {
            return false;
        }

        $kind = $this->structuralKind($class->academicYear, $period, $label);

        return $kind !== null && $this->nativeValid($class, $kind, $period)->exists();
    }

    /**
     * Os títulos estruturais (finais) que já têm momento consolidado nativo, em
     * todas as unidades do ano: o formulário de guardar avisa antes de submeter.
     *
     * @param  iterable<AcademicPeriod>  $periods
     * @return list<string>
     */
    public function consolidatedTitles(SchoolClass $class, iterable $periods): array
    {
        $titles = [];
        $last = null;

        foreach ($periods as $period) {
            $last = $period;

            if ($this->nativeValid($class, AssessmentMomentKind::PeriodFinal, $period)->exists()) {
                $titles[] = $this->sheets->suggestedLabel($period, SheetMomentKind::Final);
            }
        }

        if ($last !== null && $this->sheets->closesTheYear($last)
            && $this->nativeValid($class, AssessmentMomentKind::YearFinal, $last)->exists()) {
            $titles[] = $this->sheets->yearFinalTitle($class->academicYear);
        }

        return array_values(array_unique($titles));
    }

    /**
     * @return Builder<AssessmentMoment>
     */
    protected function nativeValid(SchoolClass $class, AssessmentMomentKind $kind, AcademicPeriod $period): Builder
    {
        return AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->where('kind', $kind)
            ->when($kind === AssessmentMomentKind::PeriodFinal, fn ($query) => $query->where('academic_period_id', $period->id))
            ->where('status', AssessmentMomentStatus::Valid)
            ->where('origin', '!=', AssessmentMomentOrigin::LegacyConversion);
    }

    /** O tipo de final que um título estrutural resolve, ou null se é personalizado. */
    protected function structuralKind(AcademicYear $year, AcademicPeriod $period, string $label): ?AssessmentMomentKind
    {
        if ($label === $this->sheets->suggestedLabel($period, SheetMomentKind::Final)) {
            return AssessmentMomentKind::PeriodFinal;
        }

        if ($this->sheets->closesTheYear($period) && $label === $this->sheets->yearFinalTitle($year)) {
            return AssessmentMomentKind::YearFinal;
        }

        return null;
    }

    protected function otherScope(ClassificationScope $scope): ClassificationScope
    {
        return $scope === ClassificationScope::Period ? ClassificationScope::Accumulated : ClassificationScope::Period;
    }

    /**
     * O cabeçalho das duas pautas, e o único evento de auditoria do momento.
     */
    protected function header(
        EvaluationSheetExport $primary,
        EvaluationSheetExport $companion,
        SheetMomentKind $moment,
        AssessmentMomentOrigin $origin,
        User $author,
    ): AssessmentMoment {
        if ($origin === AssessmentMomentOrigin::InterimAssessment) {
            throw AssessmentMomentException::invalidContent();
        }

        $class = $primary->schoolClass;
        $period = $primary->academicPeriod;

        [$periodSheet, $accumulatedSheet] = $primary->scope === ClassificationScope::Period
            ? [$primary, $companion]
            : [$companion, $primary];

        $built = $this->basis->build($class, $periodSheet, $accumulatedSheet);
        // UM MOMENTO COM INTERVALO PRÓPRIO É SEMPRE PERSONALIZADO, mesmo que o
        // título coincida com um título estrutural: nunca conta como momento
        // formal consolidado (SuggestFormalMoments só lê os outros tipos).
        $interval = $primary->interval_starts_on !== null && $primary->interval_ends_on !== null
            ? [$primary->interval_starts_on->toDateString(), $primary->interval_ends_on->toDateString()]
            : null;
        $kind = $interval !== null ? AssessmentMomentKind::Custom : $this->kindFor($moment, $primary);

        // O final do ano preserva também a avaliação contínua do Quadro
        // Síntese; os outros tipos ficam sem síntese. Se não puder ser
        // construída, o momento cria-se na mesma, sem ela (nunca se inventa).
        $synthesis = $kind === AssessmentMomentKind::YearFinal ? $this->synthesis->capture($class) : null;

        // A LEITURA ESTATÍSTICA (M5, D1): congela-se na mesma operação, do mesmo
        // cálculo e SEM corte, como a Pauta final foi capturada. Um intervalo
        // próprio não tem leitura (não é a de uma unidade): as secções dizem-no.
        // Se não puder ser lida, o momento cria-se na mesma, sem ela.
        $statistics = $interval === null
            ? $this->statistics->capture($class, $period, Carbon::parse($primary->effective_at->toDateString()))
            : null;

        $record = AssessmentMoment::create([
            'class_id' => $class->id,
            'academic_period_id' => $period->id,
            'kind' => $kind,
            'label' => $primary->moment_label,
            'reference_date' => $primary->effective_at->toDateString(),
            'interval_starts_on' => $interval[0] ?? $period->starts_on->toDateString(),
            'interval_ends_on' => $interval[1] ?? $period->ends_on->toDateString(),
            'origin' => $origin,
            'period_sheet_id' => $periodSheet->id,
            'accumulated_sheet_id' => $accumulatedSheet->id,
            'interim_assessment_id' => null,
            'assessment_profile_version_id' => $built['profile_version_id'],
            'basis' => $built['basis'],
            'basis_hash' => $built['hash'],
            'synthesis' => $synthesis['synthesis'] ?? null,
            'synthesis_hash' => $synthesis['hash'] ?? null,
            'statistics' => $statistics['statistics'] ?? null,
            'statistics_hash' => $statistics['hash'] ?? null,
            'version' => 1,
            'status' => AssessmentMomentStatus::Valid,
            'confirmed_by' => $author->id,
            'confirmed_at' => now(),
        ]);

        $this->audit->record(
            'assessment_moment.consolidated',
            $record,
            $author,
            "Momento de consolidação guardado — {$class->label}.",
            [
                'kind' => $record->kind->value,
                'origin' => $record->origin->value,
                'class_id' => $class->id,
                'academic_period_id' => $period->id,
                'reference_date' => $record->reference_date->toDateString(),
                'version' => 1,
            ],
        );

        return $record;
    }

    /**
     * O evento de auditoria é o da avaliação intercalar, que já existe e
     * passa a levar `assessment_moment_id`: não há um segundo.
     */
    public function fromInterimAssessment(InterimAssessment $interim, User $author): AssessmentMoment
    {
        return DB::transaction(function () use ($interim, $author): AssessmentMoment {
            $class = $interim->schoolClass;
            $period = $interim->academicPeriod;
            $built = $this->basis->build($class, interim: $interim);

            return AssessmentMoment::create([
                'class_id' => $class->id,
                'academic_period_id' => $period->id,
                'kind' => AssessmentMomentKind::Interim,
                'label' => $interim->name,
                'reference_date' => $interim->reference_date->toDateString(),
                'interval_starts_on' => $period->starts_on->toDateString(),
                'interval_ends_on' => $period->ends_on->toDateString(),
                'origin' => AssessmentMomentOrigin::InterimAssessment,
                'period_sheet_id' => null,
                'accumulated_sheet_id' => null,
                'interim_assessment_id' => $interim->id,
                'assessment_profile_version_id' => $built['profile_version_id'],
                'basis' => $built['basis'],
                'basis_hash' => $built['hash'],
                'version' => 1,
                'status' => AssessmentMomentStatus::Valid,
                'confirmed_by' => $author->id,
                'confirmed_at' => now(),
            ]);
        });
    }

    /**
     * O tipo vem do SEPARADOR de onde se guardou e do título escolhido, e
     * nunca de ler palavras no título.
     *
     * Intercalar se o separador era o intercalar. Senão, final de período
     * quando o título é o estrutural que a lista sugere para este período,
     * final do ano letivo quando é o estrutural do ano e a unidade é a última,
     * e personalizado quando o professor escreveu o seu (§3.2.4). A comparação é
     * com a MESMA função que gera a sugestão, para as duas nunca divergirem.
     */
    protected function kindFor(SheetMomentKind $moment, EvaluationSheetExport $primary): AssessmentMomentKind
    {
        if ($moment === SheetMomentKind::Interim) {
            return AssessmentMomentKind::Interim;
        }

        // O final do ano letivo: o título estrutural do ano, e só na ÚLTIMA
        // unidade temporal. Noutra unidade é um título personalizado qualquer.
        return $this->structuralKind($primary->schoolClass->academicYear, $primary->academicPeriod, $primary->moment_label)
            ?? AssessmentMomentKind::Custom;
    }
}

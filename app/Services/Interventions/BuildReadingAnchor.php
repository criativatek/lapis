<?php

namespace App\Services\Interventions;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvaluationSheetExport;
use App\Models\ReadingAnchorCriterion;
use App\Models\ReadingAnchorSource;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\Advanced\AdvancedAnalyticsUnavailable;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\Advanced\ClassDomainStudentReading;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Constrói, NO SERVIDOR, a âncora de leitura de uma medida (E17, P2): relê o ponto da Análise que o
 * professor indicou com os mesmos serviços da página (`BuildAssessmentTimeline`,
 * `ClassDomainStudentReading`) e devolve o que se gravará. NUNCA aceita um valor, uma banda ou um
 * nome vindo do cliente: do pedido só entram três chaves — o ponto lido, o critério e o domínio — e
 * tudo o resto é releitura.
 *
 * FACULTATIVA, E NUNCA FALHA A MEDIDA. Se a leitura já não se reproduz — o momento mudou, o domínio
 * saiu, a escala deixou de ter linha entre positivo e negativo e o critério pedido já não se aplica,
 * a organização não tem a Análise, quem cria não leciona a turma — devolve «sem âncora» com a frase
 * que o diz, e a medida cria-se na mesma. Os pedidos que nenhum ecrã faz (chaves mal formadas) caem
 * antes, na validação.
 *
 * REUTILIZA, NÃO COPIA. Um ponto que é um momento consolidado fica ligado ao momento (os valores
 * estão no seu conteúdo congelado, que é imutável) e não guarda valor nenhum. Um período lido com
 * os dados de hoje guarda, cifrados, os valores APENAS dos alunos da medida — com o denominador e
 * sem texto livre. Um momento guardado sem cabeçalho de consolidação (anterior à consolidação, e
 * ainda por converter) não tem onde se apoiar: a medida nasce sem âncora, e o aviso di-lo.
 *
 * NENHUMA INFERÊNCIA: a âncora diz o que se viu, com que critério se escolheram os alunos e quando;
 * não diz porquê, não rotula alunos e não conclui sobre aprendizagens específicas.
 */
class BuildReadingAnchor
{
    /** A mesma capacidade Pro da Análise: a releitura é recusada pelo próprio serviço sem ela. */
    public const ANALYTICS_MODULE = BuildAssessmentTimeline::ANALYTICS_MODULE;

    public function __construct(
        protected BuildAssessmentTimeline $timeline,
        protected ClassDomainStudentReading $reading,
    ) {}

    /**
     * @param  list<Enrollment>  $participants  os alunos da medida (a turma inteira, numa medida da turma)
     * @param  array{leitura: string, criterio: string, dominio?: string|null}  $request  chaves já validadas na forma
     */
    public function build(SchoolClass $class, User $user, array $participants, array $request): BuiltReadingAnchor
    {
        if (! Gate::forUser($user)->allows('view', $class)) {
            return BuiltReadingAnchor::omitted(__('Só quem leciona a turma pode guardar a leitura de resultados que fundamenta uma medida.'));
        }

        try {
            $timeline = $this->timeline->for($class);
            $reading = $this->reading->for($timeline, $request['leitura'], $request['dominio'] ?? null);
        } catch (AdvancedAnalyticsUnavailable) {
            return BuiltReadingAnchor::omitted(__('A leitura de resultados não está disponível neste plano, por isso a medida ficou sem ela.'));
        }

        if ($reading['state'] !== 'ready') {
            return BuiltReadingAnchor::omitted(__('Aquela leitura de resultados já não se reproduz: a medida ficou sem ela.'));
        }

        $criterion = ReadingAnchorCriterion::from($request['criterio']);

        if (! $reading['criteria'][$criterion->value]['eligible']) {
            return BuiltReadingAnchor::omitted(__('O critério «:criterion» já não se aplica à escala daquele momento: a medida ficou sem a leitura.', ['criterion' => $criterion->label()]));
        }

        $point = $this->pointOf($timeline, $request['leitura']);
        $domainId = $reading['domain'] === null ? null : Domain::query()->where('ulid', $reading['domain']['ulid'])->value('id');

        $common = [
            'domain_id' => $domainId === null ? null : (int) $domainId,
            'criterion' => $criterion->value,
            'read_on' => Carbon::today()->toDateString(),
        ];

        if ($point['kind'] === 'kept_moment') {
            $moment = $this->momentOf($class, substr($request['leitura'], strlen('moment:')));

            if ($moment === null) {
                return BuiltReadingAnchor::omitted(__('Aquele momento guardado ainda não está integrado no histórico consolidado: a medida ficou sem a leitura.'));
            }

            return BuiltReadingAnchor::of([
                ...$common,
                'source_kind' => ReadingAnchorSource::Moment->value,
                'assessment_moment_id' => (int) $moment->getKey(),
                'basis' => null,
                'student_values' => null,
            ]);
        }

        return BuiltReadingAnchor::of([
            ...$common,
            'source_kind' => ReadingAnchorSource::Live->value,
            'assessment_moment_id' => null,
            'basis' => $this->liveBasis($class, $point, $reading),
            'student_values' => $this->valuesOf($participants, $reading),
        ]);
    }

    /**
     * A origem, o domínio, o critério e a data da leitura que o formulário pré-preenchido mostra,
     * lidos da mesma linha temporal da Análise. Um ponto ou um domínio que já não existam ficam a nulo
     * (ao gravar, `build()` diz que a medida ficou sem a leitura). Só apresentação: nada disto volta
     * no pedido de criação.
     *
     * @param  array{leitura: string, criterio: string, domain_ulid: string|null}  $reading
     * @return array{source: string|null, domain: string|null, criterion_label: string, date: string}
     *
     * @throws AdvancedAnalyticsUnavailable
     */
    public function summarise(SchoolClass $class, array $reading): array
    {
        $timeline = $this->timeline->for($class);
        $source = null;

        foreach ($timeline['points'] as $point) {
            if ($point['key'] === $reading['leitura']) {
                $source = (string) ($point['kind'] === 'kept_moment'
                    ? __('Momento guardado «:label»', ['label' => $point['label']])
                    : __('Período «:label», com os dados de hoje', ['label' => $point['label']]));
            }
        }

        $domain = $reading['domain_ulid'] === null ? (string) __('Resultado global') : null;

        foreach ($timeline['domains'] as $candidate) {
            if ($candidate['ulid'] === $reading['domain_ulid']) {
                $domain = (string) $candidate['name'];
            }
        }

        return [
            'source' => $source,
            'domain' => $domain,
            'criterion_label' => ReadingAnchorCriterion::from($reading['criterio'])->label(),
            'date' => Carbon::today()->toDateString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $timeline
     * @return array<string, mixed>
     */
    private function pointOf(array $timeline, string $key): array
    {
        foreach ($timeline['points'] as $point) {
            if ($point['key'] === $key) {
                return $point;
            }
        }

        throw new \LogicException('O ponto lido existe: a leitura acabou de o encontrar.');
    }

    private function momentOf(SchoolClass $class, string $exportUlid): ?AssessmentMoment
    {
        $export = EvaluationSheetExport::query()->where('class_id', $class->getKey())->where('ulid', $exportUlid)->first();

        if ($export === null) {
            return null;
        }

        return AssessmentMoment::query()
            ->where('class_id', $class->getKey())
            ->where('period_sheet_id', $export->getKey())
            ->where('status', AssessmentMomentStatus::Valid->value)
            ->first();
    }

    /**
     * A assinatura mínima do ponto lido: com que perfil, escala e pesos de domínio se leu, e quantos
     * alunos a turma tinha e quantos com valor. Para saber, depois, se dois pontos se comparam.
     *
     * @param  array<string, mixed>  $point
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    private function liveBasis(SchoolClass $class, array $point, array $reading): array
    {
        return [
            'point_key' => (string) $point['key'],
            'point_label' => (string) $point['label'],
            'profile_version_id' => $class->assessment_profile_version_id === null ? null : (int) $class->assessment_profile_version_id,
            'level_signature' => $point['level_signature'] ?? null,
            'percentage_signature' => $point['percentage_signature'] ?? null,
            'class_students' => (int) $reading['denominator'],
            'class_students_with_value' => (int) $reading['with_value'],
        ];
    }

    /**
     * Os valores dos alunos da medida, e só deles. Quem não tem valor fica listado como «sem dados»
     * (valor nulo), nunca como zero.
     *
     * @param  list<Enrollment>  $participants
     * @param  array<string, mixed>  $reading
     * @return list<array{enrollment_ulid: string, value: string|null, band_code: string|null, band_label: string|null}>
     */
    private function valuesOf(array $participants, array $reading): array
    {
        $byUlid = [];
        foreach ($reading['students'] as $student) {
            $byUlid[$student['enrollment_ulid']] = $student;
        }

        $values = [];
        foreach ($participants as $participant) {
            $student = $byUlid[$participant->ulid] ?? null;

            $values[] = [
                'enrollment_ulid' => (string) $participant->ulid,
                'value' => $student['value'] ?? null,
                'band_code' => $student['band_code'] ?? null,
                'band_label' => $student['band_label'] ?? null,
            ];
        }

        return $values;
    }
}

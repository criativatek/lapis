<?php

namespace App\Services\Assessment\Moments;

use App\Domain\Assessment\Bc;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Services\Assessment\BuildResultsProgression;
use App\Support\Assessment\AssessmentInterval;

/**
 * A COMPARAÇÃO ENTRE MOMENTOS CONSOLIDADOS — só LEITURA do que ficou guardado.
 *
 * Nenhum cálculo de avaliação: lê o conteúdo congelado dos momentos EM VIGOR de
 * uma turma (o estado `valid`; nunca um substituído nem um anulado) e põe-no lado
 * a lado. Nomes, números, domínios, escala, níveis e classificações são as cópias
 * literais de cada momento; nada vem da turma, do perfil ou da escala de hoje. A
 * única consulta ao estado vivo é o identificador da matrícula, para a ligação à
 * vista individual.
 *
 * UM MOMENTO QUE NÃO PASSA A VERIFICAÇÃO DE INTEGRIDADE fica de fora e é
 * assinalado (`excluded`): um conteúdo que já não corresponde ao seu próprio hash
 * não é prova de nada, e nunca é mostrado.
 *
 * COMPARÁVEL SÓ QUANDO SE DEMONSTRA. Entre cada par de momentos consecutivos da
 * seleção, os fatores da fundamentação (BasisFactors — os mesmos que uma
 * retificação regista) e os conteúdos dizem se os critérios foram os mesmos. Com
 * algum fator diferente o par é «não diretamente comparável»; sem fundamentação
 * registada (momentos restaurados ou antigos) a comparabilidade é «desconhecida».
 * Em qualquer dos dois casos os valores mostram-se lado a lado e NÃO se calcula
 * variação nenhuma.
 *
 * AS AVALIAÇÕES INTERCALARES entram na medida em que a fotografia guarda
 * resultados por aluno: o valor da leitura escolhida, o nível do resultado global
 * (só na leitura acumulada, que é a que o nível da fotografia descreve) e a média
 * por domínio. Não trazem classificação decidida comparável (ficam sem ela) nem,
 * na leitura circunscrita ao período, a distribuição por nível.
 *
 * ARITMÉTICA DECIMAL (Bc) e o arredondamento de apresentação do resto das
 * estatísticas: uma casa decimal, meio para cima.
 */
class CompareAssessmentMoments
{
    /** Quantos momentos, no máximo, se comparam de uma vez. */
    public const LIMIT = 8;

    public const ACCUMULATED = 'accumulated';

    public const PERIOD = 'period';

    public const COMPARABLE = 'comparable';

    public const NOT_COMPARABLE = 'not_comparable';

    public const UNKNOWN = 'unknown';

    /** O código do fator «sem fundamentação registada» (não existe nas retificações). */
    public const UNRECORDED = 'basis_unrecorded';

    /**
     * @param  list<string>|null  $momentUlids  a seleção; null = todos os em vigor
     * @param  'accumulated'|'period'  $reading
     * @return array<string, mixed>
     */
    public function for(SchoolClass $class, ?array $momentUlids = null, string $reading = self::ACCUMULATED, ?Enrollment $focus = null): array
    {
        $reading = $reading === self::PERIOD ? self::PERIOD : self::ACCUMULATED;

        $inForce = AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->where('status', AssessmentMomentStatus::Valid->value)
            ->orderBy('reference_date')
            ->orderBy('id')
            ->get();

        $selected = $momentUlids === null
            ? $inForce
            : $inForce->filter(fn (AssessmentMoment $moment): bool => in_array($moment->ulid, $momentUlids, true))->values();

        $truncated = $selected->count() > self::LIMIT;

        if ($truncated) {
            $selected = $selected->slice(-self::LIMIT)->values();
        }

        $selected->load(['periodSheet', 'accumulatedSheet', 'interimAssessment']);

        $contents = [];
        $excluded = [];

        foreach ($selected as $moment) {
            $content = $this->content($moment, $reading);

            if (is_string($content)) {
                $excluded[] = [
                    'ulid' => $moment->ulid,
                    'title' => $moment->label,
                    'reference_date' => $moment->reference_date->toDateString(),
                    'reason' => $content,
                    'reason_label' => $this->exclusionLabel($content),
                ];

                continue;
            }

            $contents[] = ['moment' => $moment, ...$content];
        }

        $contents = $this->withComparability($contents);
        $domains = $this->domains($contents);
        $figures = array_map(fn (array $content): array => $this->classFigures($content), $contents);

        return [
            'reading' => $reading,
            'limit' => self::LIMIT,
            'truncated' => $truncated,
            'enough' => count($contents) >= 2,
            'available' => $inForce->map(fn (AssessmentMoment $moment): array => [
                'ulid' => $moment->ulid,
                'title' => $moment->label,
                'kind_label' => $moment->kind->label(),
                'reference_date' => $moment->reference_date->toDateString(),
            ])->all(),
            'excluded' => $excluded,
            'moments' => array_map(fn (array $content): array => $this->momentHeader($content), $contents),
            'class' => $figures,
            'class_variations' => $this->variations($contents, array_map(fn (array $figure): ?string => $figure['mean'], $figures)),
            'domains' => $domains,
            'students' => $this->students($class, $contents),
            'focus' => $focus === null ? null : $this->focus($contents, $domains, $focus),
        ];
    }

    // ------------------------------------------------------------ conteúdo

    /**
     * O conteúdo normalizado de um momento, ou a razão (string) por que não se lê.
     *
     * @return array<string, mixed>|string
     */
    protected function content(AssessmentMoment $moment, string $reading): array|string
    {
        if ($moment->isInterim()) {
            $interim = $moment->interimAssessment;

            if ($interim === null) {
                return 'content_missing';
            }

            if (! $interim->isIntact()) {
                return 'integrity';
            }

            return $this->fromInterim((array) $interim->snapshot, (int) $interim->snapshot_version, $reading);
        }

        $sheet = $reading === self::PERIOD ? $moment->periodSheet : $moment->accumulatedSheet;

        if ($sheet === null) {
            // Um momento convertido do histórico anterior só tem UMA leitura; a outra nunca
            // foi guardada e não se inventa.
            return $moment->isLegacy() ? 'legacy_no_reading' : 'content_missing';
        }

        if (! $sheet->isIntact()) {
            return 'integrity';
        }

        $content = $this->fromSheet((array) $sheet->payload, $reading);

        // A leitura de um intervalo personalizado diz-se «ao intervalo», nunca «ao período».
        if ($sheet->hasCustomInterval()) {
            $content['reading_label'] = $reading === self::PERIOD
                ? 'Leitura circunscrita ao intervalo'
                : AssessmentInterval::accumulatedReadingLabel($moment->interval_ends_on);
        }

        return $content;
    }

    protected function exclusionLabel(string $reason): string
    {
        return match ($reason) {
            'integrity' => 'O conteúdo guardado já não corresponde ao registo original e por isso não é mostrado.',
            'legacy_no_reading' => 'Sem leitura: este momento foi guardado antes da consolidação histórica e só tem a outra leitura.',
            default => 'O conteúdo guardado desta leitura não está disponível.',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function fromSheet(array $payload, string $reading): array
    {
        $scale = $this->scale($payload['scale'] ?? null, 'name', 'levels', 'code', 'label');
        $domains = [];

        foreach ((array) ($payload['domains'] ?? []) as $domain) {
            if (is_array($domain) && isset($domain['domain_id'])) {
                $domains[(int) $domain['domain_id']] = [
                    'name' => (string) ($domain['name'] ?? ''),
                    'weight' => isset($domain['weight_percent']) ? (string) $domain['weight_percent'] : null,
                ];
            }
        }

        $students = [];

        foreach ((array) ($payload['students'] ?? []) as $row) {
            if (! is_array($row) || ! isset($row['enrollment_id'])) {
                continue;
            }

            $overall = (array) ($row['overall'] ?? []);
            $byDomain = [];

            foreach ((array) ($row['domains'] ?? []) as $cell) {
                if (is_array($cell) && isset($cell['domain_id'])) {
                    $byDomain[(int) $cell['domain_id']] = $this->figure(
                        $cell['normalized_value'] ?? null,
                        $this->level($cell['scale_level_code'] ?? null, $cell['scale_level_label'] ?? null, $scale),
                        (bool) ($cell['has_coverage_warning'] ?? false),
                    );
                }
            }

            $students[(int) $row['enrollment_id']] = [
                'name' => (string) ($row['name'] ?? ''),
                'number' => $row['class_number'] ?? null,
                'overall' => $this->figure(
                    $overall['normalized_value'] ?? null,
                    $this->level($overall['scale_level_code'] ?? null, $overall['scale_level_label'] ?? null, $scale),
                    (bool) ($overall['has_coverage_warning'] ?? false),
                ),
                'domains' => $byDomain,
                'classification' => $this->classification($row['classification'] ?? null, $scale),
            ];
        }

        return [
            'period_label' => isset($payload['period']['label']) ? (string) $payload['period']['label'] : null,
            'reading_label' => $this->readingLabel($reading),
            'scale' => $scale,
            'domains' => $domains,
            'students' => $students,
            'has_levels_overall' => true,
            'success' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    protected function fromInterim(array $snapshot, int $version, string $reading): array
    {
        $scale = $this->scale($snapshot['scale'] ?? null, 'name_snapshot', 'bands', 'code_snapshot', 'label_snapshot');
        $key = $reading === self::PERIOD ? 'weighted_average' : 'accumulated_average';
        $domains = [];

        foreach ((array) ($snapshot['domains'] ?? []) as $domain) {
            if (is_array($domain) && isset($domain['domain_id'])) {
                $domains[(int) $domain['domain_id']] = ['name' => (string) ($domain['label_snapshot'] ?? ''), 'weight' => null];
            }
        }

        $students = [];

        foreach ((array) ($snapshot['students'] ?? []) as $row) {
            if (! is_array($row) || ! isset($row['enrollment_id'])) {
                continue;
            }

            $byDomain = [];

            foreach ((array) ($row['domains'] ?? []) as $cell) {
                if (is_array($cell) && isset($cell['domain_id'])) {
                    // Sem nível: a menção da fotografia não diz a que leitura pertence.
                    $byDomain[(int) $cell['domain_id']] = $this->figure($cell[$key] ?? null, null, (bool) ($cell['coverage_warning'] ?? false));
                }
            }

            // O nível global da fotografia descreve a média ACUMULADA.
            $band = $reading === self::ACCUMULATED && is_array($row['band'] ?? null)
                ? $this->level($row['band']['code_snapshot'] ?? null, $row['band']['label_snapshot'] ?? null, $scale)
                : null;

            $students[(int) $row['enrollment_id']] = [
                'name' => (string) ($row['name_snapshot'] ?? ''),
                'number' => $row['class_number'] ?? null,
                'overall' => $this->figure($row[$key] ?? null, $band, (bool) ($row['coverage_warning'] ?? false)),
                'domains' => $byDomain,
                'classification' => null,
            ];
        }

        // Só da v3 em diante `success` conta as classificações atribuídas.
        $success = $version >= 3 && is_array($snapshot['summary']['success'] ?? null) ? $snapshot['summary']['success'] : null;

        return [
            'period_label' => isset($snapshot['period']['label_snapshot']) ? (string) $snapshot['period']['label_snapshot'] : null,
            'reading_label' => $this->readingLabel($reading),
            'scale' => $scale,
            'domains' => $domains,
            'students' => $students,
            'has_levels_overall' => $reading === self::ACCUMULATED,
            'success' => $success === null ? null : [
                'positive' => (int) ($success['succeeded'] ?? 0),
                'negative' => (int) ($success['failed'] ?? 0),
                'decided' => (int) ($success['placed'] ?? 0),
            ],
        ];
    }

    protected function readingLabel(string $reading): string
    {
        return $reading === self::PERIOD ? 'Leitura circunscrita ao período' : 'Leitura acumulada do ano';
    }

    /**
     * A escala de um conteúdo, na forma única {name, kind, levels[]} — a da pauta
     * e a da fotografia intercalar dizem-na com chaves diferentes.
     *
     * @return array{name: string, kind: string, levels: list<array{code: string, label: string, sequence: int, is_negative: bool}>}|null
     */
    protected function scale(mixed $raw, string $nameKey, string $levelsKey, string $codeKey, string $labelKey): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $levels = [];

        foreach ((array) ($raw[$levelsKey] ?? []) as $level) {
            if (is_array($level)) {
                $levels[] = [
                    'code' => (string) ($level[$codeKey] ?? ''),
                    'label' => (string) ($level[$labelKey] ?? ''),
                    'sequence' => (int) ($level['sequence'] ?? 0),
                    'is_negative' => (bool) ($level['is_negative'] ?? false),
                ];
            }
        }

        usort($levels, fn (array $a, array $b): int => $a['sequence'] <=> $b['sequence']);

        return ['name' => (string) ($raw[$nameKey] ?? ''), 'kind' => (string) ($raw['kind'] ?? ''), 'levels' => $levels];
    }

    /**
     * Um nível lido do conteúdo, posto na escala congelada quando ela o traz.
     *
     * @param  array<string, mixed>|null  $scale
     * @return array{code: string|null, label: string|null, sequence: int|null, is_negative: bool|null}|null
     */
    protected function level(mixed $code, mixed $label, ?array $scale): ?array
    {
        $code = $code === null || $code === '' ? null : (string) $code;
        $label = $label === null || $label === '' ? null : (string) $label;

        if ($code === null && $label === null) {
            return null;
        }

        foreach ($scale['levels'] ?? [] as $level) {
            if (($code !== null && $level['code'] === $code) || ($code === null && $level['label'] === $label)) {
                return $level;
            }
        }

        return ['code' => $code, 'label' => $label, 'sequence' => null, 'is_negative' => null];
    }

    /**
     * @param  array<string, mixed>|null  $level
     * @return array{value: string|null, level: array<string, mixed>|null, partial: bool}
     */
    protected function figure(mixed $value, ?array $level, bool $partial): array
    {
        return [
            'value' => $value !== null && is_numeric($value) ? (string) $value : null,
            'level' => $level,
            'partial' => $partial,
        ];
    }

    /**
     * A classificação decidida pelo professor, tal como a pauta a guardou. Uma
     * proposta que ninguém decidiu não é uma classificação.
     *
     * @param  array<string, mixed>|null  $scale
     * @return array{label: string, is_negative: bool|null}|null
     */
    protected function classification(mixed $raw, ?array $scale): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $level = $this->level($raw['final_scale_level_code'] ?? null, $raw['final_scale_level_label'] ?? null, $scale);

        if ($level !== null) {
            return ['label' => (string) ($level['label'] ?? $level['code']), 'is_negative' => $level['is_negative']];
        }

        $value = $raw['final_value'] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        $foreign = $raw['final_value_scale'] ?? null;

        return [
            'label' => (string) $value.($foreign === null ? '' : ' ('.$foreign.')'),
            'is_negative' => null,
        ];
    }

    // ------------------------------------------------------- comparabilidade

    /**
     * Acrescenta a cada momento (menos o primeiro) a comparabilidade com o
     * momento anterior da seleção.
     *
     * @param  list<array<string, mixed>>  $contents
     * @return list<array<string, mixed>>
     */
    protected function withComparability(array $contents): array
    {
        foreach ($contents as $index => $content) {
            $contents[$index]['comparability'] = $index === 0 ? null : $this->compare($contents[$index - 1], $content);
        }

        return $contents;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{status: string, previous_ulid: string, factors: list<array{code: string, label: string}>}
     */
    protected function compare(array $before, array $after): array
    {
        /** @var AssessmentMoment $oldMoment */
        $oldMoment = $before['moment'];
        /** @var AssessmentMoment $newMoment */
        $newMoment = $after['moment'];

        $oldProfile = is_array($oldMoment->basis['profile'] ?? null) ? $oldMoment->basis['profile'] : null;
        $newProfile = is_array($newMoment->basis['profile'] ?? null) ? $newMoment->basis['profile'] : null;

        $codes = BasisFactors::changed(
            $oldProfile,
            $newProfile,
            $before['scale'],
            $after['scale'],
            $this->weights($before['domains']),
            $this->weights($after['domains']),
        );

        $unrecorded = $oldProfile === null || $newProfile === null;
        $codes = array_values(array_filter($codes, fn (string $code): bool => $code !== 'previous_basis_unrecorded'));

        $factors = array_map(fn (string $code): array => ['code' => $code, 'label' => AssessmentMomentBasis::changeLabel($code)], $codes);

        if ($unrecorded) {
            $factors[] = ['code' => self::UNRECORDED, 'label' => 'fundamentação não registada'];
        }

        return [
            'status' => $codes !== [] ? self::NOT_COMPARABLE : ($unrecorded ? self::UNKNOWN : self::COMPARABLE),
            'previous_ulid' => $oldMoment->ulid,
            'factors' => $factors,
        ];
    }

    /**
     * Id do domínio => peso, por ordem de id: o que BasisFactors compara.
     *
     * @param  array<int, array{name: string, weight: string|null}>  $domains
     * @return array<int, string|null>
     */
    protected function weights(array $domains): array
    {
        $weights = array_map(fn (array $domain): ?string => $domain['weight'], $domains);
        ksort($weights);

        return $weights;
    }

    /**
     * A variação de cada momento em relação ao anterior, só quando o par é
     * comparável e os dois valores existem. Em pontos percentuais, sobre os
     * valores já arredondados para apresentação.
     *
     * @param  list<array<string, mixed>>  $contents
     * @param  list<string|null>  $values  um valor por momento
     * @return list<string|null>
     */
    protected function variations(array $contents, array $values): array
    {
        $out = [];

        foreach ($contents as $index => $content) {
            $out[] = $index > 0 && ($content['comparability']['status'] ?? null) === self::COMPARABLE
                ? $this->difference($values[$index - 1] ?? null, $values[$index] ?? null)
                : null;
        }

        return $out;
    }

    protected function difference(?string $before, ?string $after): ?string
    {
        if ($before === null || $after === null) {
            return null;
        }

        return Bc::round(Bc::sub($this->round($after), $this->round($before)), BuildResultsProgression::PRECISION, 'half_up');
    }

    /** @return numeric-string */
    protected function round(string $value): string
    {
        return Bc::round(Bc::of($value), BuildResultsProgression::PRECISION, 'half_up');
    }

    // ------------------------------------------------------------ apresentação

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected function momentHeader(array $content): array
    {
        /** @var AssessmentMoment $moment */
        $moment = $content['moment'];

        return [
            'ulid' => $moment->ulid,
            'title' => $moment->label,
            'kind' => $moment->kind->value,
            'kind_label' => $moment->kind->displayLabel($content['period_label']),
            'is_interim' => $moment->isInterim(),
            'period_label' => $content['period_label'],
            'reference_date' => $moment->reference_date->toDateString(),
            'version' => (int) $moment->version,
            'reading_label' => $content['reading_label'],
            'has_individual_data' => $content['students'] !== [],
            'has_levels' => $content['has_levels_overall'] && ($content['scale']['levels'] ?? []) !== [],
            // Null no primeiro momento: não há com quê o comparar.
            'comparability' => $content['comparability'],
        ];
    }

    /**
     * Os números da turma num momento, calculados sobre o que o conteúdo diz de
     * cada aluno (o mesmo caminho para pautas e fotografias).
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected function classFigures(array $content): array
    {
        $values = [];
        $counts = [];
        $positive = 0;
        $negative = 0;
        $decided = 0;

        foreach ($content['students'] as $student) {
            if ($student['overall']['value'] !== null) {
                $values[] = $student['overall']['value'];
            }

            $level = $student['overall']['level'];

            if ($level !== null && $level['code'] !== null) {
                $counts[$level['code']] = ($counts[$level['code']] ?? 0) + 1;
            }

            if ($student['classification'] !== null) {
                $decided++;
                $positive += $student['classification']['is_negative'] === false ? 1 : 0;
                $negative += $student['classification']['is_negative'] === true ? 1 : 0;
            }
        }

        $distribution = null;

        if ($content['has_levels_overall'] && ($content['scale']['levels'] ?? []) !== []) {
            $placed = array_sum($counts);
            $distribution = array_map(fn (array $level): array => [
                'code' => $level['code'],
                'label' => $level['label'],
                'is_negative' => $level['is_negative'],
                'count' => $counts[$level['code']] ?? 0,
                'percentage' => $placed === 0 ? null : Bc::round(Bc::mul(Bc::div((string) ($counts[$level['code']] ?? 0), (string) $placed), '100'), BuildResultsProgression::PRECISION, 'half_up'),
            ], $content['scale']['levels']);
        }

        return [
            'students_total' => count($content['students']),
            'evaluated' => count($values),
            'mean' => $this->mean($values),
            'distribution' => $distribution,
            'classifications' => $content['success'] ?? ($decided > 0 ? ['positive' => $positive, 'negative' => $negative, 'decided' => $decided] : null),
        ];
    }

    /**
     * Os domínios de todos os momentos, emparelhados pelo identificador
     * congelado, pela ordem em que aparecem; o nome é o do momento mais recente
     * em que existem. Um domínio que só existe num momento tem célula só nele.
     *
     * @param  list<array<string, mixed>>  $contents
     * @return list<array<string, mixed>>
     */
    protected function domains(array $contents): array
    {
        $names = [];

        foreach ($contents as $content) {
            foreach ($content['domains'] as $id => $domain) {
                $names[$id] = $domain['name'];
            }
        }

        $rows = [];

        foreach ($names as $id => $name) {
            $cells = [];
            $means = [];

            foreach ($contents as $content) {
                if (! array_key_exists($id, $content['domains'])) {
                    $cells[] = null;
                    $means[] = null;

                    continue;
                }

                $values = [];

                foreach ($content['students'] as $student) {
                    $value = $student['domains'][$id]['value'] ?? null;

                    if ($value !== null) {
                        $values[] = $value;
                    }
                }

                $mean = $this->mean($values);
                $means[] = $mean;
                $cells[] = ['evaluated' => count($values), 'mean' => $mean, 'weight' => $content['domains'][$id]['weight']];
            }

            $rows[] = [
                'domain_id' => $id,
                'name' => $name,
                'cells' => $cells,
                'variations' => $this->variations($contents, $means),
            ];
        }

        return $rows;
    }

    /**
     * Os alunos de todos os momentos, identificados pela matrícula congelada. O
     * nome e o número são os do momento mais recente em que o aluno aparece.
     *
     * @param  list<array<string, mixed>>  $contents
     * @return list<array<string, mixed>>
     */
    protected function students(SchoolClass $class, array $contents): array
    {
        $ids = [];

        foreach ($contents as $content) {
            foreach (array_keys($content['students']) as $id) {
                $ids[(int) $id] = (int) $id;
            }
        }

        $ids = array_values($ids);
        $ulids = $this->enrollmentUlids($class, $ids);
        $rows = [];

        foreach ($ids as $id) {
            $rows[] = $this->studentRow($id, $ulids[$id] ?? null, $contents);
        }

        usort($rows, function (array $a, array $b): int {
            $byNumber = ($a['number'] === null ? PHP_INT_MAX : (int) $a['number']) <=> ($b['number'] === null ? PHP_INT_MAX : (int) $b['number']);

            return $byNumber !== 0 ? $byNumber : strcmp(mb_strtolower((string) $a['name']), mb_strtolower((string) $b['name']));
        });

        return $rows;
    }

    /**
     * A vista individual: o aluno pedido, com os domínios.
     *
     * @param  list<array<string, mixed>>  $contents
     * @param  list<array<string, mixed>>  $domains
     * @return array<string, mixed>
     */
    protected function focus(array $contents, array $domains, Enrollment $focus): array
    {
        $id = (int) $focus->getKey();
        $row = $this->studentRow($id, $focus->ulid, $contents);
        $row['domain_cells'] = [];
        $row['domain_variations'] = [];

        foreach ($domains as $domain) {
            $cells = [];
            $values = [];

            foreach ($contents as $content) {
                $cell = $content['students'][$id]['domains'][$domain['domain_id']] ?? null;
                $cells[] = $cell;
                $values[] = $cell['value'] ?? null;
            }

            $row['domain_cells'][] = $cells;
            $row['domain_variations'][] = $this->variations($contents, $values);
        }

        return $row;
    }

    /**
     * @param  list<array<string, mixed>>  $contents
     * @return array<string, mixed>
     */
    protected function studentRow(int $id, ?string $ulid, array $contents): array
    {
        $name = null;
        $number = null;
        $cells = [];
        $values = [];

        foreach ($contents as $content) {
            $student = $content['students'][$id] ?? null;

            if ($student !== null) {
                $name = $student['name'];
                $number = $student['number'];
            }

            $cells[] = $student === null ? null : [
                'value' => $student['overall']['value'],
                'level' => $student['overall']['level'],
                'partial' => $student['overall']['partial'],
                'classification' => $student['classification'],
            ];
            $values[] = $student['overall']['value'] ?? null;
        }

        return [
            'enrollment_ulid' => $ulid,
            'name' => $name,
            'number' => $number,
            'cells' => $cells,
            'variations' => $this->variations($contents, $values),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    protected function enrollmentUlids(SchoolClass $class, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<int, string> */
        return Enrollment::query()
            ->where('class_id', $class->id)
            ->whereIn('id', $ids)
            ->pluck('ulid', 'id')
            ->all();
    }

    /**
     * @param  list<string>  $values
     */
    protected function mean(array $values): ?string
    {
        if ($values === []) {
            return null;
        }

        $total = '0';

        foreach ($values as $value) {
            $total = Bc::add($total, Bc::of($value));
        }

        return Bc::round(Bc::div($total, (string) count($values)), BuildResultsProgression::PRECISION, 'half_up');
    }
}

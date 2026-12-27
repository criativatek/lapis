<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Models\AcademicPeriod;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassDomainReassociation;
use App\Models\ClassificationScope;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\ItemDomainAllocation;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reassociar, em conjunto, os elementos de avaliação de uma turma aos domínios
 * do perfil em vigor (decisão 9.6).
 *
 * Quando a turma muda para um perfil de outra disciplina — ou para uma versão
 * que retira domínios —, as perguntas dos elementos continuam alocadas aos
 * domínios antigos: ficam guardadas, mas «fora do cálculo do período», e os elementos
 * deixam de contar. Aqui diz-se, uma vez por domínio antigo, a que domínio
 * atual passa o que lá estava — em vez de elemento a elemento.
 *
 * O QUE ESTA OPERAÇÃO FAZ: move a alocação de cada pergunta do domínio de
 * origem para o de destino. Se a pergunta já tem alocação ao destino, FUNDE
 * (soma as percentagens numa só linha): a soma por pergunta continua a ser 100 %
 * e nenhuma pergunta conta duas vezes no mesmo domínio.
 *
 * O QUE NUNCA FAZ: não toca em pontuações, cotações, momentos consolidados nem
 * pautas guardadas, nem em decisões confirmadas ou publicadas — só refresca as
 * propostas ABERTAS, como a migração de perfil. O estado anterior exato de cada
 * alocação tocada fica num registo imutável (ClassDomainReassociation).
 */
class ReassociateClassDomains
{
    public function __construct(
        protected RemovedDomainContext $removedDomains,
        protected ProposalImpactPreview $impact,
        protected ProposeClassifications $proposer,
        protected AuditLog $audit,
    ) {}

    /**
     * Os domínios fora do cálculo do período que os elementos da turma ainda usam,
     * os destinos possíveis e uma sugestão por nome igual.
     *
     * @return array{
     *     sources: list<array<string, mixed>>,
     *     targets: list<array<string, mixed>>,
     *     has_profile: bool
     * }
     */
    public function state(SchoolClass $class): array
    {
        $version = $class->profileVersion;

        if ($version === null) {
            return ['sources' => [], 'targets' => [], 'has_profile' => false];
        }

        $currentIds = $this->currentDomainIds($class);
        $usage = $this->usage($class);

        $targetDomains = Domain::query()
            ->whereIn('id', $currentIds)
            ->orderBy('sequence')->get();

        // Domínios atuais que alguma pergunta da turma já usa: «inalterados» para
        // quem os usa; os restantes são «novos» para estes elementos.
        $targets = array_values($targetDomains->map(fn (Domain $domain): array => [
            'id' => (int) $domain->getKey(),
            'ulid' => $domain->ulid,
            'name' => $domain->name,
            'status' => isset($usage[(int) $domain->getKey()]) ? 'unchanged' : 'new',
        ])->all());

        $outside = array_values(array_diff(array_keys($usage), $currentIds));
        $context = $this->removedDomains->for($class, $outside);

        $domains = Domain::query()->with('subject')->whereIn('id', $outside)->get()->keyBy('id');

        $sources = [];
        foreach ($outside as $domainId) {
            $domain = $domains->get($domainId);
            $used = $usage[$domainId];

            $sources[] = [
                'id' => $domainId,
                'ulid' => $domain?->ulid,
                'name' => $context[$domainId]['name'] ?? $domain?->name,
                'subject' => $domain?->subject?->name,
                'last_version_number' => $context[$domainId]['last_version_number'] ?? null,
                'note' => $context[$domainId]['note'] ?? null,
                'status' => 'removed',
                'element_count' => count($used['instruments']),
                'item_count' => count($used['items']),
                'has_scores' => $used['has_scores'],
                'suggested_target_id' => $this->suggest((string) $context[$domainId]['name'], $targetDomains),
            ];
        }

        usort($sources, fn (array $a, array $b): int => [$a['subject'], $a['name']] <=> [$b['subject'], $b['name']]);

        return ['sources' => $sources, 'targets' => $targets, 'has_profile' => true];
    }

    /**
     * O impacto nas propostas abertas, SEM escrever nada: as alocações reescrevem-se
     * numa transação que se desfaz sempre, e é sobre esse estado hipotético que o
     * motor calcula o «depois».
     *
     * @param  array<int, int|null>  $mapping  domínio de origem => domínio de destino (ou null)
     * @return array<string, mixed>
     */
    public function preview(SchoolClass $class, array $mapping): array
    {
        $mapping = $this->validated($class, $mapping);
        $version = $class->profileVersion;
        /** @var AssessmentProfileVersion $version */
        DB::beginTransaction();

        try {
            $this->rewrite($class, $mapping);
            $impact = $this->impact->forClass($class, $version, $version);
        } finally {
            DB::rollBack();
        }

        return [
            ...$impact,
            'mapped_count' => count(array_filter($mapping, fn ($target): bool => $target !== null)),
            'kept_outside_count' => count(array_filter($mapping, fn ($target): bool => $target === null)),
        ];
    }

    /**
     * @param  array<int, int|null>  $mapping
     *
     * @throws ValidationException
     */
    public function apply(SchoolClass $class, array $mapping, string $reason, User $actor, ?User $onBehalfOf = null): ClassDomainReassociation
    {
        return DB::transaction(function () use ($class, $mapping, $reason, $actor, $onBehalfOf): ClassDomainReassociation {
            // Lock the class and re-read it inside the transaction: the version in
            // force and the allocations are validated against what is real now.
            $locked = SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->firstOrFail();

            // Os elementos também: a gravação de um elemento bloqueia-o a ele
            // (InstrumentBuilder) e não a turma. Sem isto, gravar e reassociar ao
            // mesmo tempo somava as duas repartições (questões acima de 100 %).
            // Por ordem de id, para duas reassociações não se cruzarem.
            Instrument::query()->where('class_id', $locked->getKey())->orderBy('id')->lockForUpdate()->pluck('id');

            $mapping = $this->validated($locked, $mapping);

            if (count(array_filter($mapping, fn ($target): bool => $target !== null)) === 0) {
                throw ValidationException::withMessages(['mapping' => __('Escolha pelo menos um domínio de destino.')]);
            }

            $version = $locked->profileVersion;
            /** @var AssessmentProfileVersion $version */

            // O impacto que fica registado é o do estado hipotético, calculado
            // antes de escrever (e desfeito), tal como o que se mostrou.
            $preview = $this->preview($locked, $mapping);

            [$before, $after] = $this->rewrite($locked, $mapping);

            $periods = AcademicPeriod::query()
                ->where('academic_year_id', $locked->academic_year_id)
                ->orderBy('sequence')->get();

            // Refresh only the open proposals — never create new ones the teacher
            // did not see, never touch a confirmed or published decision.
            foreach ($periods as $period) {
                foreach ([ClassificationScope::Period, ClassificationScope::Accumulated] as $scope) {
                    $this->proposer->forPeriod($locked, $period, $scope, refreshOnly: true);
                }
            }

            $record = ClassDomainReassociation::create([
                'class_id' => $locked->id,
                'profile_version_id' => $version->id,
                'mapping' => $mapping,
                'allocations_before' => $before,
                'allocations_after' => $after,
                'impact_preview' => $preview,
                'affected_enrollment_count' => $preview['affected_enrollment_count'],
                'recalculated_result_count' => $preview['recalculated_result_count'],
                'reason' => $reason,
                'confirmed_by' => $actor->id,
                'on_behalf_of_user_id' => $onBehalfOf?->id,
                'confirmed_at' => now(),
            ]);

            $questions = count(array_unique(array_map(fn (array $row): int => $row['instrument_item_id'], $before)));

            $this->audit->record(
                'class.domains_reassociated',
                $locked,
                $actor,
                "Elementos da turma associados aos domínios do perfil atual: {$questions} perguntas, {$preview['affected_enrollment_count']} alunos com a proposta alterada.",
                [
                    'mapping' => $mapping,
                    'question_count' => $questions,
                    'affected_enrollment_count' => $preview['affected_enrollment_count'],
                    'recalculated_result_count' => $preview['recalculated_result_count'],
                    'reason' => $reason,
                    'reassociation_id' => $record->id,
                    // Acesso técnico (ADR-0014): o ator é o administrador e o
                    // evento diz em nome de quem; o controlador é que decide.
                    ...($onBehalfOf === null ? [] : [
                        'acting_as_user_id' => $onBehalfOf->id,
                        'technical_access' => true,
                    ]),
                ],
            );

            return $record;
        });
    }

    /**
     * Quantos domínios fora do cálculo a turma ainda tem em alocações — o que a
     * página da turma precisa para oferecer a ligação. Barato: uma só consulta.
     */
    public function outsideCount(SchoolClass $class): int
    {
        if ($class->profileVersion === null) {
            return 0;
        }

        return ItemDomainAllocation::query()
            ->join('instrument_items', 'instrument_items.id', '=', 'item_domain_allocations.instrument_item_id')
            ->join('instruments', 'instruments.id', '=', 'instrument_items.instrument_id')
            ->where('instruments.class_id', $class->getKey())
            ->whereNull('instruments.deleted_at')
            ->whereNotIn('item_domain_allocations.domain_id', $this->currentDomainIds($class) ?: [0])
            ->distinct()
            ->count('item_domain_allocations.domain_id');
    }

    /**
     * Valida o mapeamento contra o estado real e devolve-o normalizado
     * (inteiros; destino null = «manter fora do cálculo»).
     *
     * @param  array<int|string, int|string|null>  $mapping
     * @return array<int, int|null>
     *
     * @throws ValidationException
     */
    protected function validated(SchoolClass $class, array $mapping): array
    {
        if ($class->profileVersion === null) {
            throw ValidationException::withMessages(['mapping' => __('Esta turma não tem um perfil de avaliação ativo — não há domínios a que associar as perguntas.')]);
        }

        $currentIds = $this->currentDomainIds($class);
        $outside = array_diff(array_keys($this->usage($class)), $currentIds);
        $clean = [];

        foreach ($mapping as $origin => $target) {
            $origin = (int) $origin;
            $target = $target === null || $target === '' ? null : (int) $target;

            if (! in_array($origin, $outside, true)) {
                throw ValidationException::withMessages(['mapping' => __('O domínio de origem não está fora do cálculo do período desta turma.')]);
            }

            if ($target !== null && ! in_array($target, $currentIds, true)) {
                throw ValidationException::withMessages(['mapping' => __('O domínio de destino não pertence ao perfil atual da turma.')]);
            }

            $clean[$origin] = $target;
        }

        return $clean;
    }

    /**
     * Move/funde as alocações segundo o mapeamento e devolve o estado exato
     * antes e depois, uma linha por (pergunta, domínio). Não valida nem
     * refresca: quem chama decide se é para ficar (apply) ou se desfaz (preview).
     *
     * @param  array<int, int|null>  $mapping
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    protected function rewrite(SchoolClass $class, array $mapping): array
    {
        $moves = array_filter($mapping, fn ($target): bool => $target !== null);

        if ($moves === []) {
            return [[], []];
        }

        $itemIds = ItemDomainAllocation::query()
            ->join('instrument_items', 'instrument_items.id', '=', 'item_domain_allocations.instrument_item_id')
            ->join('instruments', 'instruments.id', '=', 'instrument_items.instrument_id')
            ->where('instruments.class_id', $class->getKey())
            ->whereNull('instruments.deleted_at')
            ->whereIn('item_domain_allocations.domain_id', array_keys($moves))
            ->pluck('item_domain_allocations.instrument_item_id')
            ->unique()->values()->all();

        $allocations = ItemDomainAllocation::query()
            ->with('item')
            ->whereIn('instrument_item_id', $itemIds)
            ->orderBy('instrument_item_id')->orderBy('id')
            ->get()
            ->groupBy('instrument_item_id');

        $before = [];
        $after = [];

        foreach ($allocations as $itemId => $rows) {
            /** @var Collection<int, ItemDomainAllocation> $rows */
            $item = $rows->first()->item;
            $final = [];

            foreach ($rows as $row) {
                $before[] = $this->line($item->instrument_id, (int) $itemId, (string) $item->code, (int) $row->domain_id, (string) $row->allocation_percent);

                $domainId = (int) $row->domain_id;
                $domainId = $moves[$domainId] ?? $domainId;
                $final[$domainId] = Bc::truncate(Bc::add(Bc::of($final[$domainId] ?? '0'), Bc::of((string) $row->allocation_percent)), 4);
            }

            // Primeiro o que sai, depois o que se atualiza ou entra: a restrição
            // única (pergunta, domínio) nunca se viola a meio.
            foreach ($rows as $row) {
                if (! array_key_exists((int) $row->domain_id, $final)) {
                    $row->delete();
                }
            }

            $existing = $rows->filter(fn (ItemDomainAllocation $row): bool => array_key_exists((int) $row->domain_id, $final))->keyBy('domain_id');

            foreach ($final as $domainId => $percent) {
                if ($existing->has($domainId)) {
                    $row = $existing->get($domainId);
                    if (Bc::compare(Bc::of((string) $row->allocation_percent), $percent) !== 0) {
                        $row->update(['allocation_percent' => $percent]);
                    }
                } else {
                    ItemDomainAllocation::create([
                        'instrument_item_id' => $itemId,
                        'domain_id' => $domainId,
                        'allocation_percent' => $percent,
                    ]);
                }

                $after[] = $this->line($item->instrument_id, (int) $itemId, (string) $item->code, $domainId, $percent);
            }
        }

        return [$before, $after];
    }

    /**
     * @return array{instrument_id: int, instrument_item_id: int, item_code: string, domain_id: int, allocation_percent: string}
     */
    protected function line(int $instrumentId, int $itemId, string $code, int $domainId, string $percent): array
    {
        return [
            'instrument_id' => $instrumentId,
            'instrument_item_id' => $itemId,
            'item_code' => $code,
            'domain_id' => $domainId,
            'allocation_percent' => Bc::truncate(Bc::of($percent), 4),
        ];
    }

    /**
     * @return list<int>
     */
    protected function currentDomainIds(SchoolClass $class): array
    {
        return $class->profileVersion === null
            ? []
            : array_values($class->profileVersion->domains()->pluck('domain_id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * Que domínios as perguntas dos elementos da turma usam: por domínio, os
     * elementos e as perguntas, e se alguma dessas perguntas já tem pontuações.
     *
     * @return array<int, array{instruments: array<int, true>, items: array<int, true>, has_scores: bool}>
     */
    protected function usage(SchoolClass $class): array
    {
        $rows = ItemDomainAllocation::query()
            ->join('instrument_items', 'instrument_items.id', '=', 'item_domain_allocations.instrument_item_id')
            ->join('instruments', 'instruments.id', '=', 'instrument_items.instrument_id')
            ->where('instruments.class_id', $class->getKey())
            ->whereNull('instruments.deleted_at')
            ->get(['item_domain_allocations.domain_id', 'item_domain_allocations.instrument_item_id', 'instrument_items.instrument_id']);

        $usage = [];
        foreach ($rows as $row) {
            $domainId = (int) $row->domain_id;
            $usage[$domainId] ??= ['instruments' => [], 'items' => [], 'has_scores' => false];
            $usage[$domainId]['instruments'][(int) $row->getAttribute('instrument_id')] = true;
            $usage[$domainId]['items'][(int) $row->instrument_item_id] = true;
        }

        $scored = StudentItemScore::query()
            ->whereIn('instrument_id', Instrument::query()->where('class_id', $class->getKey())->select('id'))
            ->where('result_state', '!=', 'pending')
            ->distinct()->pluck('instrument_item_id')->flip();

        foreach ($usage as $domainId => $used) {
            foreach (array_keys($used['items']) as $itemId) {
                if ($scored->has($itemId)) {
                    $usage[$domainId]['has_scores'] = true;
                    break;
                }
            }
        }

        return $usage;
    }

    /**
     * O domínio atual com o mesmo nome (sem acentos nem maiúsculas), quando há um
     * só. Uma sugestão que o professor confirma, nunca uma decisão.
     *
     * @param  Collection<int, Domain>  $targets
     */
    protected function suggest(string $name, Collection $targets): ?int
    {
        $needle = $this->normalise($name);

        if ($needle === '') {
            return null;
        }

        $matches = $targets->filter(fn (Domain $domain): bool => $this->normalise($domain->name) === $needle);

        return $matches->count() === 1 ? (int) $matches->first()->getKey() : null;
    }

    protected function normalise(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        if ($transliterated !== false) {
            $text = $transliterated;
        }

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]/', ' ', $text)));
    }
}

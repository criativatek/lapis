<?php

namespace App\Http\Requests;

use App\Http\Requests\Assessment\UpdateInstrumentItemNotesRequest;
use App\Models\AcademicPeriod;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\InstrumentType;
use App\Models\SchoolClass;
use App\Rules\BelongsToCurrentOrganization;
use App\Rules\FitsStoredColumn;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Shape validation for an instrument and its items. The multi-row rules — domain
 * allocations totalling 100%, item points matching the declared total — live in
 * InstrumentBuilder, since they span rows.
 */
class InstrumentRequest extends FormRequest
{
    /**
     * Authorization is also checked here, not only in the controller: a
     * FormRequest's own validation runs on container resolution, before the
     * controller method body — including its Gate::authorize() call — ever
     * executes. Without this, a teacher outside the class would get a 422 for
     * a malformed payload instead of the 403 the route is supposed to give,
     * because validation always wins the race against the controller. Route
     * parameters are already bound (SubstituteBindings runs first), so both
     * store()'s {class} and update()'s {instrument} are available here.
     */
    public function authorize(): bool|Response
    {
        $instrument = $this->route('instrument');

        // `inspect` devolve a razão («turma arquivada…») que o 403 então mostra.
        if ($instrument instanceof Instrument) {
            return Gate::inspect('assess', $instrument->schoolClass);
        }

        $class = $this->route('class');

        if ($class instanceof SchoolClass) {
            return Gate::inspect('assess', $class);
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'quick' => ['sometimes', 'boolean'],
            'submission_intent' => ['required', Rule::in(['save', 'prepare'])],
            // R7: o impacto que o professor viu e confirmou (InstrumentChangeImpact).
            'impact_fingerprint' => ['nullable', 'string', 'size:64'],
            'title' => ['required', 'string', 'max:200'],
            'academic_period_id' => ['required', new BelongsToCurrentOrganization(AcademicPeriod::class)],
            // Instrument types may be system-wide (organization_id NULL); the rule
            // runs through the model, whose visibility scope allows both. 0 is
            // never a real id (they start at 1) — it's the "Outro" sentinel, and
            // InstrumentController resolves it into a real (possibly brand-new)
            // InstrumentType from custom_instrument_type_name before this reaches
            // InstrumentBuilder, so it never needs to belong to the organization
            // itself.
            'instrument_type_id' => [
                'required',
                'integer',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ((int) $value === 0) {
                        return;
                    }

                    (new BelongsToCurrentOrganization(InstrumentType::class))->validate($attribute, $value, $fail);
                },
            ],
            'custom_instrument_type_name' => ['required_if:instrument_type_id,0', 'nullable', 'string', 'max:80'],
            'applied_on' => ['required', 'date'],
            // 'cancelled' is deliberately excluded: only InstrumentController::cancel()
            // may set it (it also records the mandatory reason and the status to
            // restore on revert), and only revertCancellation() may clear it. Allowing
            // it here would let a generic update silently produce a "cancelled"
            // instrument with none of that bookkeeping, which then crashes revert.
            'purpose' => ['required', Rule::in(['diagnostic', 'formative', 'summative', 'other'])],
            // Required on update — an existing instrument's own value must
            // always be explicit. Optional on create only: leaving it out of
            // the request entirely just means it is not validated here.
            // 'sometimes' means "validate as boolean if present, skip
            // silently if absent". Whatever value is sent, a diagnostic
            // purpose ALWAYS overrides it to false — on create AND on update
            // (InstrumentEligibility) — via InstrumentBuilder's
            // applyDiagnosticDefault() and, as the last-resort guarantee,
            // Instrument::booted()'s `saving` hook.
            'counts_toward_classification' => [$this->route('instrument') instanceof Instrument ? 'required' : 'sometimes', 'boolean'],
            // multiple_of runs on BigDecimal (brick/math), not float — the
            // 0.25 grain every points input in the form already declares via
            // step="0.25" is enforced exactly, never by a float comparison
            // that a value like 7.1428... could slip past.
            'total_points' => [
                Rule::when($this->isPreparing(), 'required', 'nullable'),
                'numeric',
                'min:0',
                'multiple_of:0.25',
            ],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'allow_bonus' => ['required', 'boolean', Rule::when($this->boolean('quick'), 'declined')],
            'internal_notes' => ['nullable', 'string'],

            // Optional: an instrument with no groups submitted gets the implicit
            // one, so a simple test never has to declare structure. Labels are
            // not unique — two groups may share a name, since identity is the
            // ulid. Cross-instrument tampering is caught in the controller,
            // which knows which instrument is being edited.
            'groups' => ['sometimes', 'array', Rule::when($this->boolean('quick'), 'size:1')],
            'groups.*.ulid' => ['nullable', 'string', new BelongsToCurrentOrganization(InstrumentGroup::class, 'ulid')],
            'groups.*.label' => ['nullable', 'string', 'max:120', Rule::when($this->boolean('quick'), 'prohibited')],

            'items' => [Rule::when($this->isPreparing(), 'required', 'sometimes'), 'array', Rule::when($this->isPreparing(), 'min:1')],
            'items.*' => ['array'],
            'items.*.ulid' => ['nullable', 'string', new BelongsToCurrentOrganization(InstrumentItem::class, 'ulid')],
            // Which submitted group the question sits in. A code is unique
            // within its group, not across the instrument — that rule spans
            // rows, so it lives in InstrumentBuilder::guard().
            'items.*.group_index' => [
                'nullable',
                'integer',
                'min:0',
                Rule::when($this->boolean('quick'), Rule::in([0])),
            ],
            'items.*.code' => [
                'required',
                'string',
                'max:16',
            ],
            'items.*.label' => ['nullable', 'string', 'max:500'],
            'items.*.criterion_note' => ['nullable', 'string', 'max:'.UpdateInstrumentItemNotesRequest::NOTE_MAX_LENGTH, new FitsStoredColumn('O texto dos critérios de correção da questão')],
            'items.*.points_possible' => [
                Rule::when($this->isPreparing(), 'required', 'nullable'),
                'numeric',
                'min:0',
                'multiple_of:0.25',
            ],
            'items.*.is_bonus' => ['nullable', 'boolean', Rule::when($this->boolean('quick'), 'declined')],
            'items.*.domains' => [
                Rule::when(
                    $this->boolean('quick') && $this->isPreparing(),
                    ['required', 'array', 'min:1'],
                    ['nullable', 'array'],
                ),
            ],
            'items.*.domains.*.domain_id' => ['required', new BelongsToCurrentOrganization(Domain::class)],
            'items.*.domains.*.allocation_percent' => [
                'required',
                'numeric',
                'min:0',
                'max:100',
            ],
        ];
    }

    /**
     * Os nomes que o professor vê nas mensagens: «O campo cotação da questão…»
     * em vez de «O campo items.2.points_possible…». O formulário já diz de que
     * questão se trata; aqui diz-se só de que campo.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => 'designação',
            'academic_period_id' => 'período',
            'instrument_type_id' => 'tipo',
            'custom_instrument_type_name' => 'designação do tipo',
            'applied_on' => 'data',
            'purpose' => 'finalidade',
            'total_points' => 'cotação total',
            'groups.*.label' => 'nome do grupo',
            'items.*.code' => 'código da questão',
            'items.*.label' => 'enunciado da questão',
            'items.*.criterion_note' => 'critérios de correção da questão',
            'items.*.points_possible' => 'cotação da questão',
            'items.*.domains' => 'domínios da questão',
            'items.*.domains.*.domain_id' => 'domínio',
            'items.*.domains.*.allocation_percent' => 'percentagem do domínio',
        ];
    }

    /**
     * IDs may belong to the current organization and still be wrong for this
     * class. These checks bind periods to its academic year and domains to its
     * active profile version, for both quick and detailed creation.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $class = $this->schoolClass();

            if ($class === null) {
                return;
            }

            $periodId = $this->input('academic_period_id');

            if ($periodId !== null && ! AcademicPeriod::whereKey($periodId)
                ->where('academic_year_id', $class->academic_year_id)->exists()) {
                $validator->errors()->add('academic_period_id', 'O período selecionado não pertence ao ano letivo da turma.');
            }

            $validDomainIds = $class->profileVersion?->domains()->pluck('domain_id') ?? collect();
            $items = $this->input('items', []);

            $instrument = $this->route('instrument');
            if ($instrument instanceof Instrument) {
                $ownGroupUlids = $instrument->groups()->pluck('ulid');
                foreach ($this->input('groups', []) as $groupIndex => $group) {
                    if (is_array($group) && isset($group['ulid']) && ! $ownGroupUlids->contains($group['ulid'])) {
                        $validator->errors()->add("groups.{$groupIndex}.ulid", 'O grupo selecionado não pertence a esta grelha de correção.');
                    }
                }

                $ownItemUlids = $instrument->items()->pluck('ulid');
                foreach (is_array($items) ? $items : [] as $itemIndex => $item) {
                    if (is_array($item) && isset($item['ulid']) && ! $ownItemUlids->contains($item['ulid'])) {
                        $validator->errors()->add("items.{$itemIndex}.ulid", 'A questão selecionada não pertence a esta grelha de correção.');
                    }
                }
            }

            if (! is_array($items)) {
                return;
            }

            $keptAllocations = $instrument instanceof Instrument
                ? $this->removedDomainAllocations($instrument, $validDomainIds->all())
                : [];

            foreach ($items as $itemIndex => $item) {
                if (! is_array($item) || ! is_array($item['domains'] ?? null)) {
                    continue;
                }

                if ($this->boolean('quick') && ($item['code'] ?? null) !== 'Q'.($itemIndex + 1)) {
                    $validator->errors()->add(
                        "items.{$itemIndex}.code",
                        'As questões da Criação simples têm de seguir a ordem Q1, Q2, Q3…',
                    );
                }

                $seenDomainIds = [];

                foreach ($item['domains'] as $allocationIndex => $allocation) {
                    if (! is_array($allocation) || ! isset($allocation['domain_id'])) {
                        continue;
                    }

                    $domainId = (int) $allocation['domain_id'];

                    if (isset($seenDomainIds[$domainId])) {
                        $validator->errors()->add(
                            "items.{$itemIndex}.domains.{$allocationIndex}.domain_id",
                            'Cada domínio só pode aparecer uma vez por questão.',
                        );

                        continue;
                    }

                    $seenDomainIds[$domainId] = true;

                    if ($validDomainIds->contains($domainId)) {
                        continue;
                    }

                    // Um domínio retirado do perfil que ESTA questão já tinha,
                    // na mesma percentagem, grava-se como está (domain-model
                    // 9.6): nada de novo se associa a ele.
                    $itemUlid = is_string($item['ulid'] ?? null) ? $item['ulid'] : '';
                    $kept = $keptAllocations[$itemUlid][$domainId] ?? null;

                    if ($kept !== null && $this->sameAllocation($kept, $allocation['allocation_percent'] ?? null)) {
                        // Vale uma só vez: a mesma questão repetida no pedido não a herda.
                        unset($keptAllocations[$itemUlid][$domainId]);

                        continue;
                    }

                    $validator->errors()->add(
                        "items.{$itemIndex}.domains.{$allocationIndex}.domain_id",
                        'O domínio selecionado não pertence ao perfil ativo da turma.',
                    );

                    break;
                }
            }
        }];
    }

    /**
     * As associações a domínios fora do perfil ativo que as questões deste
     * elemento JÁ TÊM gravadas.
     *
     * @param  array<int, mixed>  $validDomainIds
     * @return array<string, array<int, array{percent: float, points: float}>> ulid da questão => domínio => associação
     */
    protected function removedDomainAllocations(Instrument $instrument, array $validDomainIds): array
    {
        $valid = array_map(intval(...), $validDomainIds);
        $kept = [];

        foreach ($instrument->items()->with('domainAllocations')->get() as $item) {
            foreach ($item->domainAllocations as $allocation) {
                if (! in_array((int) $allocation->domain_id, $valid, true)) {
                    $kept[(string) $item->ulid][(int) $allocation->domain_id] = [
                        'percent' => (float) $allocation->allocation_percent,
                        'points' => (float) $item->points_possible,
                    ];
                }
            }
        }

        return $kept;
    }

    /**
     * A mesma repartição, comparada como o formulário a escreve: em pontos, com
     * duas casas (uma percentagem guardada como 33,3333 volta como 33,3) — a
     * regra de InstrumentBuilder::changesAllocations().
     *
     * @param  array{percent: float, points: float}  $stored
     */
    protected function sameAllocation(array $stored, mixed $submitted): bool
    {
        if (! is_numeric($submitted)) {
            return false;
        }

        $submitted = (float) $submitted;

        if (abs($submitted - $stored['percent']) <= 0.0001) {
            return true;
        }

        return $stored['points'] > 0.0
            && round($stored['points'] * $submitted / 100, 2) === round($stored['points'] * $stored['percent'] / 100, 2);
    }

    protected function schoolClass(): ?SchoolClass
    {
        $instrument = $this->route('instrument');

        if ($instrument instanceof Instrument) {
            return $instrument->schoolClass;
        }

        $class = $this->route('class');

        return $class instanceof SchoolClass ? $class : null;
    }

    protected function isPreparing(): bool
    {
        return $this->input('submission_intent') === 'prepare';
    }
}

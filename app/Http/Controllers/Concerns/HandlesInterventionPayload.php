<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Intervention;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionOrigin;
use App\Models\InterventionPurpose;
use App\Models\InterventionReview;
use App\Models\InterventionSupportMeasure;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\LegalMappingMode;
use App\Models\LegalMappingSource;
use App\Models\ReportLibraryEntry;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Accompaniment\MeasureGoalLinks;
use App\Support\Interventions\CataloguePick;
use App\Support\Interventions\CurricularAdaptationContent;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\MeasureReferences;
use App\Support\Interventions\PedagogicalText;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * O QUE AS DUAS ÂNCORAS DE UMA MEDIDA PARTILHAM (E13, incremento F): validar o
 * pedido, resolver o raciocínio e o enquadramento legal pela data de início, gravar
 * as medidas legais e apresentar uma medida. Extraído, sem alterações, de
 * InterventionController, para a medida da turma e a medida ancorada no aluno
 * (AccompanimentStudentMeasureController) serem UM sistema de medidas e não dois.
 *
 * Quem usa este traço tem `protected LegalFrameworkResolver $frameworks`.
 *
 * @property LegalFrameworkResolver $frameworks
 */
trait HandlesInterventionPayload
{
    /**
     * The teacher's reasoning, resolved into what will be KEPT.
     *
     * THE LIBRARY IS COPIED, NOT REFERENCED. Exactly as Relatórios already does
     * it: a chosen entry's own words are read from the library now and stored on
     * the intervention, so rewording it next September leaves this February's
     * intervention saying what the teacher chose in February. The code travels
     * beside the words, so provenance survives too (§56, §57).
     *
     * A CODE THAT NAMES NOTHING IS NOT A CODE. If the library has no such entry
     * — another organization's, or one since removed — the code is dropped and
     * whatever the teacher typed is kept. Storing an unresolvable pointer would
     * be storing a claim about an entry nobody can read.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, string|null>
     */
    protected function resolveReasoning(array $validated): array
    {
        $motive = $this->fromLibrary(
            ReportLibraryEntry::KIND_DIFFICULTY,
            $validated['motive_code'] ?? null,
            $validated['motive_label'] ?? null,
        );

        $strategy = $this->fromLibrary(
            ReportLibraryEntry::KIND_STRATEGY,
            $validated['strategy_code'] ?? null,
            $validated['strategy_label'] ?? null,
        );

        $objective = is_string($validated['objective'] ?? null) ? trim($validated['objective']) : '';

        return [
            'motive_code' => $motive['code'],
            'motive_label' => $motive['label'],
            'strategy_code' => $strategy['code'],
            'strategy_label' => $strategy['label'],
            // Free text, always. A library objective may be suggested and then
            // edited, and what is kept is what was applied (§55).
            'objective' => $objective === '' ? null : $objective,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function resolvePurpose(array $validated): ?InterventionPurpose
    {
        $purpose = $validated['purpose'] ?? null;

        return $purpose === null ? null : InterventionPurpose::from($purpose);
    }

    /**
     * Free text, trimmed, empty means «not recorded» rather than an empty
     * string sitting in the column — the same reading `objective` already
     * gets in resolveReasoning().
     */
    protected function resolveFreeText(?string $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    /**
     * @return array{code: string|null, label: string|null}
     */
    protected function fromLibrary(string $kind, ?string $code, ?string $typed): array
    {
        $typed = is_string($typed) ? trim($typed) : '';

        if (is_string($code) && $code !== '') {
            $entry = ReportLibraryEntry::query()->ofKind($kind)->where('code', $code)->first();

            if ($entry !== null) {
                return ['code' => $entry->code, 'label' => $entry->label];
            }
        }

        // The teacher's own words, with no code: a formulation the library does
        // not have is still a formulation, and the module has to work for a
        // school that never seeded one (§53, §54, §74).
        return ['code' => null, 'label' => $typed === '' ? null : $typed];
    }

    /**
     * The framework that applies to an intervention: the current
     * organization's jurisdiction, read at the intervention's own date.
     *
     * The date is always `started_on` and never today, so editing a 2026
     * intervention in 2027 keeps reading it under the regime in force when it
     * happened.
     */
    protected function frameworkFor(CarbonInterface $date): InterventionLegalFramework
    {
        return $this->frameworks->for(app(CurrentOrganization::class)->get(), $date);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatePayload(Request $request, bool $isCreate = false, ?Intervention $existing = null): array
    {
        // Compatibility for existing API clients while the create form moves
        // to the plural contract. New clients always send intervention_types.
        if ($isCreate && ! $request->has('intervention_types') && $request->filled('intervention_type')) {
            $request->merge(['intervention_types' => [$request->input('intervention_type')]]);
            ($request->isJson() ? $request->json() : $request->request)->remove('intervention_type');
        }
        if (! $request->has('support_measures')
            && $request->filled('support_measure_level')
            && $request->filled('support_measure_code')) {
            $request->merge(['support_measures' => [[
                'level' => $request->input('support_measure_level'),
                'code' => $request->input('support_measure_code'),
            ]]]);
        }

        $domainRelation = $request->input('domain_relation');
        $type = $request->input('intervention_type');
        $types = $request->input('intervention_types', []);

        $validated = $request->validate([
            'target_type' => ['required', Rule::enum(InterventionTargetType::class)],
            // A class-wide intervention names nobody; a group needs at least
            // two, otherwise it is a student intervention wearing a group's
            // clothes. Counts are enforced by the enum so the rule lives in one
            // place.
            'enrollment_ids' => ['present', 'array'],
            'enrollment_ids.*' => ['integer'],
            'intervention_type' => $isCreate ? ['prohibited'] : ['required', Rule::enum(InterventionType::class)],
            'intervention_types' => [$isCreate ? 'required' : 'prohibited', 'array', 'min:1', 'max:10'],
            // A pedagogical type, or an entry for a measure or an adaptation
            // no type stands for («measure:…», «adaptation:…» — CataloguePick).
            'intervention_types.*' => ['required', 'string', 'distinct', function (string $attribute, mixed $value, \Closure $fail): void {
                if (CataloguePick::tryFrom($value) === null) {
                    $fail(__('validation.enum', ['attribute' => __('tipo')]));
                }
            }],
            'domain_relation' => ['required', Rule::enum(InterventionDomainRelation::class)],
            'domain_id' => [
                Rule::requiredIf($domainRelation === InterventionDomainRelation::Specific->value),
                Rule::prohibitedIf($domainRelation !== InterventionDomainRelation::Specific->value),
                'nullable', 'integer',
            ],
            // «Outro» says nothing on its own, so it is the one type where the
            // teacher must write what was done (§8).
            //
            // Except when the «Outro» record is itself a named measure or adaptation
            // — what an entry of the picker (CataloguePick), a framing chosen by hand
            // and «Adicionar medida» of the Caracterização create: its designation
            // says what was done, on creation as on an edit that resends its framing.
            // The form mirrors this condition (`framesItself` in interventions/Show.vue).
            'description' => [
                Rule::requiredIf(($type === InterventionType::Other->value
                    || in_array(InterventionType::Other->value, is_array($types) ? $types : [], true))
                    && ! $this->framesItself($request)),
                'nullable', 'string', 'max:5000',
            ],
            'started_on' => ['required', 'date'],
            // «Fim previsto» / vigência até. Opcional; nunca fecha a medida por
            // si — só a assinala para rever depois da data (Intervention::validityEnded()).
            'expected_end_on' => ['nullable', 'date', 'after_or_equal:started_on'],
            // «Rever em». Never required — an intervention a teacher does not
            // plan to revisit is a complete intervention (§38).
            'review_on' => ['nullable', 'date'],
            // PORQUÊ, O QUÊ, PARA QUÊ. All optional: registering something small
            // has to stay as fast as it was (§5, §16). A code names a library
            // entry; the label is what the teacher saw when they picked it, and
            // is what gets kept (§56).
            'motive_code' => ['nullable', 'string', 'max:64'],
            'motive_label' => ['nullable', 'string', 'max:300'],
            'strategy_code' => ['nullable', 'string', 'max:64'],
            'strategy_label' => ['nullable', 'string', 'max:300'],
            'objective' => ['nullable', 'string', 'max:1000'],
            // Recuperação / Consolidação / Melhoria (§8). Never required: a
            // teacher who has not thought about the finalidade yet leaves it
            // unspecified rather than being forced to guess one.
            'purpose' => ['nullable', Rule::enum(InterventionPurpose::class)],
            'frequency' => ['nullable', 'string', 'max:200'],
            'tracking_indicator' => ['nullable', 'string', 'max:300'],
            'available_for_reports' => ['boolean'],
            // How the legal framing should be settled. Never the framing's
            // source — that is the server's to decide (see resolveLegalFraming).
            'legal_framing' => ['nullable', Rule::in(['auto', 'manual', 'none'])],
            'confirm_suggested_framing' => ['boolean'],
            'support_measures' => ['array'],
            // Nullable, not required: the level is DERIVED from the measure by
            // the framework in force on the intervention's own date, so asking
            // for it again is asking the teacher to restate something the law
            // already settled — and creates a second source of truth that can
            // disagree with the first (§13). Still accepted when sent, so older
            // clients and the import path keep working, and still checked for
            // coherence below rather than trusted.
            'support_measures.*.level' => ['nullable', Rule::enum(SupportMeasureLevel::class)],
            'support_measures.*.code' => ['required', Rule::enum(SupportMeasureCode::class)],
            'evaluation_adaptation_code' => ['nullable', Rule::enum(EvaluationAdaptationCode::class)],
            // O bloco «Adaptação curricular» (CurricularAdaptationContent): quatro elementos, todos
            // opcionais — o quarto, «Estratégias e recursos», é a `strategy_label` acima.
            'curricular_changes' => ['nullable', 'string', 'max:'.CurricularAdaptationContent::MAX_LENGTH],
            'curricular_expectations' => ['nullable', 'string', 'max:'.CurricularAdaptationContent::MAX_LENGTH],
            'curricular_assessment' => ['nullable', 'string', 'max:'.CurricularAdaptationContent::MAX_LENGTH],
            // Os objetivos individuais que a medida serve (MeasureGoalLinks). Ausente = não mexer.
            'goal_ulids' => ['sometimes', 'array', 'max:30'],
            'goal_ulids.*' => ['string', 'size:26', 'distinct'],
        ], [], [
            'curricular_changes' => __('o que se adapta'),
            'curricular_expectations' => __('o que se espera do aluno'),
            'curricular_assessment' => __('como se avalia'),
            'enrollment_ids' => __('alunos'),
        ]);

        // The framework that applies on the intervention's own date — the same
        // one that will frame it — so an inferred level is the level the law
        // gave that measure THEN, never the level it happens to have today.
        $framework = $this->frameworkFor(Carbon::parse($validated['started_on']));

        // Laravel builds validated() by walking the RULES, not the input, so a
        // nested array comes back keyed in the order its rule paths matched:
        // an entry carrying a `level` lands before one that omits it. Left
        // alone, that reorders the measures — and `$pairs[0]`, which becomes
        // the legacy first pair written back onto `interventions`, would stop
        // being the measure the teacher listed first. Sorting by key restores
        // the submitted order before anything reads it.
        if (isset($validated['support_measures'])) {
            ksort($validated['support_measures']);
            $validated['support_measures'] = array_values($validated['support_measures']);
        }

        $supportMeasurePairs = [];
        foreach ($validated['support_measures'] ?? [] as $index => $pair) {
            $code = SupportMeasureCode::from($pair['code']);

            // Keyed by code alone: the level is a function of the code, so two
            // entries with the same code are the same measure twice however
            // their levels were spelled. Checked first, so it still fires on a
            // measure whose level this regime cannot place.
            if (isset($supportMeasurePairs[$pair['code']])) {
                throw ValidationException::withMessages([
                    "support_measures.{$index}.code" => __('Esta medida de suporte já foi adicionada.'),
                ]);
            }
            $supportMeasurePairs[$pair['code']] = true;

            $level = $framework->hasLegalTaxonomy() ? $framework->levelFor($code) : null;

            if ($level === null) {
                // With no legal taxonomy — an organization in a jurisdiction
                // Lapispro has no framework for, or a record dated before the
                // regime existed — there is no law to place the measure, so
                // whatever level the record already carried is kept as-is.
                // Refusing here would make every EDIT of an existing
                // intervention impossible for those organizations: the form
                // resends the measures it loaded, and the page offers no
                // measures to remove them with.
                //
                // With a taxonomy that does not name this measure on this date
                // — it was revoked, never existed in this wording, or belongs
                // to a later one — the answer depends on whether the record
                // ALREADY holds it under this very wording:
                //   - it does: an edit that leaves the date inside the same
                //     wording keeps a measure the law has since stopped
                //     listing readable and editable, with the level it was
                //     recorded at. Nothing is asserted that the law does not
                //     say;
                //   - it does not: a NEW association with a measure this
                //     wording does not name is refused, with a message that
                //     says which date and which wording. This is what keeps a
                //     2027 measure from being filed under a 2018-only code,
                //     and a 2026 one under a measure that did not exist yet.
                if ($framework->hasLegalTaxonomy() && ! $this->alreadyHolds($existing, $code, $framework)) {
                    throw ValidationException::withMessages([
                        "support_measures.{$index}.code" => __('A medida «:measure» não existe no enquadramento legal aplicável a :date (:wording). Escolha uma das medidas desse enquadramento.', [
                            'measure' => $framework->measureLabel($code),
                            'date' => Carbon::parse($validated['started_on'])->format('d/m/Y'),
                            'wording' => $framework->wording(),
                        ]),
                    ]);
                }

                // `intervention_support_measures.support_measure_level` is NOT
                // NULL, so a submitted level is required here — and there
                // always is one in practice, because the only way to reach
                // this branch is by resending a measure a record already
                // holds, and the form resends its stored level with it. A
                // bare code with no level and no law to place it is a client
                // error, and says so rather than failing at the database.
                if (($pair['level'] ?? null) === null) {
                    throw ValidationException::withMessages([
                        "support_measures.{$index}.code" => __('Esta medida não tem nível no enquadramento legal aplicável à data de início. Indique o nível ou remova a medida.'),
                    ]);
                }

                $validated['support_measures'][$index]['level'] = $pair['level'];

                continue;
            }

            if (($pair['level'] ?? null) !== null && $level->value !== $pair['level']) {
                throw ValidationException::withMessages([
                    "support_measures.{$index}.code" => __('A medida não pertence ao nível selecionado.'),
                ]);
            }

            // Derived once, here, so everything downstream reads one value.
            $validated['support_measures'][$index]['level'] = $level->value;

        }

        // An entry names a measure or an adaptation of a wording of the law:
        // the wording of the record's own date has to name it.
        foreach ($isCreate ? $validated['intervention_types'] : [] as $index => $value) {
            $pick = CataloguePick::from($value);

            if (! $pick->isOfferedBy($framework)) {
                throw ValidationException::withMessages([
                    "intervention_types.{$index}" => __('«:measure» não existe no enquadramento legal aplicável a :date (:wording). Escolha uma das opções desse enquadramento.', [
                        'measure' => $pick->label($framework),
                        'date' => Carbon::parse($validated['started_on'])->format('d/m/Y'),
                        'wording' => $framework->hasLegalTaxonomy() ? $framework->wording() : __('sem enquadramento legal'),
                    ]),
                ]);
            }
        }

        if ($isCreate && count($validated['intervention_types']) > 1
            && (($validated['legal_framing'] ?? 'auto') === 'manual'
                || ($validated['confirm_suggested_framing'] ?? false))) {
            throw ValidationException::withMessages([
                'legal_framing' => __('Num lote, confirme o enquadramento depois em cada registo.'),
            ]);
        }

        return $validated;
    }

    /**
     * Whether the request names the measure or adaptation itself — a framing
     * sent with it — so that an «Outro» needs no description to say what it is.
     */
    protected function framesItself(Request $request): bool
    {
        $measures = $request->input('support_measures');

        return (is_array($measures) && $measures !== [] && ($request->input('legal_framing') ?? null) !== 'none')
            || ($request->filled('evaluation_adaptation_code') && ($request->input('legal_framing') ?? null) !== 'none');
    }

    /**
     * Whether the intervention being edited already carries `$code` AND would
     * still be read under `$framework` — the same wording it was recorded
     * under. A measure carried over a wording boundary is not «already held»:
     * it was framed by a different law.
     */
    protected function alreadyHolds(?Intervention $existing, SupportMeasureCode $code, InterventionLegalFramework $framework): bool
    {
        if ($existing === null) {
            return false;
        }

        $held = $existing->supportMeasures->contains(fn (InterventionSupportMeasure $measure) => $measure->support_measure_code === $code)
            || $existing->support_measure_code === $code;

        return $held && $this->frameworkFor($existing->started_on)->code() === $framework->code();
    }

    /**
     * An edit must never change which law framed a record.
     *
     * Moving the start date of an intervention that already carries a legal
     * framing across the boundary between two wordings would leave a framing
     * decided under one law stamped, and validated, under the other. There is
     * no honest automatic answer — keeping the framing asserts the old law on
     * a new date; recomputing it rewrites a decision the teacher took — so the
     * edit stops and says how to proceed: clear the framing, or record a new
     * measure with the date it really has.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardFrameworkBoundary(Intervention $intervention, InterventionLegalFramework $framework, array $validated): void
    {
        $framed = $intervention->legal_mapping_source !== null
            || $intervention->evaluation_adaptation_code !== null
            || $intervention->supportMeasures->isNotEmpty();

        if (! $framed || ($validated['legal_framing'] ?? null) === 'none') {
            return;
        }

        $recorded = $this->frameworkFor($intervention->started_on);

        if ($recorded->code() === $framework->code()) {
            return;
        }

        throw ValidationException::withMessages([
            'started_on' => __('Esta medida foi enquadrada pelo regime «:recorded». A nova data de início pertence a outro regime («:applicable»), por isso o enquadramento registado deixaria de ser coerente. Remova o enquadramento («Remover enquadramento») ou registe uma nova medida com a data pretendida.', [
                'recorded' => $recorded->wording(),
                'applicable' => $framework->wording(),
            ]),
        ]);
    }

    /**
     * Changing the type must not quietly overwrite a framing the teacher chose
     * by hand. When the new type carries an unambiguous framing of its own that
     * disagrees with the stored manual one, the edit stops and asks (§20).
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardLegalFramingConflict(InterventionLegalFramework $framework, Intervention $intervention, InterventionType $type, array $validated): void
    {
        $typeChanged = $intervention->intervention_type !== $type;
        $storedIsManual = $intervention->legal_mapping_source === LegalMappingSource::Manual;
        $decisionProvided = ($validated['legal_framing'] ?? null) !== null;

        if (! $typeChanged || ! $storedIsManual || $decisionProvided) {
            return;
        }

        $mapping = $framework->mappingFor($type);

        if ($mapping->isAppliedAutomatically() && $mapping->measure !== $intervention->support_measure_code) {
            throw ValidationException::withMessages([
                'intervention_type' => __('Este tipo tem um enquadramento próprio que difere do que definiu manualmente. Confirme qual pretende manter na secção «Enquadramento pedagógico/legal».'),
            ]);
        }
    }

    /**
     * Turns the teacher's intent into the four stored framing columns.
     *
     * The source is decided here and never accepted from the client, because it
     * is what tells a future report whether a framing was the app's unambiguous
     * reading or a human decision. A contextual suggestion that nobody
     * confirmed is stored as nothing at all (§12.2) — it may be shown, but it
     * must never be readable later as if the teacher had agreed to it.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function resolveLegalFraming(InterventionLegalFramework $framework, InterventionType $type, array $validated, ?Intervention $existing = null): array
    {
        $none = [
            'support_measure_level' => null,
            'support_measure_code' => null,
            'evaluation_adaptation_code' => null,
            'legal_mapping_source' => null,
            'legal_framework_code' => null,
        ];

        // Stamped on every framing this method produces. Reading still resolves
        // the framework from started_on; the stamp is what makes a resolution
        // that drifts detectable rather than silent (§12).
        $frameworkCode = $framework->hasLegalTaxonomy() ? $framework->code() : null;

        $decision = $validated['legal_framing'] ?? null;

        // An edit that says nothing about framing keeps whatever was decided
        // before — silence is not a request to clear it. This covers a
        // confirmed suggestion as much as a hand-picked one: both are the
        // teacher's decision, and only the mode of arriving at it differs.
        //
        // The exception is a framing the system derived for a type that has
        // since changed: that one belonged to the old type and is recomputed.
        // A manual framing survives even then, because the teacher chose it
        // independently of the type — and guardLegalFramingConflict() has
        // already stopped the edit if the new type disagrees with it.
        if ($decision === null && $existing !== null && $existing->legal_mapping_source !== null) {
            $typeUnchanged = $existing->intervention_type === $type;

            if ($typeUnchanged || $existing->legal_mapping_source === LegalMappingSource::Manual) {
                return [
                    'support_measure_level' => $existing->support_measure_level,
                    'support_measure_code' => $existing->support_measure_code,
                    'evaluation_adaptation_code' => $existing->evaluation_adaptation_code,
                    'legal_mapping_source' => $existing->legal_mapping_source,
                    // The stamp the framing was decided under, kept as it was.
                    // Re-stamping a preserved framing with today's framework
                    // would be precisely the retroactive reinterpretation the
                    // stamp exists to prevent.
                    'legal_framework_code' => $existing->legal_framework_code,
                ];
            }
        }

        if ($decision === 'none') {
            return $none;
        }

        if ($decision === 'manual') {
            $firstSupportMeasure = ($validated['support_measures'] ?? [])[0] ?? null;
            $measure = ($firstSupportMeasure['code'] ?? null) !== null
                ? SupportMeasureCode::from($firstSupportMeasure['code'])
                : null;
            // The framework's answer first: validatePayload() has already
            // filled the level in from it, and the client's value — when there
            // was one — has already been checked against it.
            $level = $measure !== null
                ? $framework->levelFor($measure)
                : (($firstSupportMeasure['level'] ?? null) !== null
                    ? SupportMeasureLevel::from($firstSupportMeasure['level'])
                    : null);
            $adaptation = ($validated['evaluation_adaptation_code'] ?? null) !== null
                ? EvaluationAdaptationCode::from($validated['evaluation_adaptation_code'])
                : null;

            if ($level === null && $measure === null && $adaptation === null) {
                return $none;
            }

            return [
                'support_measure_level' => $level,
                'support_measure_code' => $measure,
                'evaluation_adaptation_code' => $adaptation,
                'legal_mapping_source' => LegalMappingSource::Manual,
                'legal_framework_code' => $frameworkCode,
            ];
        }

        // Automatic: only what the framework can assert on its own. With no
        // framework this is always LegalMapping::none(), so an organization in
        // an unsupported jurisdiction simply records no legal framing.
        $mapping = $framework->mappingFor($type);

        if ($mapping->isAppliedAutomatically()) {
            return [
                // Deliberately null for an assessment adaptation: using one
                // says nothing about the student's measure level (§12.3).
                'support_measure_level' => $mapping->level(),
                'support_measure_code' => $mapping->measure,
                'evaluation_adaptation_code' => $mapping->evaluationAdaptation,
                'legal_mapping_source' => LegalMappingSource::SystemDirect,
                'legal_framework_code' => $frameworkCode,
            ];
        }

        if ($mapping->mode === LegalMappingMode::Contextual
            && ($validated['confirm_suggested_framing'] ?? false)) {
            return [
                'support_measure_level' => $mapping->level(),
                'support_measure_code' => $mapping->measure,
                'evaluation_adaptation_code' => null,
                'legal_mapping_source' => LegalMappingSource::SystemSuggestedConfirmed,
                'legal_framework_code' => $frameworkCode,
            ];
        }

        return $none;
    }

    /**
     * The framing of an ENTRY of the picker (CataloguePick): the measure or the
     * adaptation the teacher chose by name, framed by hand — what «Adicionar
     * medida» of the Caracterização has always written. «Sem enquadramento»
     * and a hand-picked framing in the form still win, as for any type.
     *
     * Returns the framing and the measures to write (for syncSupportMeasures()).
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    protected function resolveEntryFraming(InterventionLegalFramework $framework, CataloguePick $pick, array $validated): array
    {
        $decision = $validated['legal_framing'] ?? null;

        if (! $pick->isEntry() || $decision === 'none' || $decision === 'manual') {
            return [$this->resolveLegalFraming($framework, $pick->type, $validated), $validated];
        }

        $level = $pick->measure !== null ? $framework->levelFor($pick->measure) : null;
        $framing = [
            'support_measure_level' => $level,
            'support_measure_code' => $pick->measure,
            'evaluation_adaptation_code' => $pick->adaptation,
            'legal_mapping_source' => LegalMappingSource::Manual,
            'legal_framework_code' => $framework->hasLegalTaxonomy() ? $framework->code() : null,
        ];

        return [$framing, [
            ...$validated,
            'legal_framing' => 'manual',
            'support_measures' => $pick->measure !== null && $level !== null
                ? [['level' => $level->value, 'code' => $pick->measure->value]]
                : [],
        ]];
    }

    /**
     * Replaces the canonical set while keeping the legacy first pair readable.
     *
     * WHY THIS DIFFERS FROM `CreateIntervention::create()`, DELIBERATELY. Both
     * write `InterventionSupportMeasure` rows and stamp the parent, and it
     * would be one method if the two callers ever had the same inputs — they
     * do not:
     *  - `CreateIntervention::create()` is handed an `attributes` array in
     *    which `legal_framework_code` is ALWAYS already resolved by the
     *    caller (`resolveLegalFraming()` on the controller's store() path,
     *    the batch's own framework on the import path) — so it never needs a
     *    fallback of its own, and using `?? null` there is correct.
     *  - This method runs on an EDIT, where `$framing['legal_framing'] ===
     *    'none'` deliberately clears the intervention's OWN framing while the
     *    measures a teacher submitted must still be written with a stamp —
     *    see the comment on the `legal_framework_code` fallback below. That
     *    case has no equivalent at creation time, which is why the recompute
     *    from `frameworkFor()` lives only here.
     *  - This method ALSO re-writes the parent's `legal_mapping_source`
     *    (below), because an edit can change or clear that decision;
     *    `CreateIntervention::create()` never touches it — a fresh row's
     *    `legal_mapping_source` is set once, directly in `$attributes`, by
     *    whichever caller resolved the framing.
     * If a third caller ever needs this same replace-and-stamp behaviour,
     * that is the point to actually merge the two — not before, since forcing
     * it now would mean smuggling an EDIT-only fallback into a class whose
     * whole point is doing none of the caller's deciding for it.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $framing
     */
    protected function syncSupportMeasures(Intervention $intervention, array $validated, array $framing): void
    {
        $framework = $this->frameworkFor($intervention->started_on);
        $stampForMeasures = $framework->hasLegalTaxonomy() ? $framework->code() : null;

        if (! array_key_exists('support_measures', $validated) && $intervention->supportMeasures()->exists()) {
            return;
        }

        $pairs = $validated['support_measures'] ?? null;

        if ($pairs === null || ($pairs === [] && ($validated['legal_framing'] ?? null) !== 'manual')) {
            $pairs = ($framing['support_measure_level'] ?? null) !== null
                && ($framing['support_measure_code'] ?? null) !== null
                ? [[
                    'level' => $framing['support_measure_level'] instanceof SupportMeasureLevel
                        ? $framing['support_measure_level']->value : $framing['support_measure_level'],
                    'code' => $framing['support_measure_code'] instanceof SupportMeasureCode
                        ? $framing['support_measure_code']->value : $framing['support_measure_code'],
                ]]
                : [];
        }

        $intervention->supportMeasures()->delete();
        foreach ($pairs as $pair) {
            $intervention->supportMeasures()->create([
                'support_measure_level' => $pair['level'],
                'support_measure_code' => $pair['code'],
                'legal_mapping_source' => $framing['legal_mapping_source'] ?? LegalMappingSource::Manual,
                // A measure row always carries a stamp when there is a regime
                // to name. `legal_framing: 'none'` clears the intervention's
                // own framing but does NOT discard measures the teacher
                // submitted, so without this fallback the one row that does
                // hold a legal classification would be the one without a
                // stamp.
                'legal_framework_code' => $framing['legal_framework_code'] ?? $stampForMeasures,
            ]);
        }

        $first = $pairs[0] ?? null;
        $intervention->forceFill([
            'support_measure_level' => $first['level'] ?? null,
            'support_measure_code' => $first['code'] ?? null,
            'legal_mapping_source' => $first === null && ($framing['evaluation_adaptation_code'] ?? null) === null
                ? null
                : ($framing['legal_mapping_source'] ?? LegalMappingSource::Manual),
        ])->save();
    }

    /**
     * O BLOCO «ADAPTAÇÃO CURRICULAR» E OS OBJETIVOS, depois de escritas as medidas legais (é por
     * elas que se sabe se o bloco se aplica). Um campo que o pedido não trouxe não se mexe. Numa
     * medida que não é — ou deixou de ser — uma adaptação curricular não fica texto nenhum
     * guardado sem ninguém o ver: o formulário avisa antes, e aqui apaga-se.
     *
     * @param  array<string, mixed>  $validated
     * @return array{added: int, removed: int} as ligações a objetivos que mudaram, para a auditoria
     */
    protected function syncCurricularAdaptation(Intervention $intervention, array $validated, User $by): array
    {
        $intervention->unsetRelation('supportMeasures');
        $applies = CurricularAdaptationContent::appliesTo($intervention);

        foreach (CurricularAdaptationContent::COLUMNS as $column) {
            if (! $applies) {
                $intervention->forceFill([$column => null]);
            } elseif (array_key_exists($column, $validated)) {
                $intervention->forceFill([$column => $this->resolveFreeText($validated[$column])]);
            }
        }

        $intervention->save();

        /** @var list<string>|null $goals */
        $goals = array_key_exists('goal_ulids', $validated) ? array_values($validated['goal_ulids']) : null;

        return app(MeasureGoalLinks::class)->sync($intervention, $by, $goals);
    }

    /**
     * O que a auditoria diz das ligações a objetivos: quantas, nunca quais nem o texto.
     *
     * @param  array{added: int, removed: int}  $change
     * @return array<string, int>
     */
    protected function goalAudit(array $change): array
    {
        return $change['added'] === 0 && $change['removed'] === 0
            ? []
            : ['goals_added' => $change['added'], 'goals_removed' => $change['removed']];
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentIntervention(Intervention $intervention): array
    {
        // The wording the record is READ under: its own start date, never
        // today. A 2026 measure shown in 2027 keeps naming the 2018 text.
        $framework = $this->frameworkFor($intervention->started_on);
        $taxonomy = $framework->hasLegalTaxonomy();
        // The wording in force TODAY, only to say — beside a measure recorded
        // under an older one — that the law has since stopped listing it. The
        // record itself is never read through this.
        $today = $this->frameworkFor(Carbon::today());

        return [
            'ulid' => $intervention->ulid,
            'created_batch_ulid' => $intervention->created_batch_ulid,
            // NULLABLE ON PURPOSE. A row whose only name is a label an old
            // process generated has no name, and the screen renders nothing
            // rather than «Legado sem dominio» after a student's name (§1, §3).
            'title' => $intervention->pedagogicalTitle(),
            // Every free-text field goes through the same reading: «x» is a
            // character somebody typed to get past a required field, not an
            // observation about a child (§6).
            'description' => PedagogicalText::meaningful($intervention->description),
            // The four questions. Null is shown as an absence — «sem objetivo
            // registado», never «objetivo geral» (§4).
            'motive_code' => $intervention->motive_code,
            'motive' => PedagogicalText::meaningful($intervention->motive_label),
            'strategy_code' => $intervention->strategy_code,
            'strategy' => PedagogicalText::meaningful($intervention->strategy_label),
            'objective' => PedagogicalText::meaningful($intervention->objective),
            // O bloco «Adaptação curricular»: null quando não se aplica ou nada foi escrito.
            'curricular_adaptation' => CurricularAdaptationContent::for($intervention),
            'review_on' => $intervention->review_on?->toDateString(),
            'needs_review' => $intervention->needsReview(),
            // Recuperação / Consolidação / Melhoria (§8). Null on a row
            // recorded before this existed — shown as «não especificada»,
            // never guessed.
            'purpose' => $intervention->purpose?->value,
            'purpose_label' => $intervention->purpose?->label(),
            'frequency' => PedagogicalText::meaningful($intervention->frequency),
            'tracking_indicator' => PedagogicalText::meaningful($intervention->tracking_indicator),
            // Derived from the follow-ups, never stored beside them (§59).
            'effectiveness' => $intervention->currentEffectiveness()?->value,
            'effectiveness_label' => $intervention->currentEffectiveness()?->label(),
            'effectiveness_short' => $intervention->currentEffectiveness()?->shortLabel(),
            'last_followup_on' => $intervention->reviews->first()?->reviewed_on->toDateString(),
            'followup_count' => $intervention->reviews->count(),
            'intervention_type' => $intervention->intervention_type?->value,
            'intervention_type_label' => $intervention->typeLabel(),
            'context' => $intervention->context()?->value,
            'context_label' => $intervention->context()?->label(),
            'target_type' => $intervention->target_type->value,
            'target_label' => $this->targetLabel($intervention),
            // Lets a single-student row link back to their own Evolução page —
            // never resolved for a group or a class-wide intervention, which
            // name no single student to link to.
            'target_enrollment_ulid' => $intervention->target_type === InterventionTargetType::Student
                ? $intervention->participants->first()?->ulid
                : null,
            'participant_ids' => $intervention->participants->pluck('id')->all(),
            'domain_relation' => $intervention->domain_relation->value,
            'domain_id' => $intervention->domain_id,
            'domain' => $intervention->domain?->name,
            // What a compact list should print about domains: a real name, «Todos
            // os domínios», or nothing. «Sem domínio específico» is true and
            // still wrong to print — in a list it sits where a domain name would
            // and reads as one (§5).
            'domain_label' => $intervention->domainLabel(),
            'status' => $intervention->status->value,
            'status_label' => $intervention->status->label(),
            'is_closed' => $intervention->status->isClosed(),
            'creator_name' => $intervention->creator?->name,
            // Null and `manual` read the same (§ InterventionOrigin docblock):
            // both mean a teacher typed this from the form, so the pill below
            // only ever appears for a row an import actually created.
            'origin' => $intervention->origin?->value,
            'origin_label' => $intervention->origin === InterventionOrigin::CharacterisationImport
                ? $intervention->origin->label()
                : null,
            'started_on' => $intervention->started_on->toDateString(),
            'expected_end_on' => $intervention->expected_end_on?->toDateString(),
            // A cue, never a state change: the measure stays open until the
            // teacher decides otherwise.
            'validity_ended' => $intervention->validityEnded(),
            'concluded_on' => $intervention->concluded_on?->toDateString(),
            'available_for_reports' => $intervention->available_for_reports,
            // Readable, not just written: a record can now say which version of
            // the law framed it, which is what makes a resolution that drifts
            // from the stamp visible instead of silent.
            'legal_framework_code' => $intervention->legal_framework_code,
            // «DL 54/2018, na redação de …»: which text the record's framing
            // refers to, shown discreetly beside it. Null when there is no
            // framing to refer, or no framework to name.
            'legal_framework_wording' => $taxonomy && ($intervention->hasConfirmedLegalFraming() || $intervention->supportMeasures->isNotEmpty())
                ? $framework->wording()
                : null,
            'legal_framing' => $intervention->hasConfirmedLegalFraming() ? [
                'level' => $intervention->support_measure_level?->value,
                'level_label' => $intervention->support_measure_level?->label(),
                'measure' => $intervention->support_measure_code?->value,
                'measure_label' => $intervention->support_measure_code === null
                    ? null
                    : $framework->measureLabel($intervention->support_measure_code),
                'evaluation_adaptation' => $intervention->evaluation_adaptation_code?->value,
                'evaluation_adaptation_label' => $intervention->evaluation_adaptation_code === null
                    ? null
                    : $framework->adaptationLabel($intervention->evaluation_adaptation_code),
                'source' => $intervention->legal_mapping_source?->value,
                'source_label' => $intervention->legal_mapping_source?->label(),
            ] : null,
            // «Grupo · designação · referência» de cada medida e adaptação do registo,
            // na redação da sua data de início — o que todas as áreas mostram.
            'legal_references' => MeasureReferences::forIntervention($intervention, $framework),
            'support_measures' => $intervention->supportMeasures->map(function (InterventionSupportMeasure $measure) use ($framework, $today) {
                $reference = $framework->legalReferenceFor($measure->support_measure_code);
                $current = $today->code() === $framework->code() ? null : $today->legalReferenceFor($measure->support_measure_code);

                return [
                    'ulid' => $measure->ulid,
                    'level' => $measure->support_measure_level->value,
                    'level_label' => $measure->support_measure_level->label(),
                    'code' => $measure->support_measure_code->value,
                    'code_label' => $framework->measureLabel($measure->support_measure_code),
                    'source' => $measure->legal_mapping_source?->value,
                    // Where the diploma names it, in the wording that framed
                    // it — null when that wording does not name it at all.
                    'citation' => $reference?->citation(),
                    // «Revogada» / «Deixou de ser uma medida» NO REGIME ATUAL —
                    // said beside the measure as it was recorded, which is
                    // never hidden or rewritten because the law moved on.
                    'current_status_label' => $current !== null && ! $current->status->isSelectable()
                        ? $current->status->label()
                        : null,
                ];
            })->all(),
            // Newest first, which is how the model orders them. The detail
            // screen reverses it to read the story forwards (§29).
            'reviews' => $intervention->reviews->map(fn (InterventionReview $review) => [
                'ulid' => $review->ulid,
                'reviewed_on' => $review->reviewed_on->toDateString(),
                'effectiveness' => $review->effectiveness?->value,
                'effectiveness_label' => $review->effectiveness?->label(),
                // Valor anterior à decisão como campo próprio: lê-se como foi
                // escrito, com a marca de que é um registo antigo.
                'effectiveness_legacy' => $review->effectiveness?->isLegacy() === true,
                'implementation' => $review->implementation?->value,
                'implementation_label' => $review->implementation?->label(),
                'adequacy' => $review->adequacy?->value,
                'adequacy_label' => $review->adequacy?->label(),
                'decision' => $review->decision?->value,
                'decision_label' => $review->decision?->label(),
                'notes' => $review->notes,
            ])->all(),
        ];
    }

    /**
     * Who the intervention was for, in one line: the student's name, the number
     * of students in the group, or simply the class.
     */
    protected function targetLabel(Intervention $intervention): string
    {
        return match ($intervention->target_type) {
            InterventionTargetType::SchoolClass => __('Turma inteira'),
            InterventionTargetType::Student => $intervention->participants
                ->map(fn (Enrollment $enrollment) => optional($enrollment->student->identity)->display_name ?? __('(sem identidade)'))
                ->first() ?? __('(sem aluno)'),
            InterventionTargetType::Group => __(':count alunos', ['count' => $intervention->participants->count()]),
        };
    }
}

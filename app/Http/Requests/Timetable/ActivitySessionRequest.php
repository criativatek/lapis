<?php

namespace App\Http\Requests\Timetable;

use App\Actions\Timetable\ActivitySessionAction;
use App\Actions\Timetable\ActivitySessionDetails;
use App\Models\SessionAppraisal;
use App\Models\SessionNotHeldReason;
use App\Models\SessionPresence;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Guardar o registo de uma sessão: ou de uma ocorrência do bloco (`POST`, por
 * atividade e data) ou de uma sessão que já existe (`PUT`, por ulid).
 *
 * A autorização é SEMPRE do dono, e responde 404 a quem não o é (`Gate::authorize`
 * e não `can()`: um 403 confirmaria que a atividade ou a sessão existe). A
 * turma associada nunca dá acesso.
 */
class ActivitySessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        $session = $this->route('timetableActivitySession');

        if ($session instanceof TimetableActivitySession) {
            Gate::forUser($user)->authorize('update', $session);

            return true;
        }

        $activity = $this->activity();

        if ($activity !== null) {
            Gate::forUser($user)->authorize('update', $activity);
        } elseif (is_string($this->input('activity_ulid')) && $this->input('activity_ulid') !== '') {
            // Uma atividade que não existe — ou de outra organização, que o âmbito
            // global esconde — responde como a de um colega: a mesma recusa 404 da
            // política, com o mesmo corpo, sem distinguir.
            Response::denyAsNotFound()->authorize();
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            // Sem espaços nas pontas: o texto só com espaços é vazio.
            'summary' => ['sometimes', 'nullable', 'string', 'max:'.TimetableActivitySession::SUMMARY_MAX],
            'action' => ['required', 'string', Rule::enum(ActivitySessionAction::class)],
            // O diário de intervenção (E13, EE09). TUDO OPCIONAL: «Realizada — todos
            // presentes» é só a ação. O que o pedido não traz não se toca.
            'next_steps' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'share_next_steps' => ['sometimes', 'boolean'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,1440'],
            'not_held_reason' => [
                'nullable', 'string', Rule::enum(SessionNotHeldReason::class),
                // No diário o motivo é pedido ao marcar «não realizada»; no registo
                // genérico do Horário continua a ser opcional (sem alterar o que já existia).
                Rule::requiredIf(fn (): bool => $this->input('action') === ActivitySessionAction::NotHeld->value
                    && (bool) $this->routeIs('accompaniment.*')),
            ],
            'reschedule' => ['sometimes', 'nullable', 'array'],
            'reschedule.date' => ['required_with:reschedule', 'date_format:Y-m-d'],
            'reschedule.starts_at' => ['required_with:reschedule', 'date_format:H:i'],
            'reschedule.ends_at' => ['required_with:reschedule', 'date_format:H:i', 'after:reschedule.starts_at'],
            'participants' => ['sometimes', 'array', 'max:60'],
            'participants.*.student' => ['required', 'string', 'size:26'],
            'participants.*.presence' => ['sometimes', 'string', Rule::enum(SessionPresence::class)],
            'participants.*.observation' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'participants.*.share' => ['sometimes', 'boolean'],
            // Diário com etiquetas (decisão 4): tudo opcional, nada obrigatório.
            'participants.*.appraisal' => ['sometimes', 'nullable', 'string', Rule::enum(SessionAppraisal::class)],
            'participants.*.goals' => ['sometimes', 'array', 'max:20'],
            'participants.*.goals.*' => ['string', 'size:26'],
            'participants.*.record_goals' => ['sometimes', 'array', 'max:20'],
            'participants.*.record_goals.*' => ['string', 'size:26'],
            'interventions' => ['sometimes', 'array', 'max:20'],
            'interventions.*' => ['string', 'size:26'],
            'tags' => ['sometimes', 'array', 'max:20'],
            'tags.*' => ['string', 'size:26'],
            // Banco de recursos e estratégias (EE17): os recursos referidos na sessão.
            'resources' => ['sometimes', 'array', 'max:20'],
            'resources.*' => ['string', 'size:26'],
        ];

        // As etiquetas, a apreciação e os objetivos trabalhados são do diário do Acompanhamento:
        // pelas rotas das «outras atividades» (módulo das aulas) recusam-se.
        if (! $this->routeIs('accompaniment.*')) {
            foreach (['tags', 'resources', 'participants.*.appraisal', 'participants.*.goals', 'participants.*.record_goals'] as $field) {
                $rules[$field] = ['prohibited'];
            }

            unset($rules['tags.*'], $rules['resources.*'], $rules['participants.*.goals.*'], $rules['participants.*.record_goals.*']);
        }

        if ($this->route('timetableActivitySession') instanceof TimetableActivitySession) {
            return $rules;
        }

        return $rules + [
            // Uma atividade que não existe (ou é de outra organização, que o
            // âmbito global não deixa ver) falha aqui, sem nunca a confirmar.
            'activity_ulid' => ['required', 'string', 'size:26', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($this->activity() === null) {
                    $fail(__('A atividade indicada não existe.'));
                }
            }],
            'occurs_on' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'summary' => 'sumário',
            'action' => 'ação',
            'activity_ulid' => 'atividade',
            'occurs_on' => 'data',
            'next_steps' => 'próximos passos',
            'duration_minutes' => 'duração',
            'not_held_reason' => 'motivo',
            'reschedule.date' => 'nova data',
            'reschedule.starts_at' => 'novo início',
            'reschedule.ends_at' => 'novo fim',
            'participants.*.observation' => 'comentário',
            'participants.*.appraisal' => 'apreciação',
            'tags' => 'etiquetas',
            'resources' => 'recursos',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->filled('reschedule') && $this->input('action') !== ActivitySessionAction::NotHeld->value) {
                $validator->errors()->add('reschedule_date', __('Só uma sessão que não se realizou se reagenda.'));
            }
        });
    }

    /**
     * Os campos opcionais do diário, tal como o professor os enviou: só o que
     * veio no pedido conta.
     */
    public function details(): ActivitySessionDetails
    {
        $validated = $this->validated();

        $nextSteps = array_key_exists('next_steps', $validated) && is_string($validated['next_steps']) && trim($validated['next_steps']) !== ''
            ? trim($validated['next_steps'])
            : null;

        $participants = [];

        foreach ((array) ($validated['participants'] ?? []) as $entry) {
            $spec = [];

            if (isset($entry['presence'])) {
                $spec['presence'] = SessionPresence::from((string) $entry['presence']);
            }

            if (array_key_exists('observation', $entry)) {
                $text = is_string($entry['observation']) ? trim($entry['observation']) : '';
                $spec['observation'] = $text === '' ? null : $text;
            }

            if (array_key_exists('share', $entry)) {
                $spec['share'] = (bool) $entry['share'];
            }

            if (array_key_exists('appraisal', $entry)) {
                $spec['appraisal'] = is_string($entry['appraisal']) && $entry['appraisal'] !== ''
                    ? SessionAppraisal::from($entry['appraisal'])
                    : null;
            }

            if (array_key_exists('goals', $entry)) {
                $spec['goals'] = array_values(array_unique(array_map('strval', (array) $entry['goals'])));
            }

            if (array_key_exists('record_goals', $entry)) {
                $spec['record_goals'] = array_values(array_unique(array_map('strval', (array) $entry['record_goals'])));
            }

            $participants[(string) $entry['student']] = $spec;
        }

        $reschedule = isset($validated['reschedule']) && is_array($validated['reschedule'])
            ? [
                'date' => (string) $validated['reschedule']['date'],
                'starts_at' => (string) $validated['reschedule']['starts_at'].':00',
                'ends_at' => (string) $validated['reschedule']['ends_at'].':00',
            ]
            : null;

        return new ActivitySessionDetails(
            nextStepsGiven: array_key_exists('next_steps', $validated),
            nextSteps: $nextSteps,
            shareNextSteps: array_key_exists('share_next_steps', $validated) ? (bool) $validated['share_next_steps'] : null,
            durationGiven: array_key_exists('duration_minutes', $validated),
            durationMinutes: isset($validated['duration_minutes']) ? (int) $validated['duration_minutes'] : null,
            notHeldReason: isset($validated['not_held_reason']) ? SessionNotHeldReason::from((string) $validated['not_held_reason']) : null,
            reschedule: $reschedule,
            participants: $participants,
            interventionUlids: array_key_exists('interventions', $validated) ? array_values(array_map('strval', (array) $validated['interventions'])) : null,
            tagUlids: array_key_exists('tags', $validated) ? array_values(array_unique(array_map('strval', (array) $validated['tags']))) : null,
            resourceUlids: array_key_exists('resources', $validated) ? array_values(array_unique(array_map('strval', (array) $validated['resources']))) : null,
        );
    }

    /**
     * A atividade pedida, dentro da organização atual (o âmbito global).
     */
    public function activity(): ?TimetableActivity
    {
        $ulid = $this->input('activity_ulid');

        return is_string($ulid) && strlen($ulid) === 26
            ? TimetableActivity::query()->where('ulid', $ulid)->first()
            : null;
    }

    public function sessionAction(): ActivitySessionAction
    {
        return ActivitySessionAction::from((string) $this->validated('action'));
    }

    /**
     * O texto normalizado: sem espaços nas pontas, e `null` quando fica vazio.
     */
    public function summary(): ?string
    {
        $summary = $this->validated('summary');

        if (! is_string($summary)) {
            return null;
        }

        $trimmed = trim($summary);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * O pedido trouxe o campo? Sem ele, o texto guardado não se toca.
     */
    public function summaryGiven(): bool
    {
        return array_key_exists('summary', $this->validated());
    }
}

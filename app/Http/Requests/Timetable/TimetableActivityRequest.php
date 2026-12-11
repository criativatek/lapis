<?php

namespace App\Http\Requests\Timetable;

use App\Models\SchoolClass;
use App\Models\SupportModality;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityKind;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganization;
use App\Support\Entitlements\Entitlements;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TimetableActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $activity = $this->route('timetableActivity');

        if ($activity instanceof TimetableActivity) {
            // `Gate::authorize` e não `can()`: a política responde 404 a quem
            // não é o dono, e um `false` aqui viraria um 403 que confirma que
            // a atividade existe.
            Gate::forUser($user)->authorize('update', $activity);

            return true;
        }

        return $user->can('create', TimetableActivity::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $endsOnRules = ['nullable', 'date_format:Y-m-d'];

        if ($this->filled('starts_on')) {
            $endsOnRules[] = 'after_or_equal:starts_on';
        }

        return [
            'kind' => ['required', 'string', Rule::enum(TimetableActivityKind::class)],
            'title' => ['required', 'string', 'max:60'],
            // A turma é só uma referência (a «DT 6.º D»): tem de ser desta
            // organização — `BelongsToCurrentOrganization` e nunca `exists:` —
            // e uma turma que o professor leciona, verificado em `after()`.
            'class_ulid' => ['nullable', 'string', 'size:26', new BelongsToCurrentOrganization(SchoolClass::class, 'ulid')],
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => $endsOnRules,
            // Numeração das sessões, opcional (0.170.0): independente da das aulas.
            'numbering_enabled' => ['sometimes', 'boolean'],
            'numbering_start' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:9999'],
            // Apoios (E13, EE08): modalidade, local e participantes, só num apoio a
            // alunos. A lista de participantes é a COMPLETA, e sem a chave não se toca
            // nos que já existem. Quem pode entrar decide-se em
            // `SyncActivityParticipants`, no servidor.
            'modality' => ['sometimes', 'nullable', 'string', Rule::enum(SupportModality::class)],
            'location' => ['sometimes', 'nullable', 'string', 'max:80'],
            'participants' => ['sometimes', 'array', 'max:60'],
            'participants.*.ulid' => ['nullable', 'string', 'size:26'],
            'participants.*.student' => ['required', 'string', 'size:26'],
            'participants.*.starts_on' => ['required', 'date_format:Y-m-d'],
            'participants.*.ends_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'kind' => 'tipo',
            'title' => 'designação',
            'class_ulid' => 'turma',
            'day_of_week' => 'dia',
            'starts_at' => 'início',
            'ends_at' => 'fim',
            'starts_on' => 'válido desde',
            'ends_on' => 'válido até',
            'numbering_enabled' => 'numeração das sessões',
            'numbering_start' => 'número inicial',
            'modality' => 'modalidade',
            'location' => 'local',
            'participants' => 'participantes',
            'participants.*.student' => 'aluno',
            'participants.*.starts_on' => 'entrada',
            'participants.*.ends_on' => 'saída',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after($this->validateTeachesClass(...));
        $validator->after($this->validateNoOverlap(...));
        $validator->after($this->validateSupportFields(...));
    }

    /**
     * A lista COMPLETA dos participantes pedida, ou `null` quando o pedido não
     * a traz (o que existe não se toca).
     *
     * @return list<array{ulid: string|null, student: string, starts_on: string, ends_on: string|null}>|null
     */
    public function participantEntries(): ?array
    {
        if (! $this->has('participants')) {
            return null;
        }

        $entries = [];

        foreach ((array) $this->validated('participants') as $entry) {
            $entries[] = [
                'ulid' => isset($entry['ulid']) && $entry['ulid'] !== '' ? (string) $entry['ulid'] : null,
                'student' => (string) $entry['student'],
                'starts_on' => (string) $entry['starts_on'],
                'ends_on' => isset($entry['ends_on']) && $entry['ends_on'] !== '' ? (string) $entry['ends_on'] : null,
            ];
        }

        return $entries;
    }

    /**
     * Modalidade, local e participantes só existem num apoio a alunos; e um
     * apoio que já tem participantes não muda de tipo (as sessões que guardou
     * deixariam de bater com o que é).
     */
    private function validateSupportFields(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $isSupport = $this->input('kind') === TimetableActivityKind::StudentSupport->value;

        // Os alunos de um apoio são do Acompanhamento: sem a área, a lista não se aceita.
        if ($this->input('participants', []) !== [] && ! app(Entitlements::class)->allows('accompaniment')) {
            $validator->errors()->add('participants', __('Os participantes de um apoio precisam da área Educação Especial e Inclusão.'));

            return;
        }

        if (! $isSupport) {
            foreach (['modality', 'location'] as $field) {
                if ($this->filled($field)) {
                    $validator->errors()->add($field, __('Só um apoio a alunos tem modalidade e local.'));
                }
            }

            if ($this->input('participants', []) !== []) {
                $validator->errors()->add('participants', __('Só um apoio a alunos tem participantes.'));
            }

            $own = $this->route('timetableActivity');

            if ($own instanceof TimetableActivity && $own->participants()->exists()) {
                $validator->errors()->add('kind', __('Um apoio com participantes continua a ser um apoio a alunos.'));
            }
        }
    }

    /**
     * A turma referida, dentro da organização atual.
     */
    public function schoolClass(): ?SchoolClass
    {
        $ulid = $this->input('class_ulid');

        return is_string($ulid) && $ulid !== ''
            ? SchoolClass::query()->where('ulid', $ulid)->first()
            : null;
    }

    private function validateTeachesClass(Validator $validator): void
    {
        $user = $this->user();

        if ($validator->errors()->isNotEmpty() || ! $user instanceof User) {
            return;
        }

        $schoolClass = $this->schoolClass();

        if ($schoolClass !== null && ! $schoolClass->teachers()->whereKey($user->getKey())->exists()) {
            $validator->errors()->add('class_ulid', __('Só podes referir uma turma que lecionas.'));
        }
    }

    /**
     * Duas atividades do MESMO professor não se pisam: mesmo dia, horas que se
     * cruzam e vigências que se cruzam. Contra aulas não se verifica nada — os
     * tempos de aula também não se verificam entre turmas.
     */
    private function validateNoOverlap(Validator $validator): void
    {
        $user = $this->user();

        if ($validator->errors()->isNotEmpty() || ! $user instanceof User) {
            return;
        }

        $startsOn = $this->filled('starts_on') ? (string) $this->input('starts_on') : null;
        $endsOn = $this->filled('ends_on') ? (string) $this->input('ends_on') : null;
        $own = $this->route('timetableActivity');
        $ownId = $own instanceof TimetableActivity ? $own->getKey() : null;

        $clash = TimetableActivity::query()
            ->where('user_id', $user->getKey())
            ->where('day_of_week', $this->integer('day_of_week'))
            ->when($ownId !== null, fn (Builder $query) => $query->whereKeyNot($ownId))
            ->where('starts_at', '<', $this->string('ends_at')->toString().':00')
            ->where('ends_at', '>', $this->string('starts_at')->toString().':00')
            ->when($endsOn !== null, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('starts_on')->orWhere('starts_on', '<=', $endsOn),
            ))
            ->when($startsOn !== null, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('ends_on')->orWhere('ends_on', '>=', $startsOn),
            ))
            ->first();

        if ($clash !== null) {
            $validator->errors()->add('starts_at', __('Já tens a atividade «:title» (:start–:end) neste dia, em vigor no mesmo período.', [
                'title' => $clash->title,
                'start' => substr($clash->starts_at, 0, 5),
                'end' => substr($clash->ends_at, 0, 5),
            ]));
        }
    }
}

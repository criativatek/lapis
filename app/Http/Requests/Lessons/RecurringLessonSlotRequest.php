<?php

namespace App\Http\Requests\Lessons;

use App\Models\ClassGroup;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Rules\BelongsToCurrentOrganization;
use App\Rules\BelongsToCurrentOrganizationSchoolClass;
use App\Services\Lessons\LessonConflicts;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RecurringLessonSlotRequest extends FormRequest
{
    public function authorize(): bool|Response
    {
        $user = $this->user();
        $schoolClass = SchoolClass::query()->inSchool()->find($this->integer('class_id'));

        if ($user === null || $schoolClass === null) {
            return false;
        }

        $recurringLessonSlot = $this->route('recurringLessonSlot');

        if ($recurringLessonSlot instanceof RecurringLessonSlot) {
            // Mudar o tempo de TURMA (0.168.0): o professor tem de lecionar as
            // DUAS — aquela de onde sai e aquela para onde vai. Sem mudança,
            // `$schoolClass` é a própria e as duas verificações coincidem.
            // `inspect`: a razão («turma arquivada…») chega ao 403 em vez de um «não» seco.
            $own = Gate::forUser($user)->inspect('update', $recurringLessonSlot);

            if ($own->denied() || $recurringLessonSlot->class_id === $schoolClass->id) {
                return $own;
            }
        }

        return Gate::forUser($user)->inspect('create', [RecurringLessonSlot::class, $schoolClass]);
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
            'class_id' => ['required', 'integer', new BelongsToCurrentOrganizationSchoolClass],
            // «Participantes»: NULL é a turma inteira, e é o que todos os
            // tempos já existentes dizem — nenhum backfill, nenhum professor
            // tem de rever o horário que já configurou (§22 do briefing).
            //
            // `new BelongsToCurrentOrganization(...)` e nunca `exists:`: um
            // `exists:` corre no query builder e não vê o global scope, pelo
            // que aceitaria o id de um grupo de outra escola. Que o grupo seja
            // DESTA turma, e que não esteja arquivado, é verificado em
            // `withValidator()` — nenhuma regra estática sabe isso.
            'class_group_id' => [
                'nullable', 'integer', new BelongsToCurrentOrganization(ClassGroup::class),
            ],
            // «Mesma lição que…» (0.145.2): o ulid de um tempo de OUTRO grupo
            // desta turma. Ausente = não mexer no vínculo; null = sem vínculo.
            // Que o tempo seja desta turma e de outro grupo é verificado em
            // `validateSameLessonAs()`.
            'same_lesson_as' => ['nullable', 'string', 'size:26'],
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => $endsOnRules,
            // "Aplicar alteração a partir de" — required exactly when the
            // route-bound slot requires versioning (§ RecurringLessonSlot::
            // requiresVersioning(), § ReviseRecurringLessonSlot): that is the
            // one case where an in-place update would rewrite history, so the
            // request must say from when the new version starts instead. A
            // not-yet-started slot — including one whose starts_on is exactly
            // today but has produced no Lesson yet — or a fresh create (where
            // there is no route-bound slot at all) never needs it.
            'effective_from' => [
                Rule::requiredIf($this->routeSlotRequiresVersioning()),
                'nullable',
                'date_format:Y-m-d',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'effective_from.required' => __('Indique a partir de quando a alteração passa a vigorar.'),
            'effective_from.date_format' => __('Indique uma data de entrada em vigor válida.'),
        ];
    }

    /**
     * As duas invariantes que `effective_from` tem de respeitar para que a
     * versão histórica que fecha e a versão nova que nasce fiquem as duas
     * bem formadas — nunca verificáveis por uma regra estática porque as
     * duas comparam com algo que só existe em tempo de pedido: "hoje", e o
     * `starts_on` da própria linha.
     *
     * A DE HOJE PRIMEIRO: não é possível recuar uma alteração para uma data
     * já passada. A SEGUIR, e só quando a linha atual tem um `starts_on`
     * definido: `effective_from` tem de ficar estritamente depois dele —
     * fechar a versão atual no próprio dia (ou antes) em que ela começou
     * produziria um `ends_on` menor que o `starts_on`, o que a CHECK da
     * tabela já recusaria, e a mensagem aqui é a versão legível disso.
     *
     * QUANDO O `starts_on` DA LINHA ATUAL É EXATAMENTE HOJE, as duas regras
     * juntas não deixam passar nada antes de amanhã — `effective_from` tem
     * de ser `>= hoje` (primeira regra) E `> hoje` (segunda, porque
     * `starts_on` é hoje), o que só amanhã ou mais tarde satisfaz as duas ao
     * mesmo tempo. Não é um impasse: é exatamente "qualquer alteração entra
     * em vigor, no mínimo, amanhã" — a versão de hoje já aconteceu (ou ainda
     * pode acontecer) e fica intacta. Uma linha que começou hoje mas ainda
     * não produziu nenhuma Lesson nem chega aqui: RecurringLessonSlot::
     * requiresVersioning() manda-a pelo caminho de edição/remoção simples,
     * onde `effective_from` nem é pedido.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after($this->validateClassChange(...));
        $validator->after($this->validateClassGroup(...));
        $validator->after($this->validateSameLessonAs(...));
        $validator->after($this->validateNoOverlappingSlot(...));

        $validator->after(function (Validator $validator): void {
            $recurringLessonSlot = $this->route('recurringLessonSlot');
            $effectiveFrom = $this->input('effective_from');

            if (! $recurringLessonSlot instanceof RecurringLessonSlot
                || ! is_string($effectiveFrom)
                || $effectiveFrom === '') {
                return;
            }

            $today = CarbonImmutable::now(app(CurrentOrganization::class)->get()->timezone)
                ->startOfDay()
                ->toDateString();

            if ($effectiveFrom < $today) {
                $validator->errors()->add(
                    'effective_from',
                    __('A data de entrada em vigor não pode ser anterior a hoje.'),
                );

                return;
            }

            $currentStartsOn = $recurringLessonSlot->starts_on?->toDateString();

            if ($currentStartsOn !== null && $effectiveFrom <= $currentStartsOn) {
                // starts_on === hoje E já existe pelo menos uma Lesson sob
                // esta versão (senão requiresVersioning() nunca teria exigido
                // effective_from): a mensagem genérica falaria de "início da
                // versão atual" sem dizer que esse início é hoje mesmo — esta
                // é mais clara sobre o porquê.
                if ($currentStartsOn === $today) {
                    $validator->errors()->add(
                        'effective_from',
                        __(
                            'Já existe uma aula prevista para hoje com este horário; a alteração só pode entrar em vigor a partir de amanhã.',
                        ),
                    );

                    return;
                }

                $validator->errors()->add(
                    'effective_from',
                    __('A data de entrada em vigor tem de ser posterior ao início da versão atual (:date).', [
                        'date' => $currentStartsOn,
                    ]),
                );
            }
        });
    }

    /**
     * O grupo escolhido tem de ser DESTA turma, e tem de aceitar trabalho novo.
     *
     * Nenhuma das duas coisas cabe numa regra estática:
     * `BelongsToCurrentOrganization` garante a organização e mais nada, pelo
     * que o id de um grupo de outra turma minha passaria por lá sem tropeçar;
     * e «arquivado» é um estado que muda enquanto o formulário está aberto.
     *
     * O CASO QUE ESTA REGRA NÃO APANHA — de propósito: um tempo do horário que
     * JÁ aponta para um grupo entretanto arquivado continua a poder ser
     * revisto sem lhe mexer no grupo. Só a ESCOLHA de um grupo arquivado é
     * recusada, e por isso a comparação é com o valor que o slot já tinha.
     * Sem isto, arquivar um grupo trancaria os tempos que o usam, e a saída
     * seria desarquivar o grupo para poder mexer no horário — o beco que
     * ArchiveClassGroup existe para não abrir.
     */
    /**
     * O tempo indicado em «Mesma lição que…», dentro da organização atual (o
     * global scope exclui tempos de outra escola).
     */
    public function sameLessonAsSlot(): ?RecurringLessonSlot
    {
        $ulid = $this->input('same_lesson_as');

        return is_string($ulid) && $ulid !== ''
            ? RecurringLessonSlot::query()->where('ulid', $ulid)->first()
            : null;
    }

    /**
     * O tempo ligado tem de ser DESTA turma, de um grupo, e de um grupo
     * diferente: T1 não é «a mesma lição» que outro tempo de T1.
     */
    private function validateSameLessonAs(Validator $validator): void
    {
        $ulid = $this->input('same_lesson_as');

        if (! is_string($ulid) || $ulid === '') {
            return;
        }

        $partner = $this->sameLessonAsSlot();
        $classGroupId = $this->input('class_group_id');
        $routeSlot = $this->route('recurringLessonSlot');

        $invalid = $partner === null
            || $partner->class_id !== $this->integer('class_id')
            || $partner->class_group_id === null
            || $classGroupId === null || $classGroupId === ''
            || $partner->class_group_id === (int) $classGroupId
            || ($routeSlot instanceof RecurringLessonSlot && $routeSlot->is($partner));

        if ($invalid) {
            $validator->errors()->add(
                'same_lesson_as',
                __('Só é possível ligar este tempo a um tempo de outro grupo da mesma turma.'),
            );
        }
    }

    private function validateClassGroup(Validator $validator): void
    {
        $classGroupId = $this->input('class_group_id');

        if ($classGroupId === null || $classGroupId === '') {
            return;
        }

        $classGroup = ClassGroup::query()->find((int) $classGroupId);

        if ($classGroup === null) {
            return; // BelongsToCurrentOrganization já terá falhado.
        }

        if ($classGroup->class_id !== $this->integer('class_id')) {
            $validator->errors()->add(
                'class_group_id',
                __('O grupo escolhido não pertence a esta turma.'),
            );

            return;
        }

        $recurringLessonSlot = $this->route('recurringLessonSlot');
        $wasAlreadyThisGroup = $recurringLessonSlot instanceof RecurringLessonSlot
            && $recurringLessonSlot->class_group_id === $classGroup->getKey();

        if ($classGroup->isArchived() && ! $wasAlreadyThisGroup) {
            $validator->errors()->add(
                'class_group_id',
                __('O grupo :label está arquivado e não pode ser usado em tempos novos do horário.', [
                    'label' => $classGroup->label,
                ]),
            );
        }
    }

    /**
     * O horário da turma não pode pisar-se a si próprio.
     *
     * ESTA É A VALIDAÇÃO QUE FALTAVA, e a razão pela qual apareciam aulas
     * duplicadas: o pedido validava horas, datas, grupo e versionamento, mas
     * nunca perguntava se já existia outro tempo desta turma naquele bocado de
     * segunda-feira. A chave `lessons_class_slot_start_unique` também não o
     * apanhava, porque INCLUI o tempo do horário — dois tempos distintos à
     * mesma hora produzem duas aulas que, para a chave, são diferentes.
     *
     * A regra é de participantes e de sobreposição de intervalos, não de
     * igualdade de horas (LessonConflicts): 14:10–15:00 e 14:30–15:20 pisam-se.
     * Dois grupos diferentes da mesma turma à mesma hora continuam permitidos —
     * é para isso que as turmas desdobradas existem.
     *
     * NUNCA CONTRA A PRÓPRIA LINHA, nem contra versões suas já fechadas: o
     * `ignoreSlotId` trata da primeira, e a comparação das janelas de vigência
     * dentro de LessonConflicts trata da segunda, sem a qual rever um tempo
     * passaria a colidir com a versão que a revisão acabou de fechar.
     */
    private function validateNoOverlappingSlot(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $schoolClass = SchoolClass::query()->inSchool()->find($this->integer('class_id'));

        if ($schoolClass === null) {
            return;
        }

        $routeSlot = $this->route('recurringLessonSlot');
        $classGroupId = $this->input('class_group_id');

        // Uma revisão abre a versão nova em `effective_from`, e é essa a data a
        // partir da qual ela existe — não o `starts_on` que o formulário
        // continua a mostrar da versão que vai fechar.
        $startsOn = $this->routeSlotRequiresVersioning()
            ? $this->stringOrNull('effective_from')
            : $this->stringOrNull('starts_on');

        $conflict = app(LessonConflicts::class)->conflictingSlot(
            $schoolClass,
            $classGroupId === null || $classGroupId === '' ? null : (int) $classGroupId,
            $this->integer('day_of_week'),
            $this->string('starts_at')->toString(),
            $this->string('ends_at')->toString(),
            $startsOn,
            $this->stringOrNull('ends_on'),
            $routeSlot instanceof RecurringLessonSlot ? (int) $routeSlot->getKey() : null,
        );

        if ($conflict !== null) {
            $validator->errors()->add(
                'starts_at',
                app(LessonConflicts::class)->slotConflictMessage($conflict),
            );
        }
    }

    private function stringOrNull(string $key): ?string
    {
        $value = $this->input($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function routeSlotRequiresVersioning(): bool
    {
        $recurringLessonSlot = $this->route('recurringLessonSlot');

        if (! $recurringLessonSlot instanceof RecurringLessonSlot) {
            return false;
        }

        return $recurringLessonSlot->requiresVersioning(app(CurrentOrganization::class)->get()->timezone)
            || ($this->changesClass($recurringLessonSlot) && $recurringLessonSlot->hasLessonsCarryingContent());
    }

    /**
     * O pedido muda este tempo para outra turma?
     */
    public function changesClass(RecurringLessonSlot $recurringLessonSlot): bool
    {
        return $this->integer('class_id') !== $recurringLessonSlot->class_id;
    }

    /**
     * A turma nova tem de poder receber aulas: não arquivada e do mesmo ano
     * letivo (a disciplina é atributo da turma e vem com ela).
     */
    private function validateClassChange(Validator $validator): void
    {
        $recurringLessonSlot = $this->route('recurringLessonSlot');

        if (! $recurringLessonSlot instanceof RecurringLessonSlot
            || $validator->errors()->isNotEmpty()
            || ! $this->changesClass($recurringLessonSlot)) {
            return;
        }

        $target = SchoolClass::query()->inSchool()->find($this->integer('class_id'));
        $origin = SchoolClass::query()->inSchool()->find($recurringLessonSlot->class_id);

        if ($target === null || $origin === null) {
            return;
        }

        if ($target->isArchived()) {
            $validator->errors()->add('class_id', __('A turma :label está arquivada e não pode receber este horário.', ['label' => $target->label]));

            return;
        }

        if ($target->academic_year_id !== $origin->academic_year_id) {
            $validator->errors()->add('class_id', __('A turma escolhida é de outro ano letivo; só é possível mudar o horário para uma turma do mesmo ano.'));
        }
    }
}

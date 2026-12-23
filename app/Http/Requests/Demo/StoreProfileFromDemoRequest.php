<?php

namespace App\Http\Requests\Demo;

use App\Actions\Demo\CreateProfileFromDemo;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\Subject;
use App\Rules\BelongsToCurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * «Usar este perfil como ponto de partida»: o pedido só escolhe o DESTINO.
 *
 * Aceita o nome do perfil, o ano letivo e a disciplina REAIS da organização
 * ativa (BelongsToCurrentOrganization, nunca um `exists:` simples), um ano de
 * escolaridade opcional e a confirmação explícita. Mais nada: a estrutura
 * (domínios, ponderações, escala) sai do cenário no servidor, e qualquer outro
 * campo — domínios, escala, alunos, elementos, classificações, chaves do
 * cenário — é recusado em vez de ignorado, para que nada da turma fictícia
 * possa ser enviado por esta porta.
 *
 * A autorização é a da criação de perfis (a mesma Policy); o módulo
 * `assessment_profiles` é exigido na rota.
 */
class StoreProfileFromDemoRequest extends FormRequest
{
    /** Os únicos campos que o pedido pode trazer. */
    public const ACCEPTED_FIELDS = ['name', 'academic_year_id', 'subject_id', 'grade_level', 'confirmed'];

    public function authorize(): bool
    {
        return Gate::allows('create', AssessmentProfile::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'academic_year_id' => ['required', 'integer', new BelongsToCurrentOrganization(AcademicYear::class, 'id', fn ($query) => $query->forSchool())],
            'subject_id' => ['required', 'integer', new BelongsToCurrentOrganization(Subject::class, 'id', fn ($query) => $query->forSchool())],
            'grade_level' => ['nullable', 'string', 'max:16'],
            'confirmed' => ['accepted'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $unexpected = array_values(array_diff(array_keys($this->all()), [...self::ACCEPTED_FIELDS, '_token', '_method']));

                if ($unexpected !== []) {
                    $validator->errors()->add('request', 'Este pedido só aceita o nome e o destino do perfil. A estrutura vem do exemplo e nada da turma fictícia é copiado.');
                }

                $name = $this->input('name');

                if (is_string($name) && trim($name) !== '' && app(CreateProfileFromDemo::class)->existingWithName($name) !== null) {
                    $validator->errors()->add('name', 'Já existe um perfil com este nome. Pode abrir o perfil existente ou escolher outro nome: o existente não é alterado.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Indique o nome do perfil.',
            'academic_year_id.required' => 'Escolha o ano letivo do perfil.',
            'subject_id.required' => 'Escolha a disciplina do perfil.',
            'confirmed.accepted' => 'Confirme a criação do perfil em rascunho.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nome do perfil',
            'academic_year_id' => 'ano letivo',
            'subject_id' => 'disciplina',
            'grade_level' => 'ano de escolaridade',
        ];
    }
}

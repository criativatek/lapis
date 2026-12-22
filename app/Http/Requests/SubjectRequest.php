<?php

namespace App\Http\Requests;

use App\Models\Subject;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubjectRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = app(CurrentOrganization::class)->id();
        $subject = $this->route('subject');
        $subjectId = $subject instanceof Subject ? $subject->id : null;

        return [
            'name' => ['required', 'string', 'max:120'],
            // O código é opcional: vazio, o servidor gera-o a partir do nome
            // (SubjectCodeGenerator). Escrito, é único dentro da organização —
            // com âmbito, não um unique: simples.
            'code' => [
                'nullable', 'string', 'max:32',
                Rule::unique('subjects', 'code')
                    ->where('organization_id', $organizationId)
                    ->ignore($subjectId),
            ],
        ];
    }
}

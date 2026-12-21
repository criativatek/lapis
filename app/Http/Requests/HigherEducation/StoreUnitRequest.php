<?php

namespace App\Http\Requests\HigherEducation;

use App\Models\AcademicYear;
use App\Rules\BelongsToCurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;

class StoreUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['academic_year' => ['required', 'string', new BelongsToCurrentOrganization(AcademicYear::class, 'ulid')], 'name' => ['required', 'string', 'max:120'], 'code' => ['nullable', 'string', 'max:32'], 'label' => ['required', 'string', 'max:64']];
    }
}

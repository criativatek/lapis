<?php

namespace App\Http\Requests\Settings;

use App\Services\Ai\Personal\PersonalAi;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** As preferências da própria ligação: quem paga por omissão, o modelo aprovado e o teto. */
class UpdateAiPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, ValidationRule|string|\Stringable>>
     */
    public function rules(): array
    {
        return [
            'is_default_funding' => ['required', 'boolean'],
            'default_model' => ['nullable', 'string', Rule::in(array_keys(app(PersonalAi::class)->models()))],
            'monthly_cap_usd' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ];
    }
}

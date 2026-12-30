<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;

class ProfileUpdateRequest extends FormRequest
{
    use PasswordValidationRules;
    use ProfileValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * Mudar o email pede a palavra-passe atual, a menos que a pessoa a tenha
     * confirmado há pouco (com a palavra-passe ou com uma chave de acesso).
     * Mudar só o nome não pede nada.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = $this->profileRules($this->user()->id);

        if ($this->changesEmail() && ! self::hasRecentPasswordConfirmation($this)) {
            $rules['current_password'] = $this->currentPasswordRules();
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'current_password.required' => __('Para mudar o email, indique a palavra-passe atual.'),
        ];
    }

    /** Um valor que não é texto não se compara: a regra `string` do email recusa-o. */
    public function changesEmail(): bool
    {
        $email = $this->input('email');

        return is_string($email) && $email !== (string) $this->user()->email;
    }

    /**
     * Quanto tempo uma confirmação (palavra-passe ou chave de acesso) dispensa a
     * palavra-passe ao mudar o email. Mais curto do que o prazo geral de
     * `auth.password_timeout`, de propósito.
     */
    public const EMAIL_CHANGE_CONFIRMATION_SECONDS = 15 * 60;

    public static function hasRecentPasswordConfirmation(Request $request): bool
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        return $confirmedAt > 0
            && (time() - $confirmedAt) < self::EMAIL_CHANGE_CONFIRMATION_SECONDS;
    }
}

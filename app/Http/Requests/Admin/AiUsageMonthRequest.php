<?php

namespace App\Http\Requests\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * O mês pedido no consumo de IA por utilizador (`AAAA-MM`; sem ele, o corrente).
 *
 * `authorize()` é verdadeiro porque a rota já passa por `platform-admin` e por
 * `usage-insights`.
 */
class AiUsageMonthRequest extends FormRequest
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
        return ['month' => ['nullable', 'date_format:Y-m']];
    }

    public function month(): CarbonImmutable
    {
        $month = $this->validated('month');
        $timezone = (string) config('app.timezone');

        if (! is_string($month)) {
            return CarbonImmutable::now($timezone)->startOfMonth();
        }

        // `!` zera o dia: sem ele, «2026-02» lido a 31 cairia em março.
        return CarbonImmutable::createFromFormat('!Y-m', $month, $timezone);
    }
}

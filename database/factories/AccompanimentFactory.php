<?php

namespace Database\Factories;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Accompaniment>
 *
 * Partilhe a organização com `->recycle($organization)`; o profissional e quem
 * atribuiu têm de ser dados explicitamente (`user_id`, `assigned_by`).
 */
class AccompanimentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'student_id' => Student::factory(),
            'user_id' => User::factory(),
            'assigned_by' => User::factory(),
            'responsibility' => AccompanimentResponsibility::DirectSupport,
            'starts_on' => '2026-09-14',
            'ends_on' => null,
        ];
    }

    /**
     * Um acompanhamento com VÁRIAS responsabilidades (docs/domain-model.md §10.11). Sem
     * isto, o acompanhamento nasce com a única que a coluna `responsibility` indica.
     *
     * @param  list<AccompanimentResponsibility|string>  $responsibilities
     */
    public function withResponsibilities(array $responsibilities): static
    {
        return $this->afterCreating(function (Accompaniment $accompaniment) use ($responsibilities): void {
            $accompaniment->syncResponsibilities($responsibilities);
        });
    }
}

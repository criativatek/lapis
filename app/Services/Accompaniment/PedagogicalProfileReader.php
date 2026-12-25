<?php

namespace App\Services\Accompaniment;

use App\Models\Student;
use App\Models\StudentExternalActivity;
use App\Models\StudentPedagogicalProfile;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * O LEITOR ÚNICO do perfil pedagógico do aluno (E13, contributo 1, decisão 5;
 * docs/domain-model.md §10.20; StudentReadingTable::PEDAGOGICAL_PROFILE e
 * EXTERNAL_ACTIVITIES): interesses, potencialidades e atividades externas, com quem mudou
 * cada parte e quando.
 *
 * QUEM LÊ é quem tem HOJE uma relação com o aluno (StudentAccess::keepsPedagogicalProfile):
 * `forViewer` devolve `null` a todos os outros — nunca um perfil vazio que confirmasse que o
 * aluno existe. Três consultas, seja qual for o número de atividades.
 *
 * Nada daqui entra em pesquisas, emails, notificações, títulos de página nem em contexto de
 * IA (AccompanimentAiExclusionTest).
 */
final class PedagogicalProfileReader
{
    public const WEEKDAYS = [1 => 'Segunda-feira', 2 => 'Terça-feira', 3 => 'Quarta-feira', 4 => 'Quinta-feira', 5 => 'Sexta-feira', 6 => 'Sábado', 7 => 'Domingo'];

    public function __construct(
        private readonly StudentAccess $access,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    /**
     * O perfil para quem lê, ou `null` quando quem lê não tem hoje relação com o aluno.
     *
     * @return array<string, mixed>|null
     */
    public function forViewer(Student $student, User $viewer): ?array
    {
        if (! $this->access->keepsPedagogicalProfile($viewer, $student)) {
            return null;
        }

        return $this->payload($student, $viewer);
    }

    /**
     * O perfil, sem decidir o acesso (quem chama já o decidiu).
     *
     * @return array{
     *     student_ulid: string,
     *     exists: bool,
     *     interests: string|null,
     *     strengths: string|null,
     *     activities: list<array<string, mixed>>,
     *     changes: array{interests: array{by: string, on: string}|null, strengths: array{by: string, on: string}|null, activities: array{by: string, on: string}|null},
     *     lock_version: int,
     *     edit_href: string
     * }
     */
    public function payload(Student $student, User $viewer): array
    {
        $profile = StudentPedagogicalProfile::query()
            ->where('student_id', $student->getKey())
            ->with('activities')
            ->first();

        $authorIds = $profile === null ? [] : array_values(array_filter([
            $profile->interests_updated_by, $profile->strengths_updated_by, $profile->activities_updated_by,
        ]));
        $names = $authorIds === [] ? collect() : User::query()->whereIn('id', array_unique($authorIds))->pluck('name', 'id');

        $change = function (?int $by, ?CarbonImmutable $at) use ($names, $viewer): ?array {
            if ($by === null || $at === null) {
                return null;
            }

            return [
                'by' => $by === (int) $viewer->getKey() ? (string) $viewer->name : (string) ($names->get($by) ?? __('Outro utilizador')),
                'on' => $at->copy()->setTimezone($this->timezone())->toDateString(),
            ];
        };

        return [
            'student_ulid' => $student->ulid,
            'exists' => $profile !== null,
            'interests' => $profile?->interests,
            'strengths' => $profile?->strengths,
            'activities' => $profile === null ? [] : array_values($profile->activities
                ->map(fn (StudentExternalActivity $activity): array => self::activityRow($activity))
                ->all()),
            'changes' => [
                'interests' => $change($profile?->interests_updated_by, $profile?->interests_updated_at),
                'strengths' => $change($profile?->strengths_updated_by, $profile?->strengths_updated_at),
                'activities' => $change($profile?->activities_updated_by, $profile?->activities_updated_at),
            ],
            'lock_version' => $profile->lock_version ?? 0,
            'edit_href' => "/acompanhamento/alunos/{$student->ulid}/perfil",
        ];
    }

    /**
     * As atividades com lugar no horário (dia e horas), para o horário do aluno. Uma consulta.
     * Quem chama já decidiu que quem lê pode ler o perfil.
     *
     * @return Collection<int, StudentExternalActivity>
     */
    public function scheduledActivities(Student $student): Collection
    {
        return StudentExternalActivity::query()
            ->whereIn('student_pedagogical_profile_id', StudentPedagogicalProfile::query()->where('student_id', $student->getKey())->select('id'))
            ->whereNotNull('weekday')
            ->whereNotNull('starts_at')
            ->whereNotNull('ends_at')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{ulid: string, kind: string, kind_label: string, label: string, weekday: int|null, weekday_label: string|null, starts_at: string|null, ends_at: string|null, note: string|null}
     */
    public static function activityRow(StudentExternalActivity $activity): array
    {
        return [
            'ulid' => $activity->ulid,
            'kind' => $activity->kind->value,
            'kind_label' => $activity->kind->label(),
            'label' => $activity->label,
            'weekday' => $activity->weekday,
            'weekday_label' => $activity->weekday === null ? null : (self::WEEKDAYS[$activity->weekday] ?? null),
            'starts_at' => $activity->starts_at === null ? null : substr($activity->starts_at, 0, 5),
            'ends_at' => $activity->ends_at === null ? null : substr($activity->ends_at, 0, 5),
            'note' => $activity->note,
        ];
    }

    private function timezone(): string
    {
        return $this->currentOrganization->isResolved()
            ? (string) $this->currentOrganization->get()->timezone
            : (string) config('app.timezone');
    }
}

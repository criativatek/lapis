<?php

namespace App\Http\Controllers;

use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Classes\ClassOthersWork;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Enquanto esteve ausente» (E15-5): o que outros professores registaram na turma entre duas
 * datas. Só leitura, derivada do que já está registado (`ClassOthersWork`).
 *
 * O intervalo é, por esta ordem: um intervalo livre (`de`, `ate`); uma substituição temporária
 * da turma (`substituicao`); a mais recente; ou, sem nenhuma, os últimos
 * `ClassOthersWork::DEFAULT_FREE_DAYS` dias. Termina, no máximo, hoje.
 */
class ClassOthersWorkController extends Controller
{
    public function __construct(
        protected ClassOthersWork $othersWork,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function show(Request $request, SchoolClass $class): Response
    {
        Gate::authorize('viewOthersWork', $class);

        /** @var User $user */
        $user = $request->user();
        $organization = $this->currentOrganization->get();
        $today = $organization->today()->toDateString();

        $class->loadMissing(['subject', 'academicYear']);

        $substitutions = $this->othersWork->substitutionsOf($class, $organization);

        $from = self::date($request->query('de'));
        $to = self::date($request->query('ate'));
        $chosen = null;

        if ($from !== null || $to !== null) {
            $to ??= $today;
            $from ??= CarbonImmutable::parse($to)->subDays(ClassOthersWork::DEFAULT_FREE_DAYS)->toDateString();
        } else {
            $wanted = $request->query('substituicao');
            $chosen = collect($substitutions)->firstWhere('ulid', is_string($wanted) ? $wanted : null) ?? ($substitutions[0] ?? null);

            if ($chosen !== null) {
                $from = $chosen['from'];
                $to = $chosen['to'];
            } else {
                $to = $today;
                $from = CarbonImmutable::parse($today)->subDays(ClassOthersWork::DEFAULT_FREE_DAYS)->toDateString();
            }
        }

        // Nunca para lá de hoje, e nunca ao contrário.
        $to = min($to, $today);
        $from = min($from, $to);

        $isTitular = $class->teachers()->whereKey($user->getKey())->wherePivot('role', 'owner')->exists();

        return Inertia::render('classes/OthersWork', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject?->name,
                'academic_year' => $class->academicYear?->label,
            ],
            'isTitular' => $isTitular,
            'today' => $today,
            'substitutions' => $substitutions,
            'selected' => [
                'substitution' => $chosen['ulid'] ?? null,
                'from' => $from,
                'to' => $to,
            ],
            'work' => $this->othersWork->for($user, $class, $organization, $from, $to),
        ]);
    }

    /** «2027-01-12», e só isso; o resto ignora-se. */
    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->toDateString() === $value ? $value : null;
    }
}

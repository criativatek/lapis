<?php

namespace App\Http\Controllers;

use App\Actions\ConfigSharing\AlreadyInTargetYearException;
use App\Actions\ConfigSharing\PrepareAcademicYear;
use App\Actions\ConfigSharing\PrepareYearClasses;
use App\Actions\ConfigSharing\PrepareYearConflictException;
use App\Actions\ConfigSharing\PrepareYearSequences;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\SchoolClass;
use App\Models\User;
use App\Rules\AcademicYearAcceptsNewClasses;
use App\Support\Assessment\GradeLevelLabel;
use App\Support\Entitlements\Entitlements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Preparar o ano letivo»: uma página opcional e simples com TRÊS blocos
 * facultativos e uma só confirmação — perfis de avaliação (9.4), sequências de
 * aulas do próprio professor e turmas em preparação, tudo de outros anos. Não é
 * um assistente: não há passos obrigatórios, nada se cria sem escolha expressa, e
 * cada bloco só se mostra (e só se aceita) a quem tem a permissão e o módulo
 * dele. Alunos, inscrições, classificações, pontuações, registos, medidas,
 * comentários e intervenções ficam de fora, sempre.
 */
class AcademicYearPrepareController extends Controller
{
    public function __construct(private readonly Entitlements $entitlements) {}

    /** @return array{profiles: bool, sequences: bool, classes: bool} */
    private function abilities(): array
    {
        return [
            // O que a reutilização de perfis exige hoje: gerir os perfis da organização.
            'profiles' => Gate::allows('create', AssessmentProfile::class),
            // Pessoais: do próprio autor; precisam do módulo das aulas.
            'sequences' => $this->entitlements->allows('lessons'),
            'classes' => $this->entitlements->allows('classes') && Gate::allows('create', SchoolClass::class),
        ];
    }

    public function show(
        Request $request,
        AcademicYear $academicYear,
        PrepareAcademicYear $prepare,
        PrepareYearSequences $sequences,
        PrepareYearClasses $classes,
    ): Response {
        $can = $this->abilities();
        abort_if(! ($can['profiles'] || $can['sequences'] || $can['classes']), 403);

        /** @var User $user */
        $user = $request->user();

        // Ano fechado: cada bloco explica porquê e não oferece candidatos.
        $profilesRefusal = AcademicYearAcceptsNewClasses::profilesRefusalFor($academicYear);
        $sequencesRefusal = AcademicYearAcceptsNewClasses::sequencesRefusalFor($academicYear);
        $classesRefusal = AcademicYearAcceptsNewClasses::refusalFor($academicYear);

        $groups = [];

        foreach ($can['profiles'] && $profilesRefusal === null ? $prepare->candidates($academicYear) : [] as ['profile' => $profile, 'exists' => $exists]) {
            $key = $profile->academicYear->ulid;
            $groups[$key] ??= [
                'year' => ['ulid' => $key, 'label' => $profile->academicYear->label],
                'profiles' => [],
            ];
            $groups[$key]['profiles'][] = [
                'ulid' => $profile->ulid,
                'name' => $profile->name,
                'subject' => $profile->subject->name,
                'grade_levels_label' => GradeLevelLabel::forList(array_values($profile->gradeLevels->pluck('grade_level')->all())),
                'exists' => $exists,
            ];
        }

        $sequenceGroups = [];

        foreach ($can['sequences'] && $sequencesRefusal === null ? $sequences->candidates($academicYear, $user) : [] as ['sequence' => $sequence, 'exists' => $exists]) {
            $key = $sequence->academicYear->ulid;
            $sequenceGroups[$key] ??= [
                'year' => ['ulid' => $key, 'label' => $sequence->academicYear->label],
                'sequences' => [],
            ];
            $sequenceGroups[$key]['sequences'][] = [
                'ulid' => $sequence->ulid,
                'name' => $sequence->name,
                'subject' => $sequence->subject->name,
                'grade_level' => $sequence->grade_level,
                'items_count' => (int) $sequence->items_count,
                'exists' => $exists,
            ];
        }

        $classGroups = [];

        foreach ($can['classes'] && $classesRefusal === null ? $classes->candidates($academicYear, $user) : [] as ['class' => $class, 'suggested_grade_level' => $suggested, 'exists' => $exists]) {
            $key = $class->academicYear->ulid;
            $classGroups[$key] ??= [
                'year' => ['ulid' => $key, 'label' => $class->academicYear->label],
                'classes' => [],
            ];
            $classGroups[$key]['classes'][] = [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'grade_level' => $class->grade_level,
                'suggested_grade_level' => $suggested,
                'exists' => $exists,
            ];
        }

        return Inertia::render('academic-years/Prepare', [
            'targetYear' => ['ulid' => $academicYear->ulid, 'label' => $academicYear->label],
            'can' => $can,
            'groups' => array_values($groups),
            'sequenceGroups' => array_values($sequenceGroups),
            'classGroups' => array_values($classGroups),
            'profilesBlocked' => $profilesRefusal,
            'sequencesBlocked' => $sequencesRefusal,
            'classesBlocked' => $classesRefusal,
        ]);
    }

    public function store(
        Request $request,
        AcademicYear $academicYear,
        PrepareAcademicYear $prepare,
        PrepareYearSequences $sequences,
        PrepareYearClasses $classes,
    ): RedirectResponse {
        $can = $this->abilities();
        abort_if(! ($can['profiles'] || $can['sequences'] || $can['classes']), 403);

        $required = __('Escolha pelo menos um perfil para reutilizar.');

        $data = $request->validate([
            // Só `profiles` (o pedido de sempre) comporta-se como sempre: os outros dois são acrescentos.
            'profiles' => ['required_without_all:sequences,classes', 'array'],
            'profiles.*' => ['required', 'string'],
            'sequences' => ['sometimes', 'array'],
            'sequences.*' => ['required', 'string'],
            'classes' => ['sometimes', 'array'],
            'classes.*.source' => ['required', 'string'],
            'classes.*.label' => ['required', 'string', 'max:64'],
            'classes.*.grade_level' => ['nullable', 'string', 'max:16'],
        ], [
            'profiles.required_without_all' => $required,
            'profiles.required' => $required,
        ]);

        $profileUlids = array_values($data['profiles'] ?? []);
        $sequenceUlids = array_values($data['sequences'] ?? []);
        $classRows = array_values($data['classes'] ?? []);

        // Cada bloco exige a sua permissão e o seu módulo: sem eles, o pedido é recusado.
        abort_if($profileUlids !== [] && ! $can['profiles'], 403);
        abort_if($sequenceUlids !== [] && ! $can['sequences'], 403);
        abort_if($classRows !== [] && ! $can['classes'], 403);

        // Um ano encerrado ou arquivado não recebe nada novo: a regra das turmas,
        // como em «Nova turma», vale também para os perfis e as sequências.
        $refusals = array_filter([
            'profiles' => $profileUlids === [] ? null : AcademicYearAcceptsNewClasses::profilesRefusalFor($academicYear),
            'sequences' => $sequenceUlids === [] ? null : AcademicYearAcceptsNewClasses::sequencesRefusalFor($academicYear),
            'classes' => $classRows === [] ? null : AcademicYearAcceptsNewClasses::refusalFor($academicYear),
        ]);
        if ($refusals !== []) {
            throw ValidationException::withMessages($refusals);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            // Uma só confirmação, uma só transação: ou entra tudo o que se escolheu ou nada.
            [$createdProfiles, $createdSequences, $createdClasses] = DB::transaction(fn (): array => [
                $profileUlids === [] ? 0 : $prepare->handle($academicYear, $profileUlids, $user),
                $sequenceUlids === [] ? 0 : $sequences->handle($academicYear, $sequenceUlids, $user),
                $classRows === [] ? 0 : $classes->handle($academicYear, $classRows, $user),
            ]);
        } catch (AlreadyInTargetYearException $exception) {
            return back()->withErrors(['profiles' => $exception->getMessage()]);
        } catch (PrepareYearConflictException $exception) {
            return back()->withErrors([$exception->field => $exception->getMessage()]);
        }

        $message = $createdSequences === 0 && $createdClasses === 0
            ? trans_choice(
                '{1} Foi reutilizado 1 perfil em :year, em preparação. Reveja-o e torne-o disponível quando estiver pronto.|[2,*] Foram reutilizados :count perfis em :year, em preparação. Reveja-os e torne-os disponíveis quando estiverem prontos.',
                $createdProfiles,
                ['year' => $academicYear->label],
            )
            : __('Ano :year preparado: :parts.', ['year' => $academicYear->label, 'parts' => implode(', ', array_filter([
                $createdProfiles > 0 ? trans_choice('{1} 1 perfil em preparação|[2,*] :count perfis em preparação', $createdProfiles) : null,
                $createdSequences > 0 ? trans_choice('{1} 1 sequência copiada|[2,*] :count sequências copiadas', $createdSequences) : null,
                $createdClasses > 0 ? trans_choice('{1} 1 turma em preparação, sem alunos|[2,*] :count turmas em preparação, sem alunos', $createdClasses) : null,
            ]))]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return match (true) {
            $createdProfiles > 0 => to_route('assessment-profiles.index'),
            $createdClasses > 0 => to_route('classes.index'),
            default => to_route('lessons.sequences.index'),
        };
    }
}

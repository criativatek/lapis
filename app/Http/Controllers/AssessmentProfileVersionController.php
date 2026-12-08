<?php

namespace App\Http\Controllers;

use App\Actions\ConfigSharing\DuplicateAssessmentProfile;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\User;
use App\Services\Assessment\ArchiveAssessmentProfile;
use App\Services\Assessment\DiscardDraftVersion;
use App\Services\Assessment\ProfileVersionComparison;
use App\Services\Assessment\ProfileVersionHistory;
use App\Support\Assessment\GradeLevelLabel;
use App\Support\Assessment\ProfileVersionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * As versões de um perfil de avaliação: o histórico, a comparação entre duas
 * versões, descartar a versão em preparação e duplicar o perfil no mesmo ano.
 *
 * Nada aqui toca numa turma. Ativar uma versão (AssessmentProfileController)
 * também não: aplicá-la a uma turma é decisão expressa do professor, pela
 * pré-visualização de impacto.
 */
class AssessmentProfileVersionController extends Controller
{
    public function __construct(
        protected ProfileVersionHistory $history,
        protected ProfileVersionComparison $comparison,
    ) {}

    public function index(AssessmentProfile $assessmentProfile): Response
    {
        Gate::authorize('view', $assessmentProfile);

        $assessmentProfile->load(['subject', 'academicYear', 'gradeLevels']);
        $draft = $assessmentProfile->draftVersion();
        $hasAvailable = $assessmentProfile->current_version_id !== null;
        $canManage = Gate::allows('update', $assessmentProfile);

        return Inertia::render('assessment-profiles/Versions', [
            'profile' => $this->profileSummary($assessmentProfile),
            ...$this->history->for($assessmentProfile),
            'canManage' => $canManage,
            'canActivate' => $canManage && $draft !== null,
            'canDiscard' => $canManage && $draft !== null && $hasAvailable,
            'canDuplicate' => $canManage && $hasAvailable && ! $assessmentProfile->isArchived(),
            'canArchiveVersion' => $canManage && $hasAvailable,
            'canRestoreVersion' => $canManage && ! $hasAvailable,
            'hasDraft' => $draft !== null,
        ]);
    }

    public function compare(Request $request, AssessmentProfile $assessmentProfile): Response
    {
        Gate::authorize('view', $assessmentProfile);

        $assessmentProfile->load(['subject', 'academicYear', 'gradeLevels']);
        $versions = $assessmentProfile->versions()->with('scale')->get();

        $pick = function (string $key) use ($request, $versions): ?AssessmentProfileVersion {
            $ulid = $request->query($key);

            if (! is_string($ulid) || $ulid === '') {
                return null;
            }

            return $versions->firstWhere('ulid', $ulid) ?? abort(404);
        };

        $to = $pick('to');
        $from = $pick('from');
        $current = $assessmentProfile->currentVersion;

        // By default: the available version against the most recent other one.
        if ($to === null && $from === null) {
            $to = $versions->sortByDesc('version_number')->first();
            $from = $current !== null && $current->id !== $to?->id ? $current : $versions->sortByDesc('version_number')->skip(1)->first();
        }

        $comparison = null;
        if ($from !== null && $to !== null) {
            $comparison = [
                'from' => $this->comparison->summary($from, $from->scale),
                'to' => $this->comparison->summary($to, $to->scale),
                ...$this->comparison->compare($from, $to),
                'rules' => $this->comparison->ruleRows($from, $to),
            ];
        }

        return Inertia::render('assessment-profiles/CompareVersions', [
            'profile' => $this->profileSummary($assessmentProfile),
            'versions' => $versions->sortByDesc('version_number')->values()->map(fn (AssessmentProfileVersion $version): array => [
                'ulid' => $version->ulid,
                'number' => $version->version_number,
                'status_label' => $version->status->userLabel(),
            ])->all(),
            'fromUlid' => $from?->ulid,
            'toUlid' => $to?->ulid,
            'comparison' => $comparison,
        ]);
    }

    public function discard(AssessmentProfile $assessmentProfile, DiscardDraftVersion $discard): RedirectResponse
    {
        Gate::authorize('update', $assessmentProfile);

        try {
            $number = $discard->discard($assessmentProfile, $this->requestUser());
        } catch (ProfileVersionException $exception) {
            return back()->withErrors(['discard' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Versão :number em preparação descartada. A versão disponível e as turmas ficam como estavam.', ['number' => $number])]);

        return to_route('assessment-profiles.versions', $assessmentProfile);
    }

    public function archiveVersion(AssessmentProfile $assessmentProfile, ArchiveAssessmentProfile $archive): RedirectResponse
    {
        Gate::authorize('archive', $assessmentProfile);

        try {
            $number = $archive->archiveAvailableVersion($assessmentProfile, $this->requestUser());
        } catch (ProfileVersionException $exception) {
            return back()->withErrors(['archive' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Versão :number arquivada. As turmas que a usam mantêm-na e os resultados não mudam; deixa de ser sugerida.', ['number' => $number])]);

        return to_route('assessment-profiles.versions', $assessmentProfile);
    }

    public function restoreVersion(AssessmentProfile $assessmentProfile, string $version, ArchiveAssessmentProfile $archive): RedirectResponse
    {
        Gate::authorize('restore', $assessmentProfile);

        $target = $assessmentProfile->versions()->where('ulid', $version)->firstOrFail();

        try {
            $number = $archive->restoreVersion($assessmentProfile, $target, $this->requestUser());
        } catch (ProfileVersionException $exception) {
            return back()->withErrors(['archive' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Versão :number recuperada: volta a ser a versão disponível do perfil.', ['number' => $number])]);

        return to_route('assessment-profiles.versions', $assessmentProfile);
    }

    public function createDuplicate(AssessmentProfile $assessmentProfile): Response|RedirectResponse
    {
        Gate::authorize('create', AssessmentProfile::class);

        if ($assessmentProfile->current_version_id === null || $assessmentProfile->isArchived()) {
            return to_route('assessment-profiles.versions', $assessmentProfile)
                ->withErrors(['duplicate' => ProfileVersionException::nothingToDuplicate()->getMessage()]);
        }

        $assessmentProfile->load(['subject', 'academicYear', 'gradeLevels']);

        return Inertia::render('assessment-profiles/Duplicate', [
            'profile' => $this->profileSummary($assessmentProfile),
            'suggestedName' => __(':name (cópia)', ['name' => $assessmentProfile->name]),
        ]);
    }

    public function storeDuplicate(Request $request, AssessmentProfile $assessmentProfile, DuplicateAssessmentProfile $duplicate): RedirectResponse
    {
        Gate::authorize('create', AssessmentProfile::class);

        $data = $request->validate(['name' => ['required', 'string', 'max:160']], [], ['name' => 'nome']);

        try {
            $copy = $duplicate->handle($assessmentProfile, $data['name'], $this->requestUser());
        } catch (ProfileVersionException $exception) {
            return back()->withErrors(['name' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Perfil duplicado. A cópia fica em preparação, sem turmas associadas.')]);

        return to_route('assessment-profiles.versions', $copy);
    }

    /**
     * @return array<string, mixed>
     */
    protected function profileSummary(AssessmentProfile $profile): array
    {
        $gradeLevels = array_values($profile->gradeLevels->pluck('grade_level')->all());

        return [
            'ulid' => $profile->ulid,
            'name' => $profile->name,
            'subject' => $profile->subject->name,
            'academic_year' => $profile->academicYear->label,
            'grade_levels_label' => GradeLevelLabel::forList($gradeLevels),
            'is_available' => $profile->current_version_id !== null,
            'archived' => $profile->isArchived(),
        ];
    }

    protected function requestUser(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}

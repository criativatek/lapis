<?php

namespace App\Http\Controllers;

use App\Http\Requests\HigherEducation\UpdateYearRequest;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class HigherEducationYearController extends Controller
{
    public function update(UpdateYearRequest $request, AcademicYear $year): RedirectResponse
    {
        abort_unless($year->education_level === EducationLevel::Higher, 404);
        Gate::authorize('update', $year);

        $year->update($request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Ano letivo do ensino superior atualizado.')]);

        // Só se edita a partir de «Anos letivos»: volta-se para lá.
        return to_route('higher-education.index', ['vista' => 'anos']);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\HigherEducation\SelfService;
use App\Support\Navigation\HigherEducationContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Por onde quer começar?», para quem leciona nos dois níveis e ainda não esteve em nenhum. As
 * escolhas são as entradas de sempre: o painel do superior, ou «ir para a escola».
 */
class TeachingStartController extends Controller
{
    public function __invoke(Request $request, HigherEducationContext $context): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! SelfService::enabled() || $user->teaching_levels !== TeachingLevels::Both || ! $context->isAvailable()) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('auth/TeachingStart');
    }
}

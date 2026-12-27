<?php

namespace App\Http\Controllers\Settings;

use App\Enums\LapisPresence;
use App\Http\Controllers\Controller;
use App\Support\Help\LapisCharacterContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Guarda a presença do «Lápis». Sem {user}: atua sempre sobre a pessoa autenticada.
 */
class LapisPresenceController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        abort_unless(LapisCharacterContext::enabled(), 404);

        $validated = $request->validate(['presence' => ['required', Rule::enum(LapisPresence::class)]]);

        $request->user()?->forceFill(['lapis_presence' => $validated['presence']])->save();

        return back();
    }
}

<?php

namespace App\Http\Responses;

use Inertia\Inertia;
use Laravel\Fortify\Http\Responses\LogoutResponse as FortifyLogoutResponse;

/**
 * Signing out throws away the key of the encrypted browser history, so that «Atrás» cannot
 * redraw a page that held the students' access codes. It is said here, after the session was
 * invalidated: anything put in it earlier would be gone with it.
 */
class LogoutResponse extends FortifyLogoutResponse
{
    public function toResponse($request)
    {
        Inertia::clearHistory();

        return parent::toResponse($request);
    }
}

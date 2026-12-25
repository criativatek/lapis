<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * On a shared school computer, «Atrás» after «Terminar sessão» must not bring the teacher's
 * pages back. The browser can redraw a page from three places, and each is closed here:
 *
 * - Inertia's own history (`history.state`): the page is kept encrypted, and the key is thrown
 *   away when the session ends (LogoutResponse, and the login page). Without the key, Inertia
 *   asks the server again, which sends the visitor to the login.
 * - The back/forward cache and the HTTP cache: `no-store` keeps the page out of both.
 *
 * Files the teacher downloads (PDF, XLSX, DOCX) keep the headers their controller chose.
 */
class KeepSignedInPagesPrivate
{
    /**
     * Hosts the browser treats as a secure context even over plain HTTP.
     */
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $signedIn = $request->user() !== null;

        if ($signedIn && $this->browserCanEncrypt($request)) {
            Inertia::encryptHistory();
        }

        $response = $next($request);

        if ($signedIn && ! $this->isFile($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * The browser only encrypts in a secure context (HTTPS or the machine itself); elsewhere
     * Inertia would refuse to write the page into the history at all and the app would stall.
     */
    private function browserCanEncrypt(Request $request): bool
    {
        return $request->secure() || in_array($request->getHost(), self::LOOPBACK_HOSTS, true);
    }

    private function isFile(Response $response): bool
    {
        return $response instanceof BinaryFileResponse
            || $response instanceof StreamedResponse
            || $response->headers->has('Content-Disposition');
    }
}

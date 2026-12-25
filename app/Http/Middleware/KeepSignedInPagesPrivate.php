<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a shared school computer, «Atrás» after «Terminar sessão» must not bring the teacher's
 * pages back. The browser can redraw a page from three places, and each is closed here:
 *
 * - Inertia's own history (`history.state`): the page is kept encrypted, and the key is thrown
 *   away when the session ends (LogoutResponse, and the login page). Without the key, Inertia
 *   asks the server again, which sends the visitor to the login.
 * - The back/forward cache and the HTTP cache: `no-store` keeps the page out of both. Images
 *   and documents shown inline (a student's photo) are kept out too.
 *
 * Only files the teacher downloads (`Content-Disposition: attachment` — PDF, XLSX, DOCX) keep
 * the headers their controller chose.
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

        if ($signedIn && ! $this->isDownload($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * The browser only encrypts in a secure context (HTTPS or the machine itself); elsewhere
     * Inertia would refuse to write the page into the history at all and the app would stall.
     * Behind a proxy that does not say the request came over HTTPS, the application's own
     * https address still counts — but only when the request is for that very host.
     */
    private function browserCanEncrypt(Request $request): bool
    {
        if ($request->secure() || in_array($request->getHost(), self::LOOPBACK_HOSTS, true)) {
            return true;
        }

        $appUrl = parse_url((string) config('app.url'));

        return ($appUrl['scheme'] ?? null) === 'https'
            && strcasecmp($appUrl['host'] ?? '', $request->getHost()) === 0;
    }

    private function isDownload(Response $response): bool
    {
        return str_starts_with(strtolower((string) $response->headers->get('Content-Disposition')), 'attachment');
    }
}

<?php

namespace App\Support\Assessment;

use App\Models\SelfAssessmentAccess;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * What a student's browser holds after typing a valid code: the right to see and answer ONE
 * self-assessment, for a short while. One per session — a second code replaces the first — and
 * it is checked against the access row on every request, so revoking or replacing a code ends it.
 *
 * THE FORM IS SERVED ONCE. On a shared computer, whoever types the form's address or finds it in
 * the history must not meet the previous student's answers: the grant holds one pass to show the
 * page, given when the code is entered and again after a submission that failed validation. Any
 * other visit ends the grant.
 */
final class SelfAssessmentGrant
{
    private const KEY = 'self_assessment_grant';

    /** Long enough to write the reflections, short enough for a shared computer. */
    public const LIFETIME_MINUTES = 45;

    private function __construct(
        public readonly int $accessId,
        public readonly string $codeHash,
        public readonly string $ticket,
    ) {}

    public static function open(Session $session, SelfAssessmentAccess $access): void
    {
        // A new session id, and the old one destroyed, before anything is granted.
        $session->regenerate(true);

        $session->put(self::KEY, [
            'access' => (int) $access->id,
            'code' => (string) $access->code_hash,
            // Goes into the form and comes back with it: a form left open for
            // one student cannot be saved under the next one's grant.
            'ticket' => Str::random(40),
            'until' => now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp(),
            'show' => true,
        ]);
    }

    /** Lets the form be served one more time. */
    public static function allowForm(Session $session): void
    {
        if ($session->has(self::KEY)) {
            $session->put(self::KEY.'.show', true);
        }
    }

    /** Uses up the pass to serve the form; false when there is none left. */
    public static function takeFormPass(Session $session): bool
    {
        $pass = $session->get(self::KEY.'.show') === true;

        if ($pass) {
            $session->put(self::KEY.'.show', false);
        }

        return $pass;
    }

    public static function current(Session $session): ?self
    {
        $grant = $session->get(self::KEY);

        if (! is_array($grant) || ($grant['until'] ?? 0) <= now()->getTimestamp()) {
            $session->forget(self::KEY);

            return null;
        }

        return new self((int) $grant['access'], (string) $grant['code'], (string) $grant['ticket']);
    }

    public static function close(Session $session): void
    {
        if ($session->has(self::KEY)) {
            $session->forget(self::KEY);
            $session->regenerate(true);
        }
    }
}

<?php

namespace App\Support\Assessment;

use App\Models\SelfAssessmentAccess;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * What a student's browser holds after typing a valid code, or following a signed link handed out
 * before the cards: the right to see and answer ONE self-assessment, for a short while. One per
 * session — a second code replaces the first — and it is checked against the database on every
 * request, so revoking or replacing a code ends it.
 *
 * THE FORM IS SERVED ONCE. On a shared computer, whoever types the form's address or finds it in
 * the history must not meet the previous student's answers: the grant holds one pass to show the
 * page, given when the grant is opened and again after a submission that failed validation. Any
 * other visit ends the grant.
 */
final class SelfAssessmentGrant
{
    private const KEY = 'self_assessment_grant';

    /** Long enough to write the reflections, short enough for a shared computer. */
    public const LIFETIME_MINUTES = 45;

    /**
     * @param  array{string, string, string}|null  $link  class, period and enrollment of a signed link
     */
    private function __construct(
        public readonly ?int $accessId,
        public readonly string $codeHash,
        public readonly ?array $link,
        public readonly string $ticket,
        public readonly int $until,
    ) {}

    public static function open(Session $session, SelfAssessmentAccess $access): void
    {
        self::start($session, ['access' => (int) $access->id, 'code' => (string) $access->code_hash]);
    }

    /** For a signed link: the grant never outlasts the link itself. */
    public static function openForLink(Session $session, string $classUlid, string $periodUlid, string $enrollmentUlid, int $linkExpiresAt): void
    {
        self::start($session, ['link' => [$classUlid, $periodUlid, $enrollmentUlid]], $linkExpiresAt);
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

        return new self(
            isset($grant['access']) ? (int) $grant['access'] : null,
            (string) ($grant['code'] ?? ''),
            $grant['link'] ?? null,
            (string) $grant['ticket'],
            (int) $grant['until'],
        );
    }

    public static function close(Session $session): void
    {
        if ($session->has(self::KEY)) {
            $session->forget(self::KEY);
            $session->regenerate(true);
        }
    }

    /**
     * @param  array<string, mixed>  $what
     */
    private static function start(Session $session, array $what, ?int $notAfter = null): void
    {
        // A new session id, and the old one destroyed, before anything is granted.
        $session->regenerate(true);

        $until = now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp();

        $session->put(self::KEY, [
            ...$what,
            // Goes into the form and comes back with it: a form left open for
            // one student cannot be saved under the next one's grant.
            'ticket' => Str::random(40),
            'until' => $notAfter === null ? $until : min($until, $notAfter),
            'show' => true,
        ]);
    }
}

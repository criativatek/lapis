<?php

namespace App\Support\Privacy;

use RuntimeException;

/**
 * A teacher's free text was refused before it could leave: it looks like health
 * information or another special category of personal data.
 *
 * NOTHING HAS BEEN SENT WHEN THIS IS THROWN. It is raised by `FreeTextGuard`
 * before the gateway is reached, so no provider was called and no quota was
 * consumed.
 *
 * THE MESSAGE NEVER CARRIES THE TERM. `getMessage()` is what a log or a stack
 * trace prints, and the term is a fragment of what the teacher wrote about a
 * child. Only `publicMessage()` repeats it, and only because the person who
 * wrote the word is the one reading the screen it appears on. Controllers turn
 * it into a validation error; nothing here is ever reported or audited.
 */
final class SensitiveFreeTextRefused extends RuntimeException
{
    public function __construct(private readonly string $term)
    {
        parent::__construct('Free text refused: it appears to contain special-category information.');
    }

    /** What the teacher is told, in the field it concerns. */
    public function publicMessage(): string
    {
        return 'O texto parece conter informação de saúde ou de outra natureza sensível («'.$this->term.'»). '
            .'Essa informação não é enviada à IA: retire-a do texto e volte a pedir a sugestão.';
    }
}

<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;

/**
 * A signed link from before the cards does not draw the form itself: it opens the student's
 * short grant and leads to the form, which is where the answers are sent from. These two walk
 * that way, as a browser does.
 */
trait UsesSignedSelfAssessmentLinks
{
    /** The page the link ends on: the form, or whatever refused it. */
    protected function openSignedLink(string $url): TestResponse
    {
        $response = $this->get($url);
        $form = route('self-assessments.public.form');

        return $response->headers->get('Location') === $form ? $this->get($form) : $response;
    }

    /**
     * Opens the link and submits its form. A link that does not get as far as the form answers
     * with its refusal.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function submitThroughSignedLink(string $url, array $payload = []): TestResponse
    {
        $opened = $this->openSignedLink($url);

        if ($opened->getStatusCode() !== 200) {
            return $opened;
        }

        return $this->from(route('self-assessments.public.form'))->post(route('self-assessments.public.submit'), [
            'ticket' => $opened->viewData('page')['props']['ticket'],
            ...$payload,
        ]);
    }
}

<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Report;
use App\Models\ReportSection;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiQuotaExceeded;
use App\Services\Reporting\Writing\ReportWritingAssistant;
use App\Services\Reporting\Writing\WritingMode;
use App\Support\Privacy\SensitiveFreeTextRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Aperfeiçoar redação» — one section, one mode, one proposal (§4, §18, §19).
 *
 * IT WRITES NOTHING. The answer is flashed to the session, the editor shows it
 * beside the text that is there now, and the teacher either takes it or does
 * not. Accepting goes through the section editor that already existed, so there
 * is exactly one place in this application that writes a section's body and
 * exactly one place that decides whether it counts as edited (§19, §21).
 *
 * ITS OWN CONTROLLER, not four more lines in ReportSectionController. The
 * section editor's verbs are local and always succeed; this one leaves the
 * building, can fail in five ways that are not bugs, and is rate limited. Those
 * are different concerns and they read better apart.
 *
 * EVERY FAILURE PRESERVES THE TEXT (§26). Provider missing, timeout, 429, 500,
 * an unusable answer, a rejected one: all of them come back as a sentence and an
 * unchanged section. There is no path through this controller that modifies the
 * report.
 */
class ReportRewriteController extends Controller
{
    public function __construct(protected ReportWritingAssistant $assistant) {}

    public function store(Request $request, Report $report, ReportSection $section): RedirectResponse
    {
        Gate::authorize('update', $report);

        // The section has to belong to the report in the URL — the same guard
        // the section editor uses, for the same reason.
        abort_if((int) $section->report_id !== (int) $report->id, 404);

        $data = $request->validate([
            'mode' => ['required', Rule::enum(WritingMode::class)],
        ]);

        // Checked here as well as in the payload that decides whether to draw
        // the button. Hiding a control is presentation; this is the answer
        // (§8.2 of CLAUDE.md).
        if (! $this->assistant->mayRewrite($report, $section)) {
            return $this->failed($section, 'Esta secção não pode ser aperfeiçoada.');
        }

        try {
            $suggestion = $this->assistant->suggest(
                $report,
                $section,
                WritingMode::from($data['mode']),
                $request->user(),
            );
        } catch (SensitiveFreeTextRefused $exception) {
            // Nothing was sent and nothing was metered. Shown beside the section
            // through the same error the editor already draws, and never
            // reported or logged: the term is a fragment of what was written.
            return $this->failed($section, $this->preservingText($exception->publicMessage()));
        } catch (AiUnavailable $exception) {
            return $this->failed($section, $exception->publicMessage());
        } catch (AiQuotaExceeded $exception) {
            // A ceiling, not a failure: trying again in a second will not help,
            // and the message already says when it will. It reaches this
            // controller because the ceiling now lives in `AiGateway` rather
            // than in a route throttle, which would have answered 429 — a status
            // the editor cannot turn into a sentence beside the section.
            return $this->failed($section, $exception->publicMessage());
        } catch (AiRequestFailed $exception) {
            // The technical reason goes to the log, where it is useful; the
            // teacher gets the sentence. Neither carries the endpoint or the key
            // (§47, §48, §49).
            report($exception);

            // «O texto atual foi preservado» IS ADDED HERE, AND ONLY HERE.
            // It used to live inside `AiRequestFailed`, which meant six
            // features said it and five of them were lying: there is no
            // previous text under a synthesis of a student's Evolução or under
            // a class analysis, and reassuring somebody that nothing was lost
            // is a strange thing to say when nothing was ever there. This is
            // the one screen where the sentence is true — the teacher's own
            // paragraph is still in the editor, untouched — so this is the one
            // screen that says it.
            return $this->failed($section, $this->preservingText($exception->publicMessage()));
        }

        return back()->with('rewrite', $suggestion->toArray());
    }

    /**
     * The message travels with the section it belongs to.
     *
     * Without the ulid the editor would have to guess, and would show «não foi
     * possível» under every section on the page — including the ones nobody
     * touched.
     */
    protected function failed(ReportSection $section, string $message): RedirectResponse
    {
        return back()->with('rewriteError', [
            'section' => $section->ulid,
            'message' => $message,
        ]);
    }

    /**
     * The reassurance this screen — and no other — is entitled to give.
     *
     * «Aperfeiçoar redação» is the one AI feature that operates ON something the
     * teacher already wrote, so it is the one place where «nothing was lost» is
     * a fact worth stating rather than a non sequitur. Appended rather than
     * baked into the exception, because the exception is shared with five
     * features that have no previous text to preserve.
     */
    protected function preservingText(string $message): string
    {
        return rtrim($message).' '.__('O texto atual foi preservado.');
    }
}

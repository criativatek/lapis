<?php

namespace App\Http\Controllers\Records;

use App\Http\Controllers\Controller;
use App\Models\EvidenceRecord;
use App\Models\User;
use App\Services\Evidence\Communication\RecordCommunicationDraft;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Preparar comunicação»: the drafts of one record, prepared on request and
 * never stored. Nothing is sent from here — the teacher copies the text.
 * The record comes through route model binding (ULID + the organization
 * scope), so another organization's record is a 404 before anything runs.
 */
class RecordCommunicationController extends Controller
{
    public function show(Request $request, EvidenceRecord $record): JsonResponse
    {
        $record->loadMissing(['schoolClass.subject', 'enrollment.student.identity', 'domain']);

        // Who may read the class logbook may prepare a message about it
        // (EvidenceController::show).
        Gate::authorize('view', $record->schoolClass);

        $request->validate(['include_description' => ['sometimes', 'boolean']]);

        /** @var User $user */
        $user = $request->user();

        return response()->json(RecordCommunicationDraft::for(
            $record,
            (string) $user->name,
            $request->boolean('include_description'),
            // Só quem criou o registo o pode contar na primeira pessoa («registei»).
            $record->created_by !== null && (int) $record->created_by === (int) $user->getKey(),
        ));
    }
}

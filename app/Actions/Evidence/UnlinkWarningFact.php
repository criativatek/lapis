<?php

namespace App\Actions\Evidence;

use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * «Retirar da advertência»: apaga FISICAMENTE só essa ligação. Os dois registos ficam; uma
 * advertência sem factos passa a autónoma e nunca se apaga sozinha (desenho §2).
 */
final class UnlinkWarningFact
{
    public function __construct(
        private readonly LinkWarningToFacts $link,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(EvidenceRecord $warning, EvidenceRecord $fact, User $actor): void
    {
        $class = $this->link->schoolClassOf($warning);
        Gate::forUser($actor)->authorize('writeRecords', $class);

        $deleted = DB::transaction(function () use ($warning, $fact, $class): int {
            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->firstOrFail();

            return EvidenceRecordConsequence::query()
                ->where('consequence_record_id', $warning->getKey())
                ->where('fact_record_id', $fact->getKey())
                ->delete();
        });

        if ($deleted === 0) {
            throw new NotFoundHttpException;
        }

        $this->audit->record(
            'record.warning_unlinked',
            $warning,
            $actor,
            'Registo retirado da advertência.',
            ['class_id' => $class->getKey(), 'evidence_record_id' => $warning->getKey(), 'fact_record_id' => $fact->getKey()],
        );
    }
}

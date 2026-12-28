<?php

namespace App\Services\Ai\Budget;

/**
 * Which account of the ledger one call goes into. The platform pays the vendor
 * in both, through a separate credential and workspace for each.
 *
 * `Platform` is the regular use: the production credential, counted against the
 * monthly budget. `Exempt` is the administration use of the configured exempt
 * accounts (`AiExemptAccounts`): reserved, settled and reconciled the same way,
 * but totalled apart and with no money limit, so that it never lowers the
 * balance everybody else has. Anything unmarked is `Platform`.
 *
 * `Personal` is the teacher's own account at a vendor (ADR-0024): the vendor
 * charges the teacher, the platform pays nothing, and it NEVER enters the
 * ledger — `AiBudgetLedger::reserve()` refuses it.
 */
enum AiFundingSource: string
{
    case Platform = 'platform';

    case Exempt = 'exempt';

    case Personal = 'personal';
}

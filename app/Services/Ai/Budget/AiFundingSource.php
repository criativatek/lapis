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
 */
enum AiFundingSource: string
{
    case Platform = 'platform';

    case Exempt = 'exempt';
}

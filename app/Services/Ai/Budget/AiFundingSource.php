<?php

namespace App\Services\Ai\Budget;

/**
 * Who pays the vendor for one call.
 *
 * Only `Platform` exists today, and every call of it is counted in the global
 * monthly ledger whatever the provider or model. This is the single extension
 * point for a future personal connection billed straight to a teacher: it would
 * add a case here, and only a call explicitly marked with it would stay outside
 * the ledger. Anything unmarked is the platform's money.
 */
enum AiFundingSource: string
{
    case Platform = 'platform';
}

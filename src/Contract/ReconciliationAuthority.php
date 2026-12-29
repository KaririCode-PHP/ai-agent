<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Contract;

use KaririCode\AI\Agent\ValueObject\InvocationCheckpoint;
use KaririCode\AI\Agent\ValueObject\ReconciliationRecord;

/**
 * Asks the provider what happened to a call whose outcome nobody knows.
 *
 * Send the provider the idempotency key or the attempt id of the record, and
 * compare what it answers with the tenant and the target of the record before
 * you return evidence. A timeout, an error or an answer that finds nothing yet
 * is null. Return absence only when the provider confirms that the call did
 * not take effect and cannot take effect any more.
 *
 * @internal
 */
interface ReconciliationAuthority
{
    public function lookup(InvocationCheckpoint $unknown): ?ReconciliationRecord;
}

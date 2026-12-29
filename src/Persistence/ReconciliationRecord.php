<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

use KaririCode\AI\Agent\Invocation\InvocationText;

/**
 * Evidence about an effect whose outcome nobody knew: what the provider says, and where it can be asked again.
 *
 * The reference is an id, such as a receipt or the entry of a ledger. It is
 * stored, so it holds no personal data and no content.
 *
 * Preconditions: a reference has 1 to 255 characters, not only spaces and none
 * of them a control character. Another one gives null.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
 *
 * $paid = ReconciliationRecord::happened('receipt-981');
 * assert($paid?->happened === true && $paid->reference === 'receipt-981');
 *
 * // the provider confirms that the call did not take effect and cannot take effect any more
 * assert(ReconciliationRecord::didNotHappen('audit-7')?->happened === false);
 *
 * // without a reference there is no evidence
 * assert(ReconciliationRecord::happened('') === null);
 * ```
 *
 * References: KC-AI-011-R05, R10; ADR-002.
 *
 * @experimental
 */
final readonly class ReconciliationRecord
{
    private function __construct(
        public bool $happened,
        public string $reference,
    ) {}

    /** The effect happened. */
    public static function happened(string $reference): ?self
    {
        return self::says(true, $reference);
    }

    /** The effect did not happen, and it cannot happen any more. "Not found" alone does not say that. */
    public static function didNotHappen(string $reference): ?self
    {
        return self::says(false, $reference);
    }

    private static function says(bool $happened, string $reference): ?self
    {
        return InvocationText::isBounded($reference, 255) && trim($reference) !== '' ? new self($happened, $reference) : null;
    }
}

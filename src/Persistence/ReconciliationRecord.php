<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

use KaririCode\AI\Agent\Invocation\InvocationText;
use KaririCode\AI\Agent\Lifecycle\InvocationObservation;

/**
 * Evidence-backed reconciliation resolution for an Unknown invocation (AI-005, C-08).
 *
 * Only ReconciledSuccess or ReconciledAbsence with non-empty evidence may close
 * an Unknown execution. Absence of evidence keeps the invocation Unknown.
 *
 * Preconditions: the observation is ReconciledSuccess or ReconciledAbsence.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\Lifecycle\InvocationObservation;
 * use KaririCode\AI\Agent\Persistence\ReconciliationRecord;
 *
 * $found = InvocationObservation::ReconciledSuccess;
 * $record = ReconciliationRecord::resolve($found, 'receipt:PSP-981');
 * assert($record?->evidence === 'receipt:PSP-981');
 *
 * // a timeout is not evidence of anything
 * $none = ReconciliationRecord::resolve(InvocationObservation::OutcomeUncertain, 'timeout');
 * assert($none === null);
 * ```
 *
 * References: KC-AI-011-R05; ADR-AI-005.
 *
 * @api
 */
final readonly class ReconciliationRecord
{
    private function __construct(
        public InvocationObservation $observation,
        public string $evidence,
    ) {}

    public static function resolve(InvocationObservation $observation, string $evidence): ?self
    {
        $valid = InvocationObservation::ReconciledSuccess === $observation
            || InvocationObservation::ReconciledAbsence === $observation;
        if (!$valid || !InvocationText::isBounded($evidence, 255) || trim($evidence) === '' || str_contains($evidence, "\0")) {
            return null;
        }

        return new self($observation, $evidence);
    }
}

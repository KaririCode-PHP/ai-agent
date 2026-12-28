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

<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/** Authority response with the independently verified subject of the evidence. @internal */
final readonly class VerifiedResolution
{
    public function __construct(public CheckpointRecord $subject, public ReconciliationRecord $record) {}
}

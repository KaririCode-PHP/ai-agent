<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Persistence;

/**
 * Independent host lookup. Verify provenance and exact tenant, request,
 * invocation and attempt before returning a stable opaque evidence reference.
 * An inconclusive lookup, timeout or missing receipt never proves absence.
 *
 * @internal
 */
interface ReconciliationAuthority
{
    public function lookup(CheckpointRecord $unknown): ?VerifiedResolution;
}

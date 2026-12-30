<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Invocation;

/** Comparison of tenant-scoped request identity, not authority to replay. @internal */
enum ReplayDisposition
{
    case DifferentKey;
    case IdenticalRequest;
    case ConflictingRequest;
}

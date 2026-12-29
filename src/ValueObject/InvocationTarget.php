<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use KaririCode\AI\Agent\Core\InvocationText;

/**
 * The semantic target of one invocation. The digest is supplied by the trusted
 * strict-JSON and canonicalization boundary, never accepted as a policy grant.
 *
 * @internal
 */
final readonly class InvocationTarget
{
    private function __construct(
        public string $action,
        public string $resource,
        public string $tool,
        public string $argumentsDigest,
    ) {}

    public static function fromDigest(
        string $action,
        string $resource,
        string $tool,
        string $argumentsDigest,
    ): ?self {
        if (!InvocationText::isBounded($action, 128)
            || !InvocationText::isBounded($resource, 512)
            || !InvocationText::isBounded($tool, 128)
            || !InvocationText::isDigest($argumentsDigest)
        ) {
            return null;
        }

        return new self(action: $action, resource: $resource, tool: $tool, argumentsDigest: $argumentsDigest);
    }

    public function equals(self $other): bool
    {
        return $this->action === $other->action
            && $this->resource === $other->resource
            && $this->tool === $other->tool
            && hash_equals($this->argumentsDigest, $other->argumentsDigest);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\ValueObject;

use KaririCode\AI\Agent\Core\InvocationText;

/**
 * What an effect does, to what, and with which tool. An authorization names these three.
 *
 * Preconditions: the action and the tool have 1 to 128 characters and the
 * resource 1 to 512, in UTF-8 and without control characters. Another text
 * gives null.
 *
 * Thread-safety: immutable, so safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\AI\Agent\ValueObject\InvocationTarget;
 *
 * $target = InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice');
 * assert($target?->resource === 'invoice/42');
 *
 * assert(InvocationTarget::from(action: '', resource: 'invoice/42', tool: 'billing.pay_invoice') === null);
 * ```
 *
 * References: KC-AI-011-R06.
 *
 * @experimental
 */
final readonly class InvocationTarget
{
    private function __construct(
        public string $action,
        public string $resource,
        public string $tool,
    ) {}

    public static function from(string $action, string $resource, string $tool): ?self
    {
        return InvocationText::isBounded($action, 128) && InvocationText::isBounded($resource, 512) && InvocationText::isBounded($tool, 128)
            ? new self(action: $action, resource: $resource, tool: $tool)
            : null;
    }

    public function equals(self $other): bool
    {
        return $this->action === $other->action && $this->resource === $other->resource && $this->tool === $other->tool;
    }
}

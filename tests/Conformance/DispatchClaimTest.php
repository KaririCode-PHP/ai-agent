<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Integration\Database\DatabaseOutboxClaim;
use KaririCode\AI\Agent\Invocation\DispatchClaim;
use KaririCode\AI\Agent\Tests\Support\SourceTypes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DispatchClaimTest extends TestCase
{
    #[Test]
    public function oneClassAloneGrantsADispatch(): void
    {
        $claims = [];
        foreach (SourceTypes::all() as $type) {
            if ($type->implementsInterface(DispatchClaim::class) && !$type->isInterface()) {
                $claims[] = $type->getName();
            }
        }

        self::assertSame([DatabaseOutboxClaim::class], $claims);
    }
}

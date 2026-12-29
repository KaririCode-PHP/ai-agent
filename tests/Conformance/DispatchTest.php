<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Tests\Support\SourceTree;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DispatchTest extends TestCase
{
    #[Test]
    public function oneClassAloneGrantsADispatch(): void
    {
        $grants = array_filter(SourceTree::files('src'), static fn(string $code): bool => str_contains($code, 'new Dispatch('));

        self::assertSame(['Integration/Database/DatabaseCheckpoints.php'], array_keys($grants));
    }
}

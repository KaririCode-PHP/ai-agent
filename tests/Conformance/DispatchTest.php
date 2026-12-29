<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Integration\Database\DatabaseCheckpoints;
use KaririCode\AI\Agent\Tests\Support\SourceTypes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DispatchTest extends TestCase
{
    #[Test]
    public function oneClassAloneGrantsADispatch(): void
    {
        $grants = [];
        foreach (SourceTypes::all() as $type) {
            if (str_contains((string) file_get_contents((string) $type->getFileName()), 'new Dispatch(')) {
                $grants[] = $type->getName();
            }
        }

        self::assertSame([DatabaseCheckpoints::class], $grants);
    }
}

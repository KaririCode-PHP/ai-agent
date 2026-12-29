<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use KaririCode\AI\Agent\Enum\InvocationState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationStateTest extends TestCase
{
    /** What may follow a state is written there twice, as a diagram and as the table of who may do it. */
    private const string DOCUMENT = __DIR__ . '/../../docs/architecture/INVOCATION_LIFECYCLE.md';

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('documents')]
    public function allowsEveryChangeThatIsDocumentedAndNoOther(string $row): void
    {
        self::assertGreaterThan(0, preg_match_all($row, (string) file_get_contents(self::DOCUMENT), $rows, PREG_SET_ORDER));
        $documented = [];
        foreach ($rows as [, $from, $to]) {
            foreach (explode(', ', str_replace('`', '', $from)) as $source) {
                foreach (explode(', ', str_replace('`', '', $to)) as $target) {
                    $documented["{$source} to {$target}"] = true;
                }
            }
        }

        $allowed = [];
        foreach (InvocationState::cases() as $source) {
            foreach (InvocationState::cases() as $target) {
                if ($source->canBecome($target)) {
                    $allowed["{$source->value} to {$target->value}"] = true;
                }
            }
        }
        ksort($documented);
        ksort($allowed);

        self::assertSame($documented, $allowed);
    }

    /** @return iterable<string, array{string}> */
    public static function documents(): iterable
    {
        yield 'the diagram' => ['/^    (\w+) --> (\w+)/m'];
        yield 'the table' => ['/^\| ((?:`\w+`(?:, )?)+) \| ((?:`\w+`(?:, )?)+) \| /m'];
    }

    #[Test]
    #[DataProvider('ends')]
    public function saysWhetherItIsAnEnd(InvocationState $state, bool $ends): void
    {
        self::assertSame($ends, $state->isTerminal());
    }

    /** @return iterable<string, array{InvocationState, bool}> */
    public static function ends(): iterable
    {
        foreach (InvocationState::cases() as $state) {
            yield $state->value => [$state, \in_array($state->value, ['succeeded', 'failed', 'denied', 'cancelled_local', 'cancelled_remote'], true)];
        }
    }
}

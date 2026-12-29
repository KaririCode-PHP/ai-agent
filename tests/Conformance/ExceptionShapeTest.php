<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Exception\AgentCode;
use KaririCode\AI\Agent\Tests\Support\SourceTree;
use KaririCode\Contract\Exception\ExceptionInterface;
use KaririCode\Exception\ErrorCodeTable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

/** One final class per failure, with a code of its own from the block of this library (Specification §8.4). */
final class ExceptionShapeTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    #[Test]
    public function theCodesAreInTheBlockThatTheRegistryGivesToThisLibrary(): void
    {
        $table = new ErrorCodeTable(AgentCode::class);

        self::assertSame(['AIA', 5800, 5899], [$table->prefix, $table->block->first, $table->block->last]);
        self::assertStringContainsString('| 5800–5899 | AIA | kariricode/ai-agent |', (string) file_get_contents(self::REGISTRY));
    }

    #[Test]
    public function eachExceptionIsFinalAndBuiltOnlyByItsNamedConstructors(): void
    {
        foreach (self::exceptions() as $type) {
            self::assertTrue($type->isFinal(), $type->getName());
            self::assertTrue($type->getConstructor()?->isPrivate(), $type->getName());
            self::assertTrue($type->implementsInterface(ExceptionInterface::class), $type->getName());
        }
    }

    #[Test]
    public function eachCodeHasOneExceptionThatCarriesIt(): void
    {
        $names = array_map(static fn(ReflectionClass $type): string => $type->getShortName(), self::exceptions());
        $codes = array_map(static fn(AgentCode $code): string => $code->name . 'Exception', AgentCode::cases());
        sort($names);
        sort($codes);

        self::assertSame($codes, $names);
    }

    #[Test]
    public function theReadmeSaysWhatEachCodeMeans(): void
    {
        $readme = SourceTree::read('README.md');
        $family = static fn(ReflectionClass $type): string => substr($type->getShortName(), 0, -\strlen('Exception'));
        $codes = array_column(AgentCode::cases(), 'value', 'name');

        foreach (self::exceptions() as $type) {
            $parent = $type->getParentClass();
            self::assertNotFalse($parent);
            self::assertStringContainsString("\n| `AIA_{$codes[$family($type)]}` | `{$type->getShortName()}` | {$family($parent)} | ", $readme);
        }
    }

    /** @return list<ReflectionClass<object>> */
    private static function exceptions(): array
    {
        return array_values(array_filter(
            SourceTree::types(),
            static fn(ReflectionClass $type): bool => $type->implementsInterface(Throwable::class),
        ));
    }
}

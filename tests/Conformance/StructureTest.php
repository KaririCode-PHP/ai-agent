<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Tests\Support\SourceTree;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Specification §31: where a class belongs, and which other package it may know. */
final class StructureTest extends TestCase
{
    /** Of the folders that the Specification names, the ones that this package needs. */
    private const array FOLDERS = ['Contract', 'Core', 'Enum', 'Event', 'Exception', 'Integration', 'ValueObject'];

    /** What every class may use besides PHP. */
    private const array REQUIRED = ['KaririCode\AI\Agent\\', 'KaririCode\Contract\\', 'KaririCode\Exception\\', 'KaririCode\Serializer\\'];

    private const string ADAPTER = 'Integration/Database/';

    #[Test]
    public function everyFolderHasARoleOfTheSpecification(): void
    {
        $folders = array_map(static fn(string $file): string => explode('/', $file)[0], array_keys(SourceTree::files('src')));

        self::assertSame(self::FOLDERS, array_values(array_unique($folders)));
    }

    #[Test]
    public function onlyTheAdapterKnowsTheDatabase(): void
    {
        $foreign = [];
        foreach (SourceTree::files('src') as $file => $code) {
            $allowed = [...self::REQUIRED, ...(str_starts_with($file, self::ADAPTER) ? ['KaririCode\Database\\'] : [])];
            foreach (self::names($code) as $name) {
                // The adapter asks the handle of the session whether a transaction is open.
                $isForeign = str_contains($name, '\\')
                    ? !array_any($allowed, static fn(string $package): bool => str_starts_with($name, $package))
                    : str_starts_with($name, 'PDO') && !str_starts_with($file, self::ADAPTER);
                if ($isForeign) {
                    $foreign[] = "{$file}: {$name}";
                }
            }
        }

        self::assertSame([], $foreign);
    }

    /** SECURITY.md gives the login of the application these rights and no other one. */
    #[Test]
    public function theStoreReadsInsertsAndUpdatesAndNothingElse(): void
    {
        \preg_match_all('/->(insert|update|delete)\(|[\'"]([A-Z]{4,}) /', implode(SourceTree::files('src/' . self::ADAPTER)), $verbs);
        $rights = array_unique(array_filter([...array_map(strtoupper(...), $verbs[1]), ...$verbs[2]], static fn(string $verb): bool => $verb !== ''));
        sort($rights);

        self::assertSame(['INSERT', 'SELECT', 'UPDATE'], $rights);
    }

    #[Test]
    public function nothingElseKnowsTheAdapter(): void
    {
        foreach (SourceTree::files('src') as $file => $code) {
            $adapters = array_filter(self::names($code), static fn(string $name): bool => str_starts_with($name, 'KaririCode\AI\Agent\Integration\\'));
            self::assertTrue(str_starts_with($file, 'Integration/') || $adapters === [], $file);
        }
    }

    /** @return list<string> every class, function and constant that a file names, in full */
    private static function names(string $code): array
    {
        $statements = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        $names = (new NodeFinder())->findInstanceOf((new NodeTraverser(new NameResolver()))->traverse($statements), Name\FullyQualified::class);

        return array_values(array_unique(array_map(static fn(Name $name): string => $name->toString(), $names)));
    }
}

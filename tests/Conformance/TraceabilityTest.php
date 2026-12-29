<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Tests\Support\SourceTree;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** KC-AI-011, tests/traceability.csv, the security policy and the tests say the same. */
final class TraceabilityTest extends TestCase
{
    private const string LEFT_OUT = 'not in 0.1.0';

    #[Test]
    public function everyRequirementHasTestsOrIsLeftOut(): void
    {
        $specification = SourceTree::read('docs/spec/KC-AI-011.md');
        \preg_match_all('/^- \*\*KC-AI-011-R(\d\d)\*\* (.+?)(?=^- |^## )/ms', $specification, $requirements, \PREG_SET_ORDER);
        \preg_match_all('/^\| KC-AI-011-R(\d\d) \| (\S+) \| /m', $specification, $accepted, \PREG_SET_ORDER);
        self::assertCount(10, $requirements);

        $promised = array_map(static fn(array $row): array => [$row[1], str_contains($row[2], '*Not in 0.1.0') ? 'None' : "KC-AI-011-T{$row[1]}"], $requirements);
        self::assertSame($promised, array_map(static fn(array $row): array => [$row[1], $row[2]], $accepted));
        self::assertSame(
            array_map(static fn(array $row): array => ["KC-AI-011-R{$row[0]}", $row[1] === 'None' ? '' : $row[1], $row[1] === 'None' ? self::LEFT_OUT : 'shown'], $promised),
            array_map(static fn(array $row): array => [$row[0], $row[1], $row[3]], self::table()),
        );
    }

    #[Test]
    public function everyClassThatTheTableNamesHasTests(): void
    {
        foreach (self::table() as [$requirement, , $classes, $state]) {
            self::assertSame($state === self::LEFT_OUT, $classes === '', $requirement);
            foreach ($classes === '' ? [] : explode('; ', $classes) as $class) {
                self::assertGreaterThan(0, substr_count(SourceTree::files('tests')[strtr($class, '\\', '/') . '.php'] ?? '', '#[Test]'), "{$requirement}: {$class}");
            }
        }
    }

    /** Specification §22 and §24.5: a requirement of ASVS without a test is not claimed. */
    #[Test]
    public function theSecurityPolicyClaimsOnlyWhatATestShows(): void
    {
        $policy = SourceTree::read('SECURITY.md');
        \preg_match_all('/^\| \w.* \| (V\d[^|]*) \|$/m', $policy, $threats);
        \preg_match_all('/^\| (V\d[^|]*) \| .* \| (.+) \|$/m', $policy, $claims);
        self::assertNotSame([], $claims[1]);
        self::assertEqualsCanonicalizing(self::requirements($threats[1]), self::requirements($claims[1]));

        $code = [];
        foreach (SourceTree::files('tests') as $file => $text) {
            $code[basename($file, '.php')] = $text;
        }
        foreach ($claims[2] as $proofs) {
            self::assertGreaterThan(0, \preg_match_all('/`(\w+Test)::(\w+)`/', $proofs, $tests, \PREG_SET_ORDER), $proofs);
            foreach ($tests as [$name, $class, $method]) {
                self::assertStringContainsString("    public function {$method}(", $code[$class] ?? '', $name);
            }
        }
    }

    /**
     * @param list<string> $cells
     *
     * @return list<string> each requirement that they name, once
     */
    private static function requirements(array $cells): array
    {
        return array_values(array_unique(explode(', ', implode(', ', $cells))));
    }

    /** @return list<array{string, string, string, string}> requirement, test ID, classes, state */
    private static function table(): array
    {
        $rows = [];
        foreach (\array_slice(explode("\n", trim(SourceTree::read('tests/traceability.csv'))), 1) as $line) {
            $row = str_getcsv($line, escape: '');
            self::assertCount(4, $row, $line);
            $rows[] = [(string) $row[0], (string) $row[1], (string) $row[2], (string) $row[3]];
        }

        return $rows;
    }
}

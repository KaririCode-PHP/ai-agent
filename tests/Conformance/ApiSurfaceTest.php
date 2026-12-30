<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Tests\Support\SourceTree;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;

/** Specification §17.1 and §32.3: what a version promises for each type, and what its documentation says. */
final class ApiSurfaceTest extends TestCase
{
    /** A change here is a change of what a version promises, and not a detail. */
    private const array INTERNAL_TYPES = [
        'Core\InvocationText',
        'Core\PreDispatchGate',
        'Enum\PersistenceOutcome',
        'Integration\Database\StoredCheckpoint',
        'Integration\Database\StoredEvidence',
        'ValueObject\Dispatch',
        'ValueObject\InvocationCheckpoint',
    ];

    /** What only the executor calls. */
    private const array INTERNAL_MEMBERS = [
        'Contract\CheckpointStore' => ['claim', 'commit', 'holder', 'load', 'reconcile', 'register', 'takeOver'],
        'Enum\InvocationState' => ['canBecome'],
        'Integration\Database\DatabaseCheckpoints' => ['claim', 'commit', 'holder', 'load', 'reconcile', 'register', 'takeOver'],
        'ValueObject\InvocationLimits' => ['leaseSecondsOf'],
    ];

    private const array DOCUMENTED = ['Preconditions:', 'Thread-safety:', 'Side effects:', 'Example:', 'References:'];

    #[Test]
    public function everyTypeIsExperimentalOrInternalAndNoneIsStable(): void
    {
        $tiers = array_map(self::tier(...), SourceTree::types());

        self::assertSame(self::INTERNAL_TYPES, array_keys($tiers, 'internal', true));
        self::assertSame(['experimental'], array_values(array_unique(array_diff_key($tiers, array_flip(self::INTERNAL_TYPES)))));
    }

    #[Test]
    public function everyPublicTypeSaysWhatItNeedsAndWhatItDoes(): void
    {
        foreach (self::publicTypes() as $name => $type) {
            $documentation = (string) $type->getDocComment();
            foreach (self::DOCUMENTED as $part) {
                self::assertStringContainsString("\n * {$part}", $documentation, $name);
            }
            self::assertStringContainsString("\n * ```php\n", $documentation, $name);
        }
    }

    /** Specification §17.2: a reader finds each capability there. */
    #[Test]
    public function theReadmeNamesEveryPublicType(): void
    {
        $readme = SourceTree::read('README.md');

        foreach (self::publicTypes() as $name => $type) {
            self::assertStringContainsString("`{$type->getShortName()}`", $readme, $name);
        }
    }

    #[Test]
    public function onlyWhatTheExecutorCallsIsAnInternalMember(): void
    {
        $internal = [];
        foreach (self::publicTypes() as $name => $type) {
            foreach (SourceTree::methods($type) as $method) {
                if ($method->isPublic() && self::isInternal($method)) {
                    $internal[$name][] = $method->getName();
                }
            }
        }
        foreach ($internal as &$methods) {
            sort($methods);
        }

        self::assertSame(self::INTERNAL_MEMBERS, $internal);
    }

    #[Test]
    public function aPublicMemberNamesNoInternalType(): void
    {
        $named = [];
        foreach (self::publicTypes() as $name => $type) {
            foreach (self::declarations($type) as $place => $declared) {
                foreach (self::INTERNAL_TYPES as $internal) {
                    if (str_contains($declared, 'KaririCode\AI\Agent\\' . $internal)) {
                        $named[] = "{$name}{$place}: {$internal}";
                    }
                }
            }
        }

        self::assertSame([], $named);
    }

    /** @return array<string, ReflectionClass<object>> */
    private static function publicTypes(): array
    {
        return array_diff_key(SourceTree::types(), array_flip(self::INTERNAL_TYPES));
    }

    /**
     * @param ReflectionClass<object> $type
     *
     * @return string the one tier in the documentation of a type, or an empty text when it has none or two
     */
    private static function tier(ReflectionClass $type): string
    {
        return \preg_match_all('/@(api|experimental|internal)\b/', (string) $type->getDocComment(), $tags) === 1 ? $tags[1][0] : '';
    }

    /** A method without a documentation of its own has that of its interface. */
    private static function isInternal(ReflectionMethod $method): bool
    {
        try {
            $inherited = (string) $method->getPrototype()->getDocComment();
        } catch (ReflectionException) {
            $inherited = '';
        }

        return str_contains($method->getDocComment() . $inherited, '@internal');
    }

    /**
     * @param ReflectionClass<object> $type
     *
     * @return iterable<string, string> the types that this one shows, by the place that names them
     */
    private static function declarations(ReflectionClass $type): iterable
    {
        yield ' implements' => implode(' ', $type->getInterfaceNames());
        foreach (SourceTree::methods($type) as $method) {
            if (!$method->isPublic() || self::isInternal($method)) {
                continue;
            }
            yield "::{$method->getName()}()" => (string) $method->getReturnType();
            foreach ($method->getParameters() as $parameter) {
                yield "::{$method->getName()}(\${$parameter->getName()})" => (string) $parameter->getType();
            }
        }
        foreach ($type->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            yield "::\${$property->getName()}" => (string) $property->getType();
        }
    }
}

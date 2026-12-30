<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use KaririCode\AI\Agent\Tests\Support\SourceTree;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Throwable;

/** Specification §9, §16, §18, §19.8, §29.2 and §30: how types, members, calls and tests are written. */
final class CodingRulesTest extends TestCase
{
    #[Test]
    public function everyClassIsFinalAndImmutable(): void
    {
        foreach (SourceTree::types() as $name => $type) {
            if ($type->isInterface() || $type->isEnum()) {
                continue;
            }
            self::assertTrue($type->isFinal(), $name);
            self::assertTrue($type->isReadOnly() || $type->isSubclassOf(Throwable::class), $name);
            foreach ($type->isReadOnly() ? [] : $type->getProperties() as $property) {
                self::assertTrue($property->isReadOnly() || $property->getDeclaringClass()->getName() !== $type->getName(), "{$name}::\${$property->getName()}");
            }
        }
    }

    #[Test]
    public function aNameSaysWhatATypeIs(): void
    {
        foreach (array_keys(SourceTree::types()) as $name) {
            self::assertDoesNotMatchRegularExpression('/(Interface|Manager|Helper|Utils?|Factory|Abstract\w+)$/', $name);
        }
    }

    #[Test]
    public function aTypeHasNoAccessorsNoMagicAndDoesNotSerializeItself(): void
    {
        foreach (SourceTree::types() as $name => $type) {
            foreach (array_keys(SourceTree::methods($type)) as $method) {
                self::assertDoesNotMatchRegularExpression('/^(__(?!construct$)|[gs]et[A-Z]|(to|from)(Array|Json)$|jsonSerialize$|(un)?serialize$)/', $method, $name);
            }
        }
    }

    #[Test]
    public function aQuestionIsAnsweredWithYesOrNo(): void
    {
        $question = '/^(is|are|has|can|could|may|should|was|needs)[A-Z]/';
        foreach (SourceTree::types() as $name => $type) {
            foreach ([...SourceTree::methods($type), ...$type->getProperties()] as $member) {
                if (\preg_match($question, $member->getName()) === 1) {
                    self::assertSame('bool', (string) ($member instanceof \ReflectionMethod ? $member->getReturnType() : $member->getType()), "{$name}: {$member->getName()}");
                }
            }
        }
    }

    /** One process serves many tenants. */
    #[Test]
    public function nothingIsKeptBetweenTwoCalls(): void
    {
        foreach (SourceTree::files('src') as $file => $code) {
            $kept = (new NodeFinder())->find(
                self::statements($code),
                static fn(Node $node): bool => $node instanceof Node\Stmt\Static_ || $node instanceof Node\Stmt\Global_
                    || ($node instanceof Node\Stmt\Property && $node->isStatic()),
            );
            self::assertSame([], $kept, $file);
        }
    }

    #[Test]
    public function aCallWithThreeOrMoreArgumentsNamesThem(): void
    {
        $positional = [];
        foreach (SourceTree::files('src') as $file => $code) {
            foreach ((new NodeFinder())->findInstanceOf(self::statements($code), Node\Expr\CallLike::class) as $call) {
                // The style of a function is the function's own (§30).
                if ($call instanceof Node\Expr\FuncCall || $call->isFirstClassCallable()) {
                    continue;
                }
                $arguments = array_filter($call->getArgs(), static fn(Node\Arg $argument): bool => !$argument->unpack);
                if (\count($arguments) >= 3 && array_any($arguments, static fn(Node\Arg $argument): bool => $argument->name === null)) {
                    $positional[] = "{$file}:{$call->getStartLine()}";
                }
            }
        }

        self::assertSame([], $positional);
    }

    /** Every other public method of a test class would look like a test, and nobody would run it. */
    #[Test]
    public function aTestIsMarkedAndItsNameSaysWhatHolds(): void
    {
        $tests = 0;
        foreach (SourceTree::files('tests') as $file => $code) {
            if (!str_ends_with($file, 'Test.php')) {
                continue;
            }
            $class = 'KaririCode\AI\Agent\Tests\\' . strtr(substr($file, 0, -4), '/', '\\');
            self::assertTrue(class_exists($class), $class);
            foreach (SourceTree::methods(new ReflectionClass($class)) as $name => $method) {
                if ($method->isPublic() && !$method->isStatic()) {
                    self::assertNotSame([], $method->getAttributes(Test::class), "{$file}: {$name}()");
                    self::assertStringStartsNotWith('test', $name, $file);
                    ++$tests;
                }
            }
        }

        self::assertGreaterThan(100, $tests, 'The tests were found.');
    }

    /** @return list<Node\Stmt> */
    private static function statements(string $code): array
    {
        return array_values((new ParserFactory())->createForHostVersion()->parse($code) ?? []);
    }
}

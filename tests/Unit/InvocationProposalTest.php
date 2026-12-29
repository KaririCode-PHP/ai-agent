<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use DateTimeImmutable;
use KaririCode\AI\Agent\ValueObject\InvocationIdentity;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\AI\Agent\ValueObject\InvocationTarget;
use KaririCode\Serializer\ValueObject\JsonObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InvocationProposalTest extends TestCase
{
    #[Test]
    public function keepsTheArgumentsAsTheyAreAndTheDigestOfTheirCanonicalJson(): void
    {
        $arguments = ['invoice' => '42', 'cents' => 99.0, 'notes' => ['é', null, true], 'filter' => new JsonObject(['from' => new JsonObject()]), 'tags' => []];
        $proposal = self::propose($arguments);

        self::assertNotNull($proposal);
        self::assertEquals($arguments, $proposal->arguments);
        self::assertSame(99.0, $proposal->arguments['cents'] ?? null);
        self::assertSame(hash('sha256', '{"cents":99,"filter":{"from":{}},"invoice":"42","notes":["é",null,true],"tags":[]}'), $proposal->argumentsDigest);
    }

    /** Otherwise a text could become another argument, and two proposals would have one digest. */
    #[Test]
    #[Group('fail-closed')]
    public function aQuotationMarkStaysInItsText(): void
    {
        self::assertSame(hash('sha256', '{"note":"\",\"invoice\":\"43"}'), self::propose(['note' => '","invoice":"43'])?->argumentsDigest);
    }

    #[Test]
    public function noArgumentsAreAnEmptyObject(): void
    {
        self::assertSame(hash('sha256', '{}'), self::propose([])?->argumentsDigest);
    }

    #[Test]
    #[Group('fail-closed')]
    public function nobodyChangesTheArgumentsThroughAReference(): void
    {
        $cents = 9_900;
        $line = ['cents' => &$cents];
        $proposal = self::propose(['cents' => &$cents, 'lines' => [&$line], 'total' => new JsonObject(['cents' => &$cents])]);
        $cents = 1_000_000;
        $line = [];

        self::assertNotNull($proposal);
        self::assertEquals(['cents' => 9_900, 'lines' => [['cents' => 9_900]], 'total' => new JsonObject(['cents' => 9_900])], $proposal->arguments);
        self::assertSame(hash('sha256', '{"cents":9900,"lines":[{"cents":9900}],"total":{"cents":9900}}'), $proposal->argumentsDigest);
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('unfit')]
    public function refusesWhatJsonDoesNotHoldWithoutAChange(array $arguments): void
    {
        self::assertNull(self::propose($arguments));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unfit(): iterable
    {
        yield 'an integer that a double does not hold' => [['n' => 2 ** 53 + 1]];
        yield 'an infinite number' => [['n' => INF]];
        yield 'a text that is not UTF-8' => [['s' => "\xFF"]];
        yield 'a name that is not UTF-8' => [["\xFF" => 1]];
        yield 'an object of PHP' => [['at' => new DateTimeImmutable('@0')]];
        yield 'one level too many' => [['a' => self::nested(512)]];
        $loop = [];
        $loop['again'] = &$loop;
        yield 'an array that contains itself' => [$loop];
    }

    /** The store counts from 1970, and a date before it is most often one that nobody set. */
    #[Test]
    #[Group('fail-closed')]
    public function refusesAnExpiryThatTheStoreCannotCount(): void
    {
        self::assertNull(self::propose([], '1969-12-31T23:59:59.999999Z'));
        self::assertNull(self::propose([], '0000-00-00 00:00:00 UTC'));
        self::assertNotNull(self::propose([], '@0'));
    }

    #[Test]
    public function acceptsTheDeepestArguments(): void
    {
        self::assertEquals(['a' => self::nested(511)], self::propose(['a' => self::nested(511)])?->arguments);
    }

    /** @return array<string, mixed> */
    private static function nested(int $levels): array
    {
        $value = [];
        for ($level = 1; $level < $levels; ++$level) {
            $value = ['a' => $value];
        }

        return $value;
    }

    /** @param array<string, mixed> $arguments */
    private static function propose(array $arguments, string $expiresAt = '@1000'): ?InvocationProposal
    {
        $identity = InvocationIdentity::from(invocationId: 'inv-1', correlationId: 'question-7', idempotencyKey: 'invoice-42-42-42-42', attemptId: 'attempt-1');
        $target = InvocationTarget::from(action: 'invoice.pay', resource: 'invoice/42', tool: 'billing.pay_invoice');
        self::assertNotNull($identity);
        self::assertNotNull($target);

        return InvocationProposal::from(identity: $identity, target: $target, arguments: $arguments, expiresAt: new DateTimeImmutable($expiresAt));
    }
}

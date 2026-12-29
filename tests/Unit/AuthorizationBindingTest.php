<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use DateTimeImmutable;
use KaririCode\AI\Agent\Tests\Support\Proposal;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationProposal;
use KaririCode\AI\Agent\ValueObject\InvocationTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AuthorizationBindingTest extends TestCase
{
    #[Test]
    public function takesThePersonAndTheTenantFromTheIdentityAndTheRestFromTheProposal(): void
    {
        $proposal = (new Proposal())->proposal();
        $binding = AuthorizationBinding::of(new SyntheticIdentity('ana', 'acme'), $proposal);

        self::assertSame(['ana', 'acme'], [$binding?->actorId, $binding?->tenantId]);
        self::assertSame([$proposal->target, $proposal->argumentsDigest, $proposal->expiresAt], [$binding?->target, $binding?->argumentsDigest, $binding?->expiresAt]);
    }

    #[Test]
    public function acceptsTheLongestNames(): void
    {
        $binding = AuthorizationBinding::of(new SyntheticIdentity(str_repeat('😀', 128), str_repeat('é', 128)), (new Proposal())->proposal());

        self::assertSame([str_repeat('😀', 128), str_repeat('é', 128)], [$binding?->actorId, $binding?->tenantId]);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('strangers')]
    public function refusesWhoeverIsNotAPersonOfATenant(SyntheticIdentity $identity): void
    {
        self::assertNull(AuthorizationBinding::of($identity, (new Proposal())->proposal()));
    }

    /** @return iterable<string, array{SyntheticIdentity}> */
    public static function strangers(): iterable
    {
        yield 'anonymous' => [new SyntheticIdentity(subject: 'ana', tenant: 'acme', anonymous: true)];
        foreach (['empty' => '', 'not UTF-8' => "\xFF", 'with a line break' => "ana\nadmin", 'with a NUL' => "acme\0", 'too long' => str_repeat('a', 129)] as $what => $name) {
            yield "person {$what}" => [new SyntheticIdentity($name, 'acme')];
            yield "tenant {$what}" => [new SyntheticIdentity('ana', $name)];
        }
        yield 'no tenant' => [new SyntheticIdentity('ana', null)];
        yield 'a list of tenants' => [new SyntheticIdentity('ana', ['acme'])];
        yield 'a number as tenant' => [new SyntheticIdentity('ana', 1)];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('others')]
    public function nothingElseIsTheSameRequest(Proposal $other): void
    {
        self::assertFalse((new Proposal())->checkpoint()->binding->sameRequest($other->checkpoint()->binding));
    }

    /** @return iterable<string, array{Proposal}> */
    public static function others(): iterable
    {
        yield 'another person' => [new Proposal(person: 'eve')];
        yield 'another tenant' => [new Proposal(tenant: 'globex')];
        yield 'other arguments' => [new Proposal(arguments: ['invoice' => '43'])];
    }

    /** PHP calls '10' and '1e1' equal when it compares them loosely. */
    #[Test]
    #[Group('fail-closed')]
    public function aNameThatLooksLikeANumberIsComparedAsText(): void
    {
        $ten = (new Proposal(person: '10'))->checkpoint()->binding;

        self::assertFalse($ten->sameRequest((new Proposal(person: '1e1'))->checkpoint()->binding));
    }

    #[Test]
    #[Group('fail-closed')]
    public function anotherTargetIsAnotherRequest(): void
    {
        $proposal = (new Proposal())->proposal();
        $target = InvocationTarget::from(action: 'invoice.refund', resource: 'invoice/42', tool: 'billing.pay_invoice');
        self::assertNotNull($target);
        $other = InvocationProposal::from(identity: $proposal->identity, target: $target, arguments: $proposal->arguments, expiresAt: $proposal->expiresAt);
        self::assertNotNull($other);
        $refund = AuthorizationBinding::of(new SyntheticIdentity('ana', 'acme'), $other);

        self::assertNotNull($refund);
        self::assertFalse((new Proposal())->checkpoint()->binding->sameRequest($refund));
    }

    #[Test]
    public function newIdsAndANewExpiryAreTheSameRequest(): void
    {
        $again = new Proposal(invocation: 'inv-2', attempt: 'attempt-2', expiresAt: 2_000);

        self::assertTrue((new Proposal())->checkpoint()->binding->sameRequest($again->checkpoint()->binding));
        self::assertEquals(new DateTimeImmutable('@2000'), $again->checkpoint()->binding->expiresAt);
    }
}

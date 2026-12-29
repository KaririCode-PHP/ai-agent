<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use DateTimeImmutable;
use KaririCode\AI\Agent\Tests\Support\SyntheticContext;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;
use KaririCode\AI\Agent\ValueObject\AuthorizationBinding;
use KaririCode\AI\Agent\ValueObject\InvocationTarget;
use KaririCode\Contract\Security\Identity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** An authorization of ana from acme that was captured at second 100 and expires at second 200. */
final class AuthorizationBindingTest extends TestCase
{
    #[Test]
    public function takesThePersonAndTheTenantFromTheContext(): void
    {
        $binding = self::capture(new SyntheticIdentity('ana', 'acme'));

        self::assertSame(['ana', 'acme'], [$binding?->actorId, $binding?->tenantId]);
        self::assertEquals([self::target(), new DateTimeImmutable('@200')], [$binding?->target, $binding?->expiresAt]);
    }

    #[Test]
    public function acceptsTheLongestNames(): void
    {
        $binding = self::capture(new SyntheticIdentity(str_repeat('😀', 128), str_repeat('é', 128)));

        self::assertSame([str_repeat('😀', 128), str_repeat('é', 128)], [$binding?->actorId, $binding?->tenantId]);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('strangers')]
    public function refusesAContextWithoutAPersonOfATenant(?Identity $identity): void
    {
        self::assertNull(self::capture($identity));
        self::assertFalse(self::approved()->matchesContext(context: new SyntheticContext($identity), target: self::target(), at: new DateTimeImmutable('@100')));
    }

    /** @return iterable<string, array{?Identity}> */
    public static function strangers(): iterable
    {
        yield 'nobody' => [null];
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
    public function matchesNothingButWhatWasApproved(SyntheticIdentity $identity, InvocationTarget $target): void
    {
        $other = self::capture($identity, $target);

        self::assertNotNull($other);
        self::assertFalse(self::approved()->sameRequest($other));
        self::assertFalse(self::approved()->matchesContext(context: new SyntheticContext($identity), target: $target, at: new DateTimeImmutable('@100')));
    }

    /** @return iterable<string, array{SyntheticIdentity, InvocationTarget}> */
    public static function others(): iterable
    {
        $ana = new SyntheticIdentity('ana', 'acme');

        yield 'person' => [new SyntheticIdentity('eve', 'acme'), self::target()];
        yield 'tenant' => [new SyntheticIdentity('ana', 'globex'), self::target()];
        yield 'action' => [$ana, self::target(action: 'invoice.refund')];
        yield 'resource' => [$ana, self::target(resource: 'invoice/43')];
        yield 'tool' => [$ana, self::target(tool: 'billing.refund_invoice')];
        yield 'arguments' => [$ana, self::target(arguments: '{"invoice":"43"}')];
    }

    #[Test]
    #[Group('fail-closed')]
    public function theMomentOfTheExpiryIsTooLate(): void
    {
        $ana = new SyntheticIdentity('ana', 'acme');

        self::assertNull(self::capture($ana, at: '@200'));
        self::assertNotNull(self::capture($ana, at: '@199.999999'));
        self::assertTrue(self::approved()->matchesContext(context: new SyntheticContext($ana), target: self::target(), at: new DateTimeImmutable('@199.999999')));
        self::assertFalse(self::approved()->matchesContext(context: new SyntheticContext($ana), target: self::target(), at: new DateTimeImmutable('@200')));
    }

    #[Test]
    public function anotherExpiryIsNotAnotherRequest(): void
    {
        $later = AuthorizationBinding::capture(
            context: new SyntheticContext(new SyntheticIdentity('ana', 'acme')),
            target: self::target(),
            expiresAt: new DateTimeImmutable('@900'),
            at: new DateTimeImmutable('@100'),
        );

        self::assertNotNull($later);
        self::assertTrue(self::approved()->sameRequest($later));
    }

    private static function approved(): AuthorizationBinding
    {
        return self::capture(new SyntheticIdentity('ana', 'acme')) ?? throw new \LogicException('The authorization of the test is not a valid one.');
    }

    private static function capture(?Identity $identity, ?InvocationTarget $target = null, string $at = '@100'): ?AuthorizationBinding
    {
        return AuthorizationBinding::capture(
            context: new SyntheticContext($identity),
            target: $target ?? self::target(),
            expiresAt: new DateTimeImmutable('@200'),
            at: new DateTimeImmutable($at),
        );
    }

    private static function target(string $action = 'invoice.pay', string $resource = 'invoice/42', string $tool = 'billing.pay_invoice', string $arguments = '{"invoice":"42"}'): InvocationTarget
    {
        return InvocationTarget::fromDigest(action: $action, resource: $resource, tool: $tool, argumentsDigest: hash('sha256', $arguments))
            ?? throw new \LogicException('The target of the test is not a valid one.');
    }
}
